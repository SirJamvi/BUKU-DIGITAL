<?php

namespace App\Console\Commands;

use App\Models\CashFlow;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Transaction;
use App\Support\BranchCache;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FixFinanceAnomaliesCommand extends Command
{
    protected $signature = 'finance:fix-anomalies
                            {--business-id=10 : ID bisnis target}
                            {--from=2026-11-01 : Tanggal awal YYYY-MM-DD}
                            {--to=2026-11-30 : Tanggal akhir YYYY-MM-DD}
                            {--skip-categories : Lewati koreksi kategori salah tag}
                            {--apply : Simpan perbaikan ke database (default hanya simulasi dry-run)}';

    protected $description = 'Audit dan perbaiki anomali duplikasi CashFlow pelunasan, net_payable_amount nota edit, dan klasifikasi kategori HPP/Opex';

    public function handle(): int
    {
        $businessId = (int) ($this->option('business-id') ?: 10);
        $fromDate = Carbon::parse((string) $this->option('from'))->startOfDay();
        $toDate = Carbon::parse((string) $this->option('to'))->endOfDay();
        $skipCategories = (bool) $this->option('skip-categories');
        $apply = (bool) $this->option('apply');

        if ($fromDate->gt($toDate)) {
            $this->error("Tanggal --from ({$fromDate->toDateString()}) tidak boleh lebih besar dari --to ({$toDate->toDateString()}).");
            return 1;
        }

        $modeLabel = $apply ? 'APPLY (MENULIS KE DATABASE)' : 'DRY-RUN (SIMULASI READ-ONLY)';
        $this->info("=== FINANCE FIX ANOMALIES [{$modeLabel}] ===");
        $this->line("Business ID : #{$businessId}");
        $this->line("Periode     : {$fromDate->toDateString()} s/d {$toDate->toDateString()}");

        $hasCfIsCogs = Schema::hasColumn('cash_flow', 'is_cogs');
        $hasCatType = Schema::hasColumn('expense_categories', 'category_type');

        // 1. Kumpulkan transaksi penjualan dalam rentang tanggal
        $transactions = Transaction::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', '!=', 'cancelled')
            ->whereNull('voided_at')
            ->whereBetween('transaction_date', [$fromDate, $toDate])
            ->orderBy('id')
            ->get();

        // Kumpulkan nota dengan net_payable_amount basi
        $stalePayableFixes = [];
        foreach ($transactions as $tx) {
            $expectedPayable = max(0.0, round((float) $tx->total_amount - (float) ($tx->deposit_used ?? 0), 2));
            if ($tx->net_payable_amount !== null && abs((float) $tx->net_payable_amount - $expectedPayable) > 0.01) {
                $stalePayableFixes[] = [
                    'tx'       => $tx,
                    'old'      => (float) $tx->net_payable_amount,
                    'expected' => $expectedPayable,
                ];
            }
        }

        // 2. Kumpulkan duplikasi & kelebihan CashFlow income pada nota completed rentang tanggal
        $completedTxs = $transactions->where('status', 'completed')->keyBy('id');
        $refKeys = [];
        foreach ($completedTxs->keys() as $txId) {
            $refKeys[] = (string) $txId;
            $refKeys[] = 'TX-' . $txId;
        }

        $incomeFlowsByTx = collect();
        if (!empty($refKeys)) {
            $incomeFlowsByTx = CashFlow::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->where('type', 'income')
                ->whereIn('reference_id', $refKeys)
                ->where(function ($q) {
                    $q->whereNull('flow_type')
                      ->orWhere('flow_type', '!=', 'customer_deposit');
                })
                ->orderBy('id')
                ->get()
                ->groupBy(function ($cf) {
                    $ref = (string) ($cf->reference_id ?? '');
                    return str_starts_with($ref, 'TX-') ? (int) substr($ref, 3) : (int) $ref;
                });
        }

        $cashFlowFixes = [];
        foreach ($incomeFlowsByTx as $txId => $rows) {
            $tx = $completedTxs->get($txId);
            if (!$tx) {
                continue;
            }

            $expectedPayable = max(0.0, round((float) $tx->total_amount - (float) ($tx->deposit_used ?? 0), 2));
            $cfSum = round((float) $rows->sum('amount'), 2);

            if ($cfSum <= $expectedPayable + 0.01 && !($rows->count() > 1 && $cfSum > $expectedPayable + 0.01)) {
                continue;
            }

            // Prioritaskan flow_type sale_direct / debt_settlement dibanding expense/null, lalu id terkecil
            $sorted = $rows->sortBy(function ($cf) {
                $priority = in_array($cf->flow_type, ['sale_direct', 'debt_settlement'], true) ? 0 : 1;
                return sprintf('%d-%012d', $priority, (int) $cf->id);
            })->values();

            if ($expectedPayable <= 0.0) {
                $keep = null;
                $deleteRows = $sorted;
                $adjustAmountFrom = null;
                $adjustAmountTo = null;
            } else {
                $keep = $sorted->first();
                $deleteRows = $sorted->slice(1)->values();
                $adjustAmountFrom = abs((float) $keep->amount - $expectedPayable) > 0.01 ? (float) $keep->amount : null;
                $adjustAmountTo = $adjustAmountFrom !== null ? $expectedPayable : null;
            }

            $cashFlowFixes[] = [
                'tx'               => $tx,
                'expected_payable' => $expectedPayable,
                'before_sum'       => $cfSum,
                'excess_amount'    => round($cfSum - $expectedPayable, 2),
                'keep'             => $keep,
                'adjust_from'      => $adjustAmountFrom,
                'adjust_to'        => $adjustAmountTo,
                'delete_rows'      => $deleteRows,
            ];
        }

        // 3. Kumpulkan koreksi kategori salah klasifikasi
        $categoryFixes = [];
        if (!$skipCategories) {
            $rules = [
                'opex_fix' => [
                    'names'          => ['listrik', 'plastik', 'tali rafia'],
                    'target_type'    => 'Operasional',
                    'target_is_cogs' => 0,
                    'target_flow'    => 'expense',
                ],
                'piutang_fix' => [
                    'names'          => ['kasbon', 'kasbon karyawan'],
                    'target_type'    => 'Piutang Karyawan',
                    'target_is_cogs' => 0,
                    'target_flow'    => 'expense',
                ],
                'hpp_fix' => [
                    'names'          => ['beli es', 'es'],
                    'target_type'    => 'HPP',
                    'target_is_cogs' => 1,
                    'target_flow'    => 'stock_purchase',
                ],
            ];

            $categories = ExpenseCategory::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->get();

            foreach ($categories as $cat) {
                $normalized = strtolower(trim((string) $cat->name));
                foreach ($rules as $rule) {
                    if (!in_array($normalized, $rule['names'], true)) {
                        continue;
                    }

                    $catNeedsUpdate = ((int) $cat->is_cogs !== $rule['target_is_cogs'])
                        || ($hasCatType && $cat->category_type !== $rule['target_type']);

                    $cfQuery = CashFlow::withoutGlobalScopes()
                        ->where('business_id', $businessId)
                        ->where('category_id', $cat->id)
                        ->where('type', 'expense')
                        ->where(function ($outer) {
                            $outer->whereIn('flow_type', ['expense', 'stock_purchase'])
                                  ->orWhereNull('flow_type');
                        })
                        ->where(function ($q) use ($rule, $hasCfIsCogs) {
                            $q->whereNull('flow_type')
                              ->orWhere('flow_type', '!=', $rule['target_flow']);
                            if ($hasCfIsCogs) {
                                $q->orWhere('is_cogs', '!=', $rule['target_is_cogs']);
                            }
                        });

                    $matchingFlows = $cfQuery->get();

                    if ($catNeedsUpdate || $matchingFlows->isNotEmpty()) {
                        $categoryFixes[] = [
                            'category'       => $cat,
                            'target_type'    => $rule['target_type'],
                            'target_is_cogs' => $rule['target_is_cogs'],
                            'target_flow'    => $rule['target_flow'],
                            'cat_needs_upd'  => $catNeedsUpdate,
                            'cf_ids'         => $matchingFlows->pluck('id')->all(),
                            'cf_sum'         => round((float) $matchingFlows->sum('amount'), 2),
                        ];
                    }
                    break;
                }
            }
        }

        // Eksekusi perubahan jika --apply diberikan
        if ($apply) {
            DB::transaction(function () use ($stalePayableFixes, $cashFlowFixes, $categoryFixes, $businessId, $hasCatType, $hasCfIsCogs) {
                foreach ($stalePayableFixes as $fix) {
                    $fix['tx']->update(['net_payable_amount' => $fix['expected']]);
                }

                foreach ($cashFlowFixes as $fix) {
                    $tx = $fix['tx'];

                    if ($fix['keep'] !== null) {
                        $updateCf = [];
                        if ($fix['adjust_to'] !== null) {
                            $updateCf['amount'] = $fix['adjust_to'];
                        }
                        if (empty($fix['keep']->flow_type) || $fix['keep']->flow_type === 'expense') {
                            $updateCf['flow_type'] = 'sale_direct';
                        }
                        if (!empty($updateCf)) {
                            $fix['keep']->update($updateCf);
                        }
                    }

                    $deleteIds = $fix['delete_rows']->pluck('id')->all();
                    $deletedDupSum = round((float) $fix['delete_rows']->sum('amount'), 2);
                    if (!empty($deleteIds)) {
                        CashFlow::withoutGlobalScopes()->whereIn('id', $deleteIds)->delete();
                    }

                    if ($tx->customer_id && $deletedDupSum > 0) {
                        $customer = Customer::withoutGlobalScopes()->lockForUpdate()->find($tx->customer_id);
                        if ($customer) {
                            $newTotalPurchases = max(0.0, round((float) $customer->total_purchases - $deletedDupSum, 2));
                            $customer->update(['total_purchases' => $newTotalPurchases]);
                        }
                    }
                }

                foreach ($categoryFixes as $catFix) {
                    if ($catFix['cat_needs_upd']) {
                        $catPayload = ['is_cogs' => (bool) $catFix['target_is_cogs']];
                        if ($hasCatType) {
                            $catPayload['category_type'] = $catFix['target_type'];
                        }
                        $catFix['category']->update($catPayload);
                    }

                    if (!empty($catFix['cf_ids'])) {
                        $cfPayload = ['flow_type' => $catFix['target_flow']];
                        if ($hasCfIsCogs) {
                            $cfPayload['is_cogs'] = (bool) $catFix['target_is_cogs'];
                        }
                        CashFlow::withoutGlobalScopes()
                            ->whereIn('id', $catFix['cf_ids'])
                            ->update($cfPayload);
                    }
                }

                BranchCache::flush($businessId);
            });
        }

        // Tampilkan ringkasan
        $totalDeletedCfCount = collect($cashFlowFixes)->sum(fn ($f) => $f['delete_rows']->count());
        $totalAdjustedCfCount = collect($cashFlowFixes)->filter(fn ($f) => $f['adjust_to'] !== null)->count();
        $totalExcessRupiah = round((float) collect($cashFlowFixes)->sum('excess_amount'), 2);
        $totalCategoryCfCount = collect($categoryFixes)->sum(fn ($f) => count($f['cf_ids']));
        $totalCategoryCfRupiah = round((float) collect($categoryFixes)->sum('cf_sum'), 2);

        $this->table(
            ['Komponen Perbaikan', 'Jml Item', 'Total Nominal', 'Status'],
            [
                [
                    'Sinkronisasi net_payable_amount nota edit',
                    count($stalePayableFixes) . ' nota',
                    '-',
                    $apply ? 'DIPERBAIKI' : 'AKAN DIPERBAIKI',
                ],
                [
                    'Hapus duplikat & koreksi CashFlow income berlebih',
                    count($cashFlowFixes) . " nota (hapus {$totalDeletedCfCount}, ubah {$totalAdjustedCfCount})",
                    'Rp ' . number_format($totalExcessRupiah, 0, ',', '.'),
                    $apply ? 'DIPERBAIKI' : 'AKAN DIPERBAIKI',
                ],
                [
                    'Koreksi kategori salah tag (HPP/Opex/Piutang)',
                    count($categoryFixes) . " kategori ({$totalCategoryCfCount} mutasi kas)",
                    'Rp ' . number_format($totalCategoryCfRupiah, 0, ',', '.'),
                    $skipCategories ? 'DILEWATI' : ($apply ? 'DIPERBAIKI' : 'AKAN DIPERBAIKI'),
                ],
            ]
        );

        if (!empty($cashFlowFixes)) {
            $detailRows = collect($cashFlowFixes)->map(fn ($f) => [
                '#' . $f['tx']->id,
                'Rp ' . number_format($f['expected_payable'], 0, ',', '.'),
                'Rp ' . number_format($f['before_sum'], 0, ',', '.'),
                'Rp ' . number_format($f['excess_amount'], 0, ',', '.'),
                $f['keep'] ? ('CF#' . $f['keep']->id . ($f['adjust_to'] !== null ? ' -> ' . number_format($f['adjust_to'], 0, ',', '.') : '')) : 'HAPUS SEMUA',
                implode(', ', $f['delete_rows']->pluck('id')->map(fn ($id) => 'CF#' . $id)->all()) ?: '-',
            ])->all();

            $this->line('Detail Koreksi Nota:');
            $this->table(['Nota', 'Tagihan Seharusnya', 'CashFlow Sebelum', 'Selisih', 'Dipertahankan', 'Dihapus'], $detailRows);
        }

        if (!$apply) {
            $this->warn('Mode DRY-RUN selesai. Tidak ada data yang diubah. Tambahkan opsi --apply untuk menyimpan perbaikan.');
        } else {
            $this->info('Seluruh anomali berhasil diperbaiki dan cache telah dibersihkan.');
        }

        return 0;
    }
}
