<?php

namespace App\Services\Admin;

use App\Models\Branch;
use App\Models\CashFlow;
use App\Models\CashierShiftClosing;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionEditLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

class DailyAnomalyAndonService
{
    public const HIGH_RISK_EXPENSE_THRESHOLD = 300000.0;

    /**
     * Menganalisis seluruh anomali keuangan, bukti audit, edit nota, shift kasir,
     * dan opname mismatch untuk satu bisnis pada tanggal tertentu (lintas cabang).
     */
    public function analyzeBusinessDate(int $businessId, ?Carbon $targetDate = null): array
    {
        $date = ($targetDate ? $targetDate->copy() : Carbon::now('Asia/Jakarta'))->timezone('Asia/Jakarta');
        $dateStr = $date->toDateString();
        $dayStart = $date->copy()->startOfDay();
        $dayEnd = $date->copy()->endOfDay();

        $branches = Branch::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->pluck('name', 'id');

        // 1. Selisih Laci Kasir (Cash Over/Short) pada shift yang sudah ditutup
        $shiftVariances = CashierShiftClosing::withoutGlobalScopes()
            ->with([
                'branch' => fn ($q) => $q->withoutGlobalScopes(),
                'user' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->where('business_id', $businessId)
            ->whereDate('date', $dateStr)
            ->whereRaw('ABS(variance) >= 1')
            ->orderByRaw('ABS(variance) DESC')
            ->get()
            ->map(function (CashierShiftClosing $closing) use ($branches) {
                return [
                    'id' => $closing->id,
                    'branch_name' => $closing->branch?->name ?? $branches->get($closing->branch_id, 'Cabang #' . ($closing->branch_id ?? 0)),
                    'cashier_name' => $closing->user?->name ?? 'Kasir',
                    'shift_code' => $closing->shift_code ?: 'default',
                    'expected_drawer_cash' => (float) $closing->expected_drawer_cash,
                    'actual_cash_counted' => (float) $closing->actual_cash_counted,
                    'variance' => (float) $closing->variance,
                    'notes' => $closing->notes,
                ];
            })
            ->values()
            ->all();

        // 2. Cabang aktif yang ada aktivitas kas laci pada tanggal tersebut namun belum tutup shift
        $closedBranchIds = CashierShiftClosing::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->whereDate('date', $dateStr)
            ->pluck('branch_id')
            ->filter()
            ->unique()
            ->all();

        $cashSalesCountsByBranch = Transaction::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', '!=', 'cancelled')
            ->where('payment_method', 'cash')
            ->whereBetween('transaction_date', [$dayStart, $dayEnd])
            ->whereNotNull('branch_id')
            ->selectRaw('branch_id, COUNT(*) as tx_count')
            ->groupBy('branch_id')
            ->pluck('tx_count', 'branch_id');

        $drawerExpenseCountsByBranch = CashFlow::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('type', 'expense')
            ->whereDate('date', $dateStr)
            ->where(function ($q) {
                $q->where('affects_drawer', 1)
                  ->orWhere('funding_source', 'drawer');
            })
            ->whereNotNull('branch_id')
            ->selectRaw('branch_id, COUNT(*) as cf_count')
            ->groupBy('branch_id')
            ->pluck('cf_count', 'branch_id');

        $missingShiftClosings = [];
        foreach ($branches as $branchId => $branchName) {
            if (in_array($branchId, $closedBranchIds, true)) {
                continue;
            }
            $cashTxCount = (int) ($cashSalesCountsByBranch->get($branchId, 0));
            $drawerCfCount = (int) ($drawerExpenseCountsByBranch->get($branchId, 0));
            if ($cashTxCount > 0 || $drawerCfCount > 0) {
                $missingShiftClosings[] = [
                    'branch_id' => (int) $branchId,
                    'branch_name' => (string) $branchName,
                    'cash_tx_count' => $cashTxCount,
                    'drawer_expense_count' => $drawerCfCount,
                ];
            }
        }

        // 3. Pengeluaran Jalur Merah (tanpa foto struk ATAU nominal >= Rp 300.000)
        $hasReceiptCol = Schema::hasColumn('cash_flow', 'receipt_image');
        $highRiskExpensesQuery = CashFlow::withoutGlobalScopes()
            ->with([
                'category' => fn ($q) => $q->withoutGlobalScopes(),
                'createdBy' => fn ($q) => $q->withoutGlobalScopes(),
                'branch' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->where('business_id', $businessId)
            ->where('type', 'expense')
            ->whereDate('date', $dateStr)
            ->where(function ($q) {
                $q->whereNull('flow_type')
                  ->orWhere('flow_type', '!=', 'cash_handover');
            });

        $highRiskExpensesQuery->where(function ($q) use ($hasReceiptCol) {
            $q->where('amount', '>=', self::HIGH_RISK_EXPENSE_THRESHOLD);
            if ($hasReceiptCol) {
                $q->orWhereNull('receipt_image')
                  ->orWhere('receipt_image', '');
            }
        });

        $highRiskExpenses = $highRiskExpensesQuery
            ->orderByDesc('amount')
            ->get()
            ->map(function (CashFlow $expense) use ($branches, $hasReceiptCol) {
                $reasons = [];
                if ($hasReceiptCol && empty($expense->receipt_image)) {
                    $reasons[] = 'Tanpa Struk';
                }
                if ((float) $expense->amount >= self::HIGH_RISK_EXPENSE_THRESHOLD) {
                    $reasons[] = 'Nominal >= Rp 300.000';
                }

                return [
                    'id' => $expense->id,
                    'branch_name' => $expense->branch?->name ?? $branches->get($expense->branch_id, 'Cabang #' . ($expense->branch_id ?? 0)),
                    'category_name' => $expense->category?->name ?? 'Pengeluaran',
                    'cashier_name' => $expense->createdBy?->name ?? 'Kasir',
                    'description' => $expense->description ?: '-',
                    'amount' => (float) $expense->amount,
                    'reasons' => $reasons,
                ];
            })
            ->values()
            ->all();

        // 4. Pembayaran / Pelunasan Non-Tunai tanpa Bukti WA
        $hasProofCol = Schema::hasColumn('transactions', 'payment_proof');
        $unprovenNonCashPayments = [];
        if ($hasProofCol) {
            $unprovenNonCashPayments = Transaction::withoutGlobalScopes()
                ->with([
                    'customer' => fn ($q) => $q->withoutGlobalScopes(),
                    'createdBy' => fn ($q) => $q->withoutGlobalScopes(),
                    'branch' => fn ($q) => $q->withoutGlobalScopes(),
                ])
                ->where('business_id', $businessId)
                ->where('payment_status', 'paid')
                ->where('status', '!=', 'cancelled')
                ->where('payment_method', '!=', 'cash')
                ->where(function ($q) use ($dateStr) {
                    $q->whereDate('transaction_date', $dateStr)
                      ->orWhereDate('updated_at', $dateStr);
                })
                ->where(function ($q) {
                    $q->whereNull('payment_proof')
                      ->orWhere('payment_proof', '');
                })
                ->orderByDesc('total_amount')
                ->get()
                ->map(function (Transaction $tx) use ($branches) {
                    return [
                        'id' => $tx->id,
                        'invoice_number' => '#' . str_pad((string) $tx->id, 6, '0', STR_PAD_LEFT),
                        'branch_name' => $tx->branch?->name ?? $branches->get($tx->branch_id, 'Cabang #' . ($tx->branch_id ?? 0)),
                        'customer_name' => $tx->customer?->name ?? 'Pelanggan Umum',
                        'cashier_name' => $tx->createdBy?->name ?? 'Kasir',
                        'payment_method' => strtoupper((string) $tx->payment_method),
                        'total_amount' => (float) $tx->total_amount,
                    ];
                })
                ->values()
                ->all();
        }

        // 5. Transaksi yang Diedit pada tanggal tersebut
        $editedTransactions = [];
        if (Schema::hasTable('transaction_edit_logs')) {
            $editedTransactions = TransactionEditLog::withoutGlobalScopes()
                ->with([
                    'editor' => fn ($q) => $q->withoutGlobalScopes(),
                    'branch' => fn ($q) => $q->withoutGlobalScopes(),
                ])
                ->where('business_id', $businessId)
                ->whereBetween('created_at', [$dayStart, $dayEnd])
                ->orderByDesc('created_at')
                ->get()
                ->map(function (TransactionEditLog $log) use ($branches) {
                    return [
                        'id' => $log->id,
                        'transaction_id' => $log->transaction_id,
                        'invoice_number' => '#' . str_pad((string) $log->transaction_id, 6, '0', STR_PAD_LEFT),
                        'branch_name' => $log->branch?->name ?? $branches->get($log->branch_id, 'Cabang #' . ($log->branch_id ?? 0)),
                        'editor_name' => $log->editor?->name ?? 'Pengguna',
                        'editor_role' => $log->editor_role ?: '-',
                        'before_total' => (float) $log->before_total,
                        'after_total' => (float) $log->after_total,
                        'amount_diff' => (float) $log->amount_diff,
                        'edit_reason' => $log->edit_reason ?: '-',
                        'elapsed_label' => $log->elapsed_label,
                    ];
                })
                ->values()
                ->all();
        }

        // 6. Opname Mismatch (selisih fisik stok vs sistem)
        $opnameMismatches = StockMovement::withoutGlobalScopes()
            ->with([
                'product' => fn ($q) => $q->withoutGlobalScopes(),
                'createdBy' => fn ($q) => $q->withoutGlobalScopes(),
                'branch' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->where('business_id', $businessId)
            ->whereBetween('created_at', [$dayStart, $dayEnd])
            ->whereIn('type', ['adjustment', 'opname'])
            ->where('quantity', '!=', 0)
            ->orderByDesc('created_at')
            ->get()
            ->map(function (StockMovement $movement) use ($branches) {
                $qty = (int) $movement->quantity;
                $unitCost = (float) ($movement->unit_cost ?? 0);

                return [
                    'id' => $movement->id,
                    'branch_name' => $movement->branch?->name ?? $branches->get($movement->branch_id, 'Cabang #' . ($movement->branch_id ?? 0)),
                    'product_name' => $movement->product?->name ?? 'Produk #' . $movement->product_id,
                    'cashier_name' => $movement->createdBy?->name ?? 'Staf',
                    'quantity' => $qty,
                    'unit_cost' => $unitCost,
                    'estimated_value' => abs($qty) * $unitCost,
                    'notes' => $movement->notes ?: '-',
                ];
            })
            ->values()
            ->all();

        $summary = [
            'shift_variances_count' => count($shiftVariances),
            'missing_shift_closings_count' => count($missingShiftClosings),
            'high_risk_expenses_count' => count($highRiskExpenses),
            'unproven_non_cash_count' => count($unprovenNonCashPayments),
            'edited_transactions_count' => count($editedTransactions),
            'opname_mismatches_count' => count($opnameMismatches),
        ];
        $summary['total_anomalies'] = array_sum($summary);

        return [
            'business_id' => $businessId,
            'date' => $dateStr,
            'formatted_date' => $date->locale('id')->translatedFormat('d F Y'),
            'summary' => $summary,
            'shift_variances' => $shiftVariances,
            'missing_shift_closings' => $missingShiftClosings,
            'high_risk_expenses' => $highRiskExpenses,
            'unproven_non_cash_payments' => $unprovenNonCashPayments,
            'edited_transactions' => $editedTransactions,
            'opname_mismatches' => $opnameMismatches,
        ];
    }
}
