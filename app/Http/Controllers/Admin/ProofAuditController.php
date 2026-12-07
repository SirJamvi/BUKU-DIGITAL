<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashFlow;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

class ProofAuditController extends Controller
{
    public const RED_LANE_EXPENSE_THRESHOLD = 300000;

    /**
     * Menampilkan Halaman Pusat Audit Bukti Kasir:
     * - Bukti Nota Pengeluaran (Expenses)
     * - Bukti Pembayaran / Transfer Non-Tunai WA (Pelunasan Piutang / Kasbon)
     * Mendukung filter Hari Ini, Kemarin, Hari Sebelum-sebelumnya, serta Jalur Merah vs Jalur Hijau.
     */
    public function index(Request $request): View
    {
        $businessId = Auth::user()->business_id;

        // 1. Tentukan rentang tanggal filter
        $quickDate = $request->input('quick_date', 'today');
        $today = Carbon::today();

        if ($quickDate === 'yesterday') {
            $startDate = Carbon::yesterday()->format('Y-m-d');
            $endDate = Carbon::yesterday()->format('Y-m-d');
        } elseif ($quickDate === 'last_7_days') {
            $startDate = Carbon::today()->subDays(6)->format('Y-m-d');
            $endDate = Carbon::today()->format('Y-m-d');
        } elseif ($quickDate === 'custom' || $request->filled('start_date')) {
            $startDate = $request->input('start_date', $today->format('Y-m-d'));
            $endDate = $request->input('end_date', $startDate);
        } else {
            // Default Hari Ini
            $startDate = $today->format('Y-m-d');
            $endDate = $today->format('Y-m-d');
            $quickDate = 'today';
        }

        $activeTab = $request->input('tab', 'all');
        $lane = in_array($request->input('lane'), ['all', 'red', 'green'], true)
            ? $request->input('lane')
            : 'all';

        $hasReceiptCol = Schema::hasColumn('cash_flow', 'receipt_image');
        $hasProofCol = Schema::hasColumn('transactions', 'payment_proof');
        $hasProofVerifiedColCf = Schema::hasColumn('cash_flow', 'proof_verified_at');
        $hasProofVerifiedColTx = Schema::hasColumn('transactions', 'proof_verified_at');
        $hasEditLogsTable = Schema::hasTable('transaction_edit_logs');

        // 2. Query Bukti Pengeluaran (Expenses)
        $expenseQuery = CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->whereBetween('date', [$startDate, $endDate])
            ->with(['category', 'createdBy', 'proofVerifiedBy']);

        // Filter opsi bukti pengeluaran jika dipilih
        if ($request->input('expense_filter') === 'with_proof') {
            $expenseQuery->whereNotNull('receipt_image')->where('receipt_image', '!=', '');
        } elseif ($request->input('expense_filter') === 'without_proof') {
            $expenseQuery->where(function ($q) {
                $q->whereNull('receipt_image')->orWhere('receipt_image', '');
            });
        } elseif ($request->input('expense_filter') === 'unverified') {
            $expenseQuery->whereNull('proof_verified_at');
        }

        $this->applyExpenseLaneFilter($expenseQuery, $lane, $hasReceiptCol);

        if ($lane === 'all') {
            $redCaseSql = $hasReceiptCol
                ? "(receipt_image IS NULL OR receipt_image = '' OR amount >= ?)"
                : '(amount >= ?)';
            if ($hasProofVerifiedColCf) {
                $expenseQuery->orderByRaw(
                    "CASE WHEN proof_verified_at IS NULL AND {$redCaseSql} THEN 0 ELSE 1 END ASC",
                    [self::RED_LANE_EXPENSE_THRESHOLD]
                );
            } else {
                $expenseQuery->orderByRaw(
                    "CASE WHEN {$redCaseSql} THEN 0 ELSE 1 END ASC",
                    [self::RED_LANE_EXPENSE_THRESHOLD]
                );
            }
        }

        $expenses = $expenseQuery->latest('date')->latest('id')->paginate(15, ['*'], 'expenses_page')->withQueryString();

        // 3. Query Bukti Pelunasan Non-Tunai (Transactions)
        $viewMode = $request->input('view_mode', 'grouped');

        if ($viewMode === 'grouped') {
            // =========================================================================
            // MODE RANGKUMAN PER TRANSFER (RINGKAS - DEFAULT):
            // Transaksi yang dilunasi dengan 1 bukti transfer WA (bulk) dikelompokkan
            // menjadi 1 baris utama sesuai mutasi rekening, dengan accordion rincian nota.
            // =========================================================================
            $innerQuery = $this->baseNonCashPaymentsQuery($businessId, $startDate, $endDate);

            if ($request->input('payment_filter') === 'with_proof') {
                $innerQuery->whereNotNull('payment_proof')->where('payment_proof', '!=', '');
            } elseif ($request->input('payment_filter') === 'without_proof') {
                $innerQuery->where(function ($q) {
                    $q->whereNull('payment_proof')->orWhere('payment_proof', '');
                });
            } elseif ($request->input('payment_filter') === 'unverified') {
                $innerQuery->whereNull('proof_verified_at');
            }

            $missingProofExpr = $hasProofCol
                ? "CASE WHEN payment_proof IS NULL OR payment_proof = '' THEN 1 ELSE 0 END"
                : '0';
            $hasEditExpr = $hasEditLogsTable
                ? 'CASE WHEN EXISTS (SELECT 1 FROM transaction_edit_logs WHERE transaction_edit_logs.transaction_id = transactions.id) THEN 1 ELSE 0 END'
                : '0';
            $batchKeyExpr = $hasProofCol
                ? "CASE WHEN payment_proof IS NOT NULL AND payment_proof != '' THEN payment_proof ELSE CONCAT('single_', id) END"
                : "CONCAT('single_', id)";

            $innerQuery->select([
                'id',
                'total_amount',
                'updated_at',
                'proof_verified_at',
                \Illuminate\Support\Facades\DB::raw("{$missingProofExpr} as is_missing_proof"),
                \Illuminate\Support\Facades\DB::raw("{$hasEditExpr} as has_edit_logs"),
                \Illuminate\Support\Facades\DB::raw("{$batchKeyExpr} as batch_key"),
            ]);

            $paymentsQuery = \Illuminate\Support\Facades\DB::table($innerQuery, 't')
                ->select([
                    't.batch_key',
                    \Illuminate\Support\Facades\DB::raw('MAX(t.id) as latest_id'),
                    \Illuminate\Support\Facades\DB::raw('COUNT(t.id) as batch_count'),
                    \Illuminate\Support\Facades\DB::raw('SUM(t.total_amount) as total_batch_amount'),
                    \Illuminate\Support\Facades\DB::raw('MAX(t.updated_at) as batch_updated_at'),
                    \Illuminate\Support\Facades\DB::raw('MIN(t.proof_verified_at) as batch_verified_at'),
                    \Illuminate\Support\Facades\DB::raw('MAX(t.is_missing_proof) as batch_missing_proof'),
                    \Illuminate\Support\Facades\DB::raw('MAX(t.has_edit_logs) as batch_has_edits'),
                ])
                ->groupBy('t.batch_key');

            if ($lane === 'red') {
                $paymentsQuery->havingRaw('MAX(t.is_missing_proof) = 1 OR MAX(t.has_edit_logs) = 1');
            } elseif ($lane === 'green') {
                $paymentsQuery->havingRaw('MAX(t.is_missing_proof) = 0 AND MAX(t.has_edit_logs) = 0');
            } else {
                $paymentsQuery->orderByRaw('CASE WHEN MIN(t.proof_verified_at) IS NULL AND (MAX(t.is_missing_proof) = 1 OR MAX(t.has_edit_logs) = 1) THEN 0 ELSE 1 END ASC');
            }

            $payments = $paymentsQuery
                ->orderByDesc('batch_updated_at')
                ->paginate(15, ['*'], 'payments_page')
                ->withQueryString();

            // Eager-load seluruh detail transaksi untuk batch pada halaman ini
            $batchItems = collect($payments->items());
            $proofPaths = $batchItems->pluck('batch_key')->filter(fn ($k) => !str_starts_with($k, 'single_'))->values();
            $singleIds = $batchItems->pluck('batch_key')->filter(fn ($k) => str_starts_with($k, 'single_'))->map(fn ($k) => (int) substr($k, 7))->values();

            $loadedTransactions = collect();
            if ($proofPaths->isNotEmpty() || $singleIds->isNotEmpty()) {
                $txLoadQuery = Transaction::where('business_id', $businessId)
                    ->where('status', '!=', 'cancelled')
                    ->where(function ($q) use ($proofPaths, $singleIds) {
                        if ($proofPaths->isNotEmpty()) {
                            $q->whereIn('payment_proof', $proofPaths);
                        }
                        if ($singleIds->isNotEmpty()) {
                            $q->orWhereIn('id', $singleIds);
                        }
                    })
                    ->with(['customer', 'createdBy', 'proofVerifiedBy']);

                if ($hasEditLogsTable) {
                    $txLoadQuery->withCount('editLogs');
                }

                $loadedTransactions = $txLoadQuery
                    ->orderBy('id', 'asc')
                    ->get()
                    ->groupBy(function ($item) {
                        return (!empty($item->payment_proof)) ? $item->payment_proof : ('single_' . $item->id);
                    });
            }

            $bulkGroups = $loadedTransactions;
        } else {
            // Mode Rinci per Nota Satuan
            $txQuery = $this->baseNonCashPaymentsQuery($businessId, $startDate, $endDate)
                ->with(['customer', 'createdBy', 'proofVerifiedBy']);

            if ($hasEditLogsTable) {
                $txQuery->withCount('editLogs');
            }

            if ($request->input('payment_filter') === 'with_proof') {
                $txQuery->whereNotNull('payment_proof')->where('payment_proof', '!=', '');
            } elseif ($request->input('payment_filter') === 'without_proof') {
                $txQuery->where(function ($q) {
                    $q->whereNull('payment_proof')->orWhere('payment_proof', '');
                });
            } elseif ($request->input('payment_filter') === 'unverified') {
                $txQuery->whereNull('proof_verified_at');
            }

            $this->applyTransactionLaneFilter($txQuery, $lane, $hasProofCol, $hasEditLogsTable);

            if ($lane === 'all') {
                $txRedCond = $this->transactionRedLaneSql($hasProofCol, $hasEditLogsTable);
                if ($txRedCond !== '0 = 1') {
                    if ($hasProofVerifiedColTx) {
                        $txQuery->orderByRaw("CASE WHEN proof_verified_at IS NULL AND ({$txRedCond}) THEN 0 ELSE 1 END ASC");
                    } else {
                        $txQuery->orderByRaw("CASE WHEN ({$txRedCond}) THEN 0 ELSE 1 END ASC");
                    }
                }
            }

            $payments = $txQuery->latest('updated_at')->paginate(15, ['*'], 'payments_page')->withQueryString();

            $proofPaths = $payments->pluck('payment_proof')->filter()->unique()->values();
            $bulkGroups = collect();
            if ($proofPaths->isNotEmpty()) {
                $bulkQuery = Transaction::where('business_id', $businessId)
                    ->whereIn('payment_proof', $proofPaths)
                    ->with(['customer', 'createdBy']);
                if ($hasEditLogsTable) {
                    $bulkQuery->withCount('editLogs');
                }
                $bulkGroups = $bulkQuery->orderBy('id', 'asc')->get()->groupBy('payment_proof');
            }
            $loadedTransactions = $bulkGroups;
        }

        // 4. Ringkasan Statistik untuk Banner/Dashboard Audit + Jalur Merah/Hijau
        $baseExpensesQuery = CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->whereBetween('date', [$startDate, $endDate]);

        $totalExpensesAmount = (clone $baseExpensesQuery)->sum('amount');
        $totalExpensesCount = (clone $baseExpensesQuery)->count();
        $expensesWithProofCount = $hasReceiptCol
            ? (clone $baseExpensesQuery)->whereNotNull('receipt_image')->where('receipt_image', '!=', '')->count()
            : 0;

        $redExpensesQuery = (clone $baseExpensesQuery);
        $this->applyExpenseLaneFilter($redExpensesQuery, 'red', $hasReceiptCol);
        $redLaneExpensesCount = (clone $redExpensesQuery)->count();
        $redLaneExpensesUnverified = $hasProofVerifiedColCf
            ? (clone $redExpensesQuery)->whereNull('proof_verified_at')->count()
            : $redLaneExpensesCount;
        $greenLaneExpensesCount = max(0, $totalExpensesCount - $redLaneExpensesCount);

        $basePaymentsQuery = $this->baseNonCashPaymentsQuery($businessId, $startDate, $endDate);
        $totalPaymentsAmount = (clone $basePaymentsQuery)->sum('total_amount');
        $totalPaymentsCount = (clone $basePaymentsQuery)->count();

        $batchKeyColSql = $hasProofCol
            ? "CASE WHEN payment_proof IS NOT NULL AND payment_proof != '' THEN payment_proof ELSE CONCAT('single_', id) END"
            : "CONCAT('single_', id)";
        $totalPaymentBatchesCount = (clone $basePaymentsQuery)
            ->distinct()
            ->count(\Illuminate\Support\Facades\DB::raw($batchKeyColSql));

        $paymentsWithProofCount = $hasProofCol
            ? (clone $basePaymentsQuery)->whereNotNull('payment_proof')->where('payment_proof', '!=', '')->count()
            : 0;

        $redPaymentsQuery = (clone $basePaymentsQuery);
        $this->applyTransactionLaneFilter($redPaymentsQuery, 'red', $hasProofCol, $hasEditLogsTable);
        $redLanePaymentsCount = (clone $redPaymentsQuery)
            ->distinct()
            ->count(\Illuminate\Support\Facades\DB::raw($batchKeyColSql));
        $redLanePaymentsUnverified = $hasProofVerifiedColTx
            ? (clone $redPaymentsQuery)->whereNull('proof_verified_at')->distinct()->count(\Illuminate\Support\Facades\DB::raw($batchKeyColSql))
            : $redLanePaymentsCount;
        $greenLanePaymentsCount = max(0, $totalPaymentBatchesCount - $redLanePaymentsCount);

        $totalRedLaneCount = $redLaneExpensesCount + $redLanePaymentsCount;
        $totalRedLaneUnverified = $redLaneExpensesUnverified + $redLanePaymentsUnverified;
        $totalGreenLaneCount = $greenLaneExpensesCount + $greenLanePaymentsCount;
        $redLaneExpenseThreshold = self::RED_LANE_EXPENSE_THRESHOLD;

        $unverifiedTotal = 0;
        if ($hasProofVerifiedColCf) {
            $unverifiedTotal += (clone $baseExpensesQuery)
                ->whereNotNull('receipt_image')
                ->where('receipt_image', '!=', '')
                ->whereNull('proof_verified_at')
                ->count();
        }
        if ($hasProofVerifiedColTx) {
            $unverifiedTotal += (clone $basePaymentsQuery)
                ->whereNotNull('payment_proof')
                ->where('payment_proof', '!=', '')
                ->whereNull('proof_verified_at')
                ->distinct()
                ->count(\Illuminate\Support\Facades\DB::raw($batchKeyColSql));
        }

        return view('admin.proof_audit.index', compact(
            'expenses',
            'payments',
            'bulkGroups',
            'loadedTransactions',
            'viewMode',
            'startDate',
            'endDate',
            'quickDate',
            'activeTab',
            'lane',
            'totalExpensesAmount',
            'totalExpensesCount',
            'expensesWithProofCount',
            'totalPaymentsAmount',
            'totalPaymentsCount',
            'totalPaymentBatchesCount',
            'paymentsWithProofCount',
            'unverifiedTotal',
            'redLaneExpensesCount',
            'greenLaneExpensesCount',
            'redLaneExpensesUnverified',
            'redLanePaymentsCount',
            'greenLanePaymentsCount',
            'redLanePaymentsUnverified',
            'totalRedLaneCount',
            'totalRedLaneUnverified',
            'totalGreenLaneCount',
            'redLaneExpenseThreshold'
        ));
    }

    /**
     * Query dasar transaksi pelunasan non-tunai dalam rentang tanggal audit.
     */
    private function baseNonCashPaymentsQuery(int $businessId, string $startDate, string $endDate)
    {
        return Transaction::where('business_id', $businessId)
            ->where('payment_status', 'paid')
            ->where('status', '!=', 'cancelled')
            ->where('payment_method', '!=', 'cash')
            ->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('transaction_date', [$startDate . ' 00:00:00', $endDate . ' 23:59:59'])
                  ->orWhereBetween('updated_at', [$startDate . ' 00:00:00', $endDate . ' 23:59:59']);
            });
    }

    /**
     * Filter Jalur Merah vs Jalur Hijau untuk Pengeluaran Kasir.
     */
    private function applyExpenseLaneFilter($query, string $lane, bool $hasReceiptCol): void
    {
        if ($lane === 'red') {
            $query->where(function ($q) use ($hasReceiptCol) {
                $q->where('amount', '>=', self::RED_LANE_EXPENSE_THRESHOLD);
                if ($hasReceiptCol) {
                    $q->orWhereNull('receipt_image')->orWhere('receipt_image', '');
                }
            });
        } elseif ($lane === 'green') {
            $query->where('amount', '<', self::RED_LANE_EXPENSE_THRESHOLD);
            if ($hasReceiptCol) {
                $query->whereNotNull('receipt_image')->where('receipt_image', '!=', '');
            }
        }
    }

    /**
     * Filter Jalur Merah vs Jalur Hijau untuk Transaksi Pelunasan Non-Tunai.
     */
    private function applyTransactionLaneFilter($query, string $lane, bool $hasProofCol, bool $hasEditLogsTable): void
    {
        if ($lane === 'red') {
            $query->where(function ($q) use ($hasProofCol, $hasEditLogsTable) {
                if ($hasProofCol) {
                    $q->whereNull('payment_proof')->orWhere('payment_proof', '');
                }
                if ($hasEditLogsTable) {
                    $method = $hasProofCol ? 'orWhereExists' : 'whereExists';
                    $q->{$method}(function ($sub) {
                        $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                            ->from('transaction_edit_logs')
                            ->whereColumn('transaction_edit_logs.transaction_id', 'transactions.id');
                    });
                }
                if (!$hasProofCol && !$hasEditLogsTable) {
                    $q->whereRaw('1 = 0');
                }
            });
        } elseif ($lane === 'green') {
            if ($hasProofCol) {
                $query->whereNotNull('payment_proof')->where('payment_proof', '!=', '');
            }
            if ($hasEditLogsTable) {
                $query->whereNotExists(function ($sub) {
                    $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                        ->from('transaction_edit_logs')
                        ->whereColumn('transaction_edit_logs.transaction_id', 'transactions.id');
                });
            }
        }
    }

    private function transactionRedLaneSql(bool $hasProofCol, bool $hasEditLogsTable): string
    {
        $parts = [];
        if ($hasProofCol) {
            $parts[] = "payment_proof IS NULL OR payment_proof = ''";
        }
        if ($hasEditLogsTable) {
            $parts[] = 'EXISTS (SELECT 1 FROM transaction_edit_logs WHERE transaction_edit_logs.transaction_id = transactions.id)';
        }

        return empty($parts) ? '0 = 1' : implode(' OR ', $parts);
    }

    /**
     * Verifikasi bukti nota pengeluaran oleh Admin.
     */
    public function verifyExpense(CashFlow $expense): RedirectResponse
    {
        if ($expense->business_id !== Auth::user()->business_id) {
            abort(403);
        }

        $expense->update([
            'proof_verified_at' => now(),
            'proof_verified_by' => Auth::id(),
        ]);

        \App\Support\BranchCache::flush(Auth::user()->business_id);

        return back()->with('success', 'Bukti nota pengeluaran #' . $expense->id . ' berhasil diverifikasi.');
    }

    /**
     * Batalkan verifikasi bukti nota pengeluaran.
     */
    public function unverifyExpense(CashFlow $expense): RedirectResponse
    {
        if ($expense->business_id !== Auth::user()->business_id) {
            abort(403);
        }

        $expense->update([
            'proof_verified_at' => null,
            'proof_verified_by' => null,
        ]);

        \App\Support\BranchCache::flush(Auth::user()->business_id);

        return back()->with('success', 'Status verifikasi nota #' . $expense->id . ' telah dibatalkan.');
    }

    /**
     * Verifikasi bukti transfer pelunasan non-tunai oleh Admin (Cocok dengan Mutasi).
     * Jika transaksi merupakan bagian dari pelunasan bulk (berbagi payment_proof),
     * seluruh transaksi dalam batch tersebut diverifikasi sekaligus.
     */
    public function verifyPayment(Transaction $transaction): RedirectResponse
    {
        if ($transaction->business_id !== Auth::user()->business_id) {
            abort(403);
        }

        $businessId = Auth::user()->business_id;

        if (!empty($transaction->payment_proof)) {
            $count = Transaction::where('business_id', $businessId)
                ->where('payment_proof', $transaction->payment_proof)
                ->update([
                    'proof_verified_at' => now(),
                    'proof_verified_by' => Auth::id(),
                ]);

            if ($count > 1) {
                \App\Support\BranchCache::flush($businessId);
                return back()->with('success', "Bukti transfer Bulk ({$count} transaksi) berhasil diverifikasi cocok mutasi.");
            }
        } else {
            $transaction->update([
                'proof_verified_at' => now(),
                'proof_verified_by' => Auth::id(),
            ]);
        }

        \App\Support\BranchCache::flush($businessId);

        return back()->with('success', 'Bukti pembayaran transaksi #' . $transaction->id . ' berhasil diverifikasi sesuai mutasi.');
    }

    /**
     * Batalkan verifikasi bukti pembayaran.
     * Jika transaksi merupakan bagian dari pelunasan bulk, batalkan verifikasi seluruh batch.
     */
    public function unverifyPayment(Transaction $transaction): RedirectResponse
    {
        if ($transaction->business_id !== Auth::user()->business_id) {
            abort(403);
        }

        $businessId = Auth::user()->business_id;

        if (!empty($transaction->payment_proof)) {
            $count = Transaction::where('business_id', $businessId)
                ->where('payment_proof', $transaction->payment_proof)
                ->update([
                    'proof_verified_at' => null,
                    'proof_verified_by' => null,
                ]);

            if ($count > 1) {
                \App\Support\BranchCache::flush($businessId);
                return back()->with('success', "Status verifikasi untuk seluruh {$count} transaksi pada bukti transfer Bulk ini telah dibatalkan.");
            }
        } else {
            $transaction->update([
                'proof_verified_at' => null,
                'proof_verified_by' => null,
            ]);
        }

        \App\Support\BranchCache::flush($businessId);

        return back()->with('success', 'Status verifikasi transaksi #' . $transaction->id . ' telah dibatalkan.');
    }
}
