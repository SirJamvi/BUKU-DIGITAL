<?php

namespace App\Services\Admin;

use App\Models\CashFlow;
use App\Models\Transaction;
use App\Models\ExpenseCategory;
use App\Models\CapitalTracking;
use App\Models\OwnerProfit;
use App\Models\OwnerExpense;
use App\Models\Branch;
use App\Models\BranchMonthlyClosing;
use App\Support\BranchCache;
use App\Support\BranchContext;
use App\Support\CashFlowPresentation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\PaymentMethod;
use App\Services\Accounting\CogsCalculator;
use Carbon\Carbon;
use App\Services\Accounting\AccountingPeriodGuard;

class FinancialService
{
    /**
     * Mengambil daftar metode pembayaran aktif
     */
    public function getPaymentMethods()
    {
        return PaymentMethod::where('business_id', Auth::user()->business_id)
            ->active()
            ->orderBy('name')
            ->get();
    }

    /**
     * Menghitung Saldo Uang Es per Metode Pembayaran & Jembatan Rekonsiliasi Laba vs Kas
     * mengikuti rentang filter tanggal yang dipilih Admin.
     *
     * Aturan Bisnis Krusial:
     * 1. Setoran akhir shift kasir (`cash_handover`) adalah perpindahan internal uang tunai dari
     *    Laci Kasir ke Simpanan Cash Owner sebelum tutup buku — BUKAN pengeluaran usaha, sehingga
     *    TIDAK memotong total saldo kartu Cash perusahaan (hanya memecah posisi: Laci vs Owner).
     * 2. Pengeluaran Gaji dari Payroll (`salary_external`) menggunakan Uang Es yang disimpan Owner,
     *    sehingga tetap memotong Laba Bersih dan memotong saldo metode pembayaran yang dipilih (Cash/Dana/Bank).
     */
    private function buildCashBalanceAndReconciliation(
        int $businessId,
        array $filters,
        iterable $transactions,
        float $totalIncome,
        float $totalCogs,
        float $totalExpense,
        float $netProfit
    ): array {
        $methods = PaymentMethod::where('business_id', $businessId)->active()->get();
        $activeSlugs = $methods->pluck('slug')->map(fn ($s) => strtolower(trim((string) $s)))->all();

        $cashFlowQuery = CashFlow::where('business_id', $businessId)
            ->whereIn('type', ['income', 'expense'])
            ->with(['category:id,name,is_cogs,category_type,type'])
            ->select([
                'id',
                'business_id',
                'branch_id',
                'type',
                'flow_type',
                'category_id',
                'is_cogs',
                'payment_method',
                'funding_source',
                'affects_drawer',
                'amount',
                'reference_id',
                'reference_type',
                'description',
                'date',
            ]);

        $this->applyDateFilters($cashFlowQuery, $filters, 'date');
        $periodCashFlows = $cashFlowQuery->get();

        // Kumpulkan ID transaksi penjualan selesai pada periode ini & pemakaian saldo deposit
        $periodCompletedTxIds = [];
        $expectedByPeriodTxId = [];
        $collectedByPeriodTxId = [];
        $depositUsedOnSales = 0.0;
        foreach ($transactions as $tx) {
            $txKey = (string) $tx->id;
            $txTotal = (float) $tx->total_amount;
            $txDepositUsed = min($txTotal, max(0.0, (float) ($tx->deposit_used ?? 0)));
            $periodCompletedTxIds[$txKey] = true;
            $expectedByPeriodTxId[$txKey] = max(0.0, round($txTotal - $txDepositUsed, 2));
            $collectedByPeriodTxId[$txKey] = 0.0;
            $depositUsedOnSales += $txDepositUsed;
        }

        // Cek status transaksi untuk referensi di luar transaksi completed periode ini (mis. voided atau bulan lalu)
        $externalRefIds = [];
        foreach ($periodCashFlows as $flow) {
            if ($flow->type !== 'income' || $flow->flow_type === 'customer_deposit') {
                continue;
            }
            $refId = trim((string) ($flow->reference_id ?? ''));
            if ($refId !== '' && ctype_digit($refId) && !isset($periodCompletedTxIds[$refId])) {
                $externalRefIds[(int) $refId] = (int) $refId;
            }
        }

        $externalTxStatuses = [];
        if (!empty($externalRefIds)) {
            $externalTxStatuses = Transaction::withoutGlobalScopes()
                ->where('business_id', $businessId)
                ->whereIn('id', array_values($externalRefIds))
                ->pluck('status', 'id')
                ->all();
        }

        // Inisialisasi akumulator per metode pembayaran
        $methodBuckets = [];
        foreach ($methods as $method) {
            $slug = strtolower(trim((string) $method->slug));
            $methodBuckets[$slug] = [
                'name'   => $method->name,
                'slug'   => $method->slug,
                'income' => 0.0,
                'expense'=> 0.0,
            ];
        }
        $otherBucket = [
            'name'    => 'Metode Lainnya',
            'slug'    => 'other',
            'income'  => 0.0,
            'expense' => 0.0,
        ];

        $resolveSlug = function (?string $rawMethod) use ($activeSlugs): string {
            $pm = strtolower(trim((string) ($rawMethod ?: 'cash')));
            if (in_array($pm, $activeSlugs, true)) {
                return $pm;
            }
            if (
                (str_contains($pm, 'transfer') || in_array($pm, ['bca', 'bri', 'mandiri', 'bni', 'bank'], true))
                && in_array('transfer-bank', $activeSlugs, true)
            ) {
                return 'transfer-bank';
            }
            if ($pm === 'tunai' && in_array('cash', $activeSlugs, true)) {
                return 'cash';
            }
            return '__other__';
        };

        $useCashflowIsCogs = (bool) config('accounting.use_cashflow_is_cogs', false);

        $totalCashIn = 0.0;
        $allRealCashOutTotal = 0.0;
        $cashHandoverTotal = 0.0;
        $cashDrawerIn = 0.0;
        $cashDrawerOutWithHandover = 0.0;

        $customerDepositIn = 0.0;
        $priorOrCrossBranchSettlement = 0.0;
        $voidedSalesIncome = 0.0;
        $otherNonPnlIncome = 0.0;

        $cashRefundOut = 0.0;
        $depositRefundOut = 0.0;
        $stockPurchaseOut = 0.0;
        $salaryExpenseTotal = 0.0;

        foreach ($periodCashFlows as $flow) {
            $amount = (float) ($flow->amount ?? 0.0);
            if ($amount <= 0) {
                continue;
            }

            $targetSlug = $resolveSlug($flow->payment_method);
            $affectsDrawer = (bool) ($flow->affects_drawer ?? false);

            if ($flow->type === 'income') {
                $totalCashIn += $amount;

                if ($targetSlug === '__other__') {
                    $otherBucket['income'] += $amount;
                } else {
                    $methodBuckets[$targetSlug]['income'] += $amount;
                }

                if ($targetSlug === 'cash' && $affectsDrawer) {
                    $cashDrawerIn += $amount;
                }

                if ($flow->flow_type === 'customer_deposit') {
                    $customerDepositIn += $amount;
                    continue;
                }

                $refId = trim((string) ($flow->reference_id ?? ''));
                $isTxRef = $refId !== '' && in_array($flow->reference_type, [null, '', 'transaction', Transaction::class], true);

                if ($isTxRef && isset($periodCompletedTxIds[$refId])) {
                    $collectedByPeriodTxId[$refId] += $amount;
                } elseif ($isTxRef && ctype_digit($refId) && (($externalTxStatuses[(int) $refId] ?? null) === 'cancelled')) {
                    $voidedSalesIncome += $amount;
                } elseif (
                    $flow->flow_type === 'debt_settlement'
                    || ($flow->flow_type === null && stripos((string) ($flow->description ?? ''), 'Pelunasan') !== false)
                ) {
                    $priorOrCrossBranchSettlement += $amount;
                } else {
                    $otherNonPnlIncome += $amount;
                }
            } elseif ($flow->type === 'expense') {
                if ($targetSlug === 'cash' && $affectsDrawer) {
                    $cashDrawerOutWithHandover += $amount;
                }

                // Setoran kasir akhir shift ke Owner TIDAK memotong total Cash Uang Es
                if ($flow->flow_type === 'cash_handover') {
                    $cashHandoverTotal += $amount;
                    continue;
                }

                $allRealCashOutTotal += $amount;

                if ($targetSlug === '__other__') {
                    $otherBucket['expense'] += $amount;
                } else {
                    $methodBuckets[$targetSlug]['expense'] += $amount;
                }

                if ($flow->flow_type === 'salary_external') {
                    $salaryExpenseTotal += $amount;
                }

                if ($flow->flow_type === 'cash_refund') {
                    $cashRefundOut += $amount;
                } elseif ($flow->flow_type === 'deposit_refund') {
                    $depositRefundOut += $amount;
                } elseif (
                    $flow->flow_type === 'stock_purchase'
                    || (int) (optional($flow->category)->is_cogs ?? 0) === 1
                    || ($useCashflowIsCogs && (int) ($flow->is_cogs ?? 0) === 1)
                ) {
                    $stockPurchaseOut += $amount;
                }
            }
        }

        $cashDrawerNet = round($cashDrawerIn - $cashDrawerOutWithHandover, 2);

        $balanceData = [];
        foreach ($methodBuckets as $slug => $bucket) {
            $netBal = round($bucket['income'] - $bucket['expense'], 2);
            $isCash = ($slug === 'cash');

            $balanceData[] = [
                'name'               => $bucket['name'],
                'slug'               => $bucket['slug'],
                'income'             => round($bucket['income'], 2),
                'expense'            => round($bucket['expense'], 2),
                'balance'            => $netBal,
                'handover_to_owner'  => $isCash ? round($cashHandoverTotal, 2) : 0.0,
                'drawer_balance'     => $isCash ? $cashDrawerNet : null,
                'owner_held_balance' => $isCash ? round($netBal - $cashDrawerNet, 2) : null,
            ];
        }

        if ($otherBucket['income'] > 0 || $otherBucket['expense'] > 0) {
            $balanceData[] = [
                'name'               => $otherBucket['name'],
                'slug'               => $otherBucket['slug'],
                'income'             => round($otherBucket['income'], 2),
                'expense'            => round($otherBucket['expense'], 2),
                'balance'            => round($otherBucket['income'] - $otherBucket['expense'], 2),
                'handover_to_owner'  => 0.0,
                'drawer_balance'     => null,
                'owner_held_balance' => null,
            ];
        }

        $totalNetCashFlow = round($totalCashIn - $allRealCashOutTotal, 2);
        $uncollectedPeriodSales = 0.0;
        $overcollectedPeriodSales = 0.0;
        foreach ($expectedByPeriodTxId as $txKey => $expected) {
            $collected = round($collectedByPeriodTxId[$txKey] ?? 0.0, 2);
            if ($expected > $collected + 0.001) {
                $uncollectedPeriodSales += ($expected - $collected);
            } elseif ($collected > $expected + 0.001) {
                $overcollectedPeriodSales += ($collected - $expected);
            }
        }
        $uncollectedPeriodSales = round($uncollectedPeriodSales, 2);
        $overcollectedPeriodSales = round($overcollectedPeriodSales, 2);
        $customerDepositNet = round($customerDepositIn - $depositRefundOut, 2);
        $nonOperatingExpenseOut = round(
            $allRealCashOutTotal - ($cashRefundOut + $depositRefundOut + $stockPurchaseOut + $totalExpense),
            2
        );
        $netVoidAndOtherCashAdjustment = round(($voidedSalesIncome + $otherNonPnlIncome) - $cashRefundOut, 2);

        $reconciledCashTotal = round(
            $netProfit
            - $uncollectedPeriodSales
            + $overcollectedPeriodSales
            - $depositUsedOnSales
            + $priorOrCrossBranchSettlement
            + $customerDepositNet
            + $totalCogs
            - $stockPurchaseOut
            - $nonOperatingExpenseOut
            + $netVoidAndOtherCashAdjustment,
            2
        );

        $reconciliation = [
            'net_profit'                       => round($netProfit, 2),
            'total_payment_balances'           => $totalNetCashFlow,
            'difference_profit_vs_cash'        => round($totalNetCashFlow - $netProfit, 2),
            'uncollected_period_sales'         => $uncollectedPeriodSales,
            'overcollected_period_sales'       => $overcollectedPeriodSales,
            'deposit_used_on_sales'            => round($depositUsedOnSales, 2),
            'prior_or_cross_branch_settlement' => round($priorOrCrossBranchSettlement, 2),
            'customer_deposit_in'              => round($customerDepositIn, 2),
            'deposit_refund_out'               => round($depositRefundOut, 2),
            'customer_deposit_net'             => $customerDepositNet,
            'accrual_cogs_added_back'          => round($totalCogs, 2),
            'stock_purchase_cash_out'          => round($stockPurchaseOut, 2),
            'net_inventory_cash_impact'        => round($totalCogs - $stockPurchaseOut, 2),
            'non_operating_expense_out'        => $nonOperatingExpenseOut,
            'net_void_and_other_adjustment'    => $netVoidAndOtherCashAdjustment,
            'cash_handover_to_owner'           => round($cashHandoverTotal, 2),
            'salary_expense_total'             => round($salaryExpenseTotal, 2),
            'reconciled_cash_total'            => $reconciledCashTotal,
            'is_balanced'                      => abs($reconciledCashTotal - $totalNetCashFlow) < 1.0,
        ];

        return [
            'balances'       => $balanceData,
            'reconciliation' => $reconciliation,
        ];
    }

    /**
     * Laporan keuangan — VERSI DENGAN PAGINATION.
     * [FIXED]: HPP dihitung dari transaksi, Laba Kotor = Revenue - COGS,
     * serta menyertakan rekonsiliasi transparan antara Laba Bersih vs Uang Es per metode pembayaran.
     */
    public function getFinancialReport(array $filters, int $perPage = 15): array
    {
        $businessId = Auth::user()->business_id;

        // Transaksi penjualan (dipakai untuk hitung income & gross profit)
        $transactionsQuery = Transaction::where('type', 'sale')
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->with(['details.product', 'customer', 'createdBy']);

        $this->applyDateFilters($transactionsQuery, $filters, 'transaction_date');
        $transactions = $transactionsQuery->get();

        $cogsResult = CogsCalculator::calculateForTransactions($transactions);
        $totalIncome = (float) $cogsResult['total_income'];
        $totalCogs = (float) $cogsResult['total_cogs'];
        $totalGrossProfit = (float) $cogsResult['total_gross_profit'];

        // Beban Operasional — SUM langsung di database (Murni Expense, is_cogs = 0)
        $expenseQuery = $this->basePureExpenseQuery($businessId);
        $this->applyDateFilters($expenseQuery, $filters, 'date');
        $totalExpense = (float) $expenseQuery->sum('amount');

        $netProfit = $totalGrossProfit - $totalExpense;

        // Beban Holding / Owner (OwnerExpense) pada periode yang sama
        $ownerExpenseQuery = OwnerExpense::where('business_id', $businessId);
        $this->applyDateFilters($ownerExpenseQuery, $filters, 'date');
        $ownerExpensesTotal = (float) $ownerExpenseQuery->sum('amount');
        $holdingNetProfit = $netProfit - $ownerExpensesTotal;

        $cashAnalysis = $this->buildCashBalanceAndReconciliation(
            $businessId,
            $filters,
            $transactions,
            $totalIncome,
            $totalCogs,
            $totalExpense,
            $netProfit
        );

        // Data untuk TABEL rincian arus kas — dipaginate dengan urutan deterministik
        $cashFlowListQuery = CashFlow::where('business_id', $businessId)->with('category');
        $this->applyDateFilters($cashFlowListQuery, $filters, 'date');
        $cashFlows = $cashFlowListQuery->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        return [
            'transactions'         => $transactions,
            'cash_flows'           => $cashFlows,
            'total_income'         => $totalIncome,
            'total_cogs'           => $totalCogs,
            'total_expense'        => $totalExpense,
            'total_gross_profit'   => $totalGrossProfit,
            'net_profit'           => $netProfit,
            'owner_expenses_total' => $ownerExpensesTotal,
            'holding_net_profit'   => $holdingNetProfit,
            'balances'             => $cashAnalysis['balances'],
            'reconciliation'       => $cashAnalysis['reconciliation'],
            'filters'              => $filters,
            'missing_cogs_count'   => $cogsResult['missing_cogs_count'],
            'missing_cogs_revenue' => $cogsResult['missing_cogs_revenue'],
        ];
    }

    /**
     * Versi khusus untuk export PDF & Excel — ringkasan agregasi SQL cepat (aman ribuan baris di DomPDF)
     * plus opsi `$includeAllCashFlows = true` untuk sheet lengkap Excel.
     */
    public function getFinancialReportForExport(array $filters, bool $includeAllCashFlows = false): array
    {
        $user = Auth::user();
        $businessId = $user->business_id;

        $transactionsQuery = Transaction::where('type', 'sale')
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->with(['details.product']);

        $this->applyDateFilters($transactionsQuery, $filters, 'transaction_date');
        $transactions = $transactionsQuery->get();

        $cogsResult = CogsCalculator::calculateForTransactions($transactions);
        $totalIncome = (float) $cogsResult['total_income'];
        $totalCogs = (float) $cogsResult['total_cogs'];
        $totalGrossProfit = (float) $cogsResult['total_gross_profit'];

        $expenseQuery = $this->basePureExpenseQuery($businessId);
        $this->applyDateFilters($expenseQuery, $filters, 'date');
        $totalExpense = (float) $expenseQuery->sum('amount');

        $netProfit = $totalGrossProfit - $totalExpense;

        // Beban Holding / Owner (OwnerExpense) pada periode yang sama
        $ownerExpenseQuery = OwnerExpense::where('business_id', $businessId);
        $this->applyDateFilters($ownerExpenseQuery, $filters, 'date');
        $ownerExpensesTotal = (float) $ownerExpenseQuery->sum('amount');
        $holdingNetProfit = $netProfit - $ownerExpensesTotal;

        $cashAnalysis = $this->buildCashBalanceAndReconciliation(
            $businessId,
            $filters,
            $transactions,
            $totalIncome,
            $totalCogs,
            $totalExpense,
            $netProfit
        );

        // Metadata laporan
        $businessName = $user?->business?->name ?? 'Buku Digital';
        $branchContext = app(BranchContext::class);
        if ($branchContext->isBranch() && $branchContext->getBranchId()) {
            $branchId = (int) $branchContext->getBranchId();
            $branchLabel = Branch::withoutGlobalScopes()->find($branchId)?->name ?? ('Cabang #' . $branchId);
        } else {
            $branchLabel = 'Semua Cabang (Konsolidasi)';
        }

        // Hitung total baris arus kas periode ini
        $countQuery = CashFlow::where('business_id', $businessId);
        $this->applyDateFilters($countQuery, $filters, 'date');
        $cashFlowsCount = (int) $countQuery->count();

        // 1. Rekapitulasi per Kategori & Jenis Arus (agregasi SQL — ringan & cepat)
        $categoriesMap = ExpenseCategory::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->get(['id', 'name', 'category_type', 'is_cogs'])
            ->keyBy('id');

        $catAggQuery = CashFlow::where('business_id', $businessId)
            ->whereIn('type', ['income', 'expense'])
            ->selectRaw('type, flow_type, category_id, COUNT(*) as tx_count, SUM(amount) as total_amount')
            ->groupBy('type', 'flow_type', 'category_id');
        $this->applyDateFilters($catAggQuery, $filters, 'date');

        $categorySummary = $catAggQuery->get()
            ->map(function ($row) use ($categoriesMap) {
                $cat = $row->category_id ? $categoriesMap->get((int) $row->category_id) : null;
                $flowType = $row->flow_type ?: ($row->type === 'income' ? 'sale_direct' : 'expense');

                return [
                    'type'          => $row->type,
                    'flow_type'     => $flowType,
                    'flow_label'    => CashFlowPresentation::flowTypeLabel([
                        'flow_type'     => $row->flow_type,
                        'category_type' => $cat?->category_type,
                    ]),
                    'category_id'   => $row->category_id ? (int) $row->category_id : null,
                    'category_name' => $cat?->name ?? 'Tanpa Kategori',
                    'category_type' => $cat?->category_type ?? '-',
                    'is_cogs'       => (bool) ($cat?->is_cogs ?? false),
                    'count'         => (int) $row->tx_count,
                    'total'         => round((float) $row->total_amount, 2),
                ];
            })
            ->sort(function (array $a, array $b) {
                if ($a['type'] !== $b['type']) {
                    return $a['type'] === 'income' ? -1 : 1;
                }
                return $b['total'] <=> $a['total'];
            })
            ->values()
            ->all();

        // 2. Rekapitulasi Arus Kas Harian (otomatis dipadatkan ke Bulanan jika > 62 hari)
        $dailyAggQuery = CashFlow::where('business_id', $businessId)
            ->whereIn('type', ['income', 'expense'])
            ->selectRaw("
                DATE(date) as flow_date,
                COUNT(*) as tx_count,
                SUM(CASE WHEN type = 'income' THEN amount ELSE 0 END) as total_income,
                SUM(CASE WHEN type = 'expense' AND (flow_type IS NULL OR flow_type != 'cash_handover') THEN amount ELSE 0 END) as total_real_expense,
                SUM(CASE WHEN type = 'expense' AND flow_type = 'cash_handover' THEN amount ELSE 0 END) as total_handover
            ")
            ->groupBy(DB::raw('DATE(date)'))
            ->orderBy('flow_date');
        $this->applyDateFilters($dailyAggQuery, $filters, 'date');
        $dailyRows = $dailyAggQuery->get();

        $dailyGroupedBy = 'day';
        if ($dailyRows->count() > 62) {
            $dailyGroupedBy = 'month';
            $monthlyBuckets = [];
            foreach ($dailyRows as $row) {
                $monthKey = substr((string) $row->flow_date, 0, 7);
                if (!isset($monthlyBuckets[$monthKey])) {
                    $monthlyBuckets[$monthKey] = [
                        'period_key'   => $monthKey,
                        'label'        => Carbon::createFromFormat('Y-m', $monthKey)->isoFormat('MMMM YYYY'),
                        'count'        => 0,
                        'income'       => 0.0,
                        'real_expense' => 0.0,
                        'handover'     => 0.0,
                        'net'          => 0.0,
                    ];
                }
                $monthlyBuckets[$monthKey]['count'] += (int) $row->tx_count;
                $monthlyBuckets[$monthKey]['income'] += (float) $row->total_income;
                $monthlyBuckets[$monthKey]['real_expense'] += (float) $row->total_real_expense;
                $monthlyBuckets[$monthKey]['handover'] += (float) $row->total_handover;
            }
            foreach ($monthlyBuckets as &$bucket) {
                $bucket['income'] = round($bucket['income'], 2);
                $bucket['real_expense'] = round($bucket['real_expense'], 2);
                $bucket['handover'] = round($bucket['handover'], 2);
                $bucket['net'] = round($bucket['income'] - $bucket['real_expense'], 2);
            }
            unset($bucket);
            $dailySummary = array_values($monthlyBuckets);
        } else {
            $dailySummary = $dailyRows->map(function ($row) {
                $inc = round((float) $row->total_income, 2);
                $exp = round((float) $row->total_real_expense, 2);
                return [
                    'period_key'   => (string) $row->flow_date,
                    'label'        => Carbon::parse($row->flow_date)->isoFormat('D MMM YYYY'),
                    'count'        => (int) $row->tx_count,
                    'income'       => $inc,
                    'real_expense' => $exp,
                    'handover'     => round((float) $row->total_handover, 2),
                    'net'          => round($inc - $exp, 2),
                ];
            })->values()->all();
        }

        // 3. Rincian Mutasi Non-Penjualan (maks 200 baris di PDF agar render DomPDF tetap instan)
        $nonSaleFlowsLimit = 200;
        $nonSaleBaseQuery = CashFlow::where('business_id', $businessId)
            ->whereIn('type', ['income', 'expense'])
            ->where(function ($q) {
                $q->whereNull('flow_type')
                  ->orWhereNotIn('flow_type', ['sale_direct', 'debt_settlement']);
            });
        $this->applyDateFilters($nonSaleBaseQuery, $filters, 'date');

        $nonSaleFlowsTotalCount = (int) (clone $nonSaleBaseQuery)->count();
        $nonSaleFlows = $nonSaleBaseQuery
            ->with(['category:id,name,category_type,is_cogs'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit($nonSaleFlowsLimit)
            ->get();

        // 4. Data lengkap seluruh mutasi hanya dimuat jika dibutuhkan (Ekspor Excel)
        $cashFlows = collect();
        if ($includeAllCashFlows) {
            $cashFlowQuery = CashFlow::where('business_id', $businessId)
                ->with([
                    'category:id,name,category_type,is_cogs',
                    'createdBy:id,name',
                ]);
            $this->applyDateFilters($cashFlowQuery, $filters, 'date');
            $cashFlows = $cashFlowQuery->orderByDesc('date')->orderByDesc('id')->get();
        }

        return [
            'business_name'               => $businessName,
            'branch_label'                => $branchLabel,
            'generated_at'                => now(),
            'generated_by'                => $user?->name ?? 'Admin',
            'transactions'                => $transactions,
            'cash_flows'                  => $cashFlows,
            'cash_flows_count'            => $cashFlowsCount,
            'category_summary'            => $categorySummary,
            'daily_summary'               => $dailySummary,
            'daily_summary_grouped_by'    => $dailyGroupedBy,
            'non_sale_flows'              => $nonSaleFlows,
            'non_sale_flows_total_count'  => $nonSaleFlowsTotalCount,
            'non_sale_flows_limit'        => $nonSaleFlowsLimit,
            'total_income'                => $totalIncome,
            'total_cogs'                  => $totalCogs,
            'total_expense'               => $totalExpense,
            'total_gross_profit'          => $totalGrossProfit,
            'net_profit'                  => $netProfit,
            'owner_expenses_total'        => $ownerExpensesTotal,
            'holding_net_profit'          => $holdingNetProfit,
            'balances'                    => $cashAnalysis['balances'],
            'reconciliation'              => $cashAnalysis['reconciliation'],
            'filters'                     => $filters,
            'missing_cogs_count'          => $cogsResult['missing_cogs_count'],
            'missing_cogs_revenue'        => $cogsResult['missing_cogs_revenue'],
        ];
    }

    /**
     * Ringkasan finansial dashboard
     */
    public function getFinancialSummary(): array
    {
        $businessId = Auth::user()->business_id;

        $totalExpense = (float) $this->basePureExpenseQuery($businessId)->sum('amount');

        // Ambil transaksi penjualan untuk kalkulasi terstandarisasi CogsCalculator
        $transactions = Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', 'completed')
            ->with('details.product')
            ->get();

        $cogsResult = CogsCalculator::calculateForTransactions($transactions);
        $grossProfit = (float) $cogsResult['total_gross_profit'];
        $totalIncome = (float) $cogsResult['total_income'];

        $netProfit = $grossProfit - $totalExpense;

        // Hitung Saldo Arus Kas Bersih (mengecualikan setoran internal cash_handover agar tidak terpotong ganda)
        $totalCashIn = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'income')
            ->sum('amount');
        $totalCashOut = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->where(function ($q) {
                $q->whereNull('flow_type')->orWhere('flow_type', '!=', 'cash_handover');
            })
            ->sum('amount');
        $netCashFlow = $totalCashIn - $totalCashOut;

        return [
            'total_income'         => $totalIncome,
            'total_expense'        => $totalExpense,
            'gross_profit'         => $grossProfit,
            'net_profit'           => $netProfit,
            'net_cash_flow'        => $netCashFlow,
            'missing_cogs_count'   => $cogsResult['missing_cogs_count'],
            'missing_cogs_revenue' => $cogsResult['missing_cogs_revenue'],
        ];
    }

    /**
     * Analisis ROI
     */
    public function getRoiAnalysis(): array
    {
        $businessId = Auth::user()->business_id;
        $capital = CapitalTracking::where('business_id', $businessId)->first();

        if (!$capital) {
            return $this->getAlternativeRoiAnalysis();
        }

        $totalProfit = OwnerProfit::where('business_id', $businessId)->sum('net_profit');

        $initialCapital = $capital->initial_capital + ($capital->additional_capital ?? 0);
        $roi = ($initialCapital > 0) ? ($totalProfit / $initialCapital) * 100 : 0;

        return [
            'roi'              => round($roi, 2),
            'initial_capital'  => $initialCapital,
            'total_profit'     => $totalProfit,
            'has_capital_data' => true,
            'data_source'      => 'capital_tracking',
        ];
    }

    private function getAlternativeRoiAnalysis(): array
    {
        $summary = $this->getFinancialSummary();
        $estimatedCapital = 10000000;

        return [
            'roi'              => ($estimatedCapital > 0) ? round(($summary['net_profit'] / $estimatedCapital) * 100, 2) : 0,
            'initial_capital'  => $estimatedCapital,
            'total_profit'     => $summary['net_profit'],
            'has_capital_data' => false,
            'data_source'      => 'cash_flow_estimate',
            'warning_message'  => 'Data modal awal belum diinput. Perhitungan ROI menggunakan estimasi.',
        ];
    }

    public function storeOrUpdateCapital(array $data): void
    {
        CapitalTracking::updateOrCreate(
            ['business_id' => Auth::user()->business_id],
            [
                'initial_capital'    => $data['initial_capital'],
                'additional_capital' => $data['additional_capital'] ?? 0,
                'recorded_at'        => now(),
                'updated_by'         => Auth::id(),
            ]
        );
    }

    /**
     * Hitung dan simpan rekonsiliasi tutup buku bulanan untuk satu cabang spesifik.
     */
    public function computeBranchClosing(
        int $businessId,
        int $branchId,
        int $month,
        int $year,
        ?int $closedBy = null,
        ?string $notes = null,
        bool $dryRun = false
    ): BranchMonthlyClosing|array {
        $context = app(BranchContext::class);

        return $context->runAs($branchId, function () use ($businessId, $branchId, $month, $year, $closedBy, $notes, $dryRun) {
            $date = Carbon::create($year, $month, 1);
            $startOfMonth = $date->copy()->startOfMonth();
            $endOfMonth = $date->copy()->endOfMonth();

            // Transaksi penjualan cabang ini
            $transactions = Transaction::withoutGlobalScope('branch')
                ->where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('type', 'sale')
                ->where('status', 'completed')
                ->whereBetween('transaction_date', [$startOfMonth, $endOfMonth])
                ->with(['details.product'])
                ->get();

            $cogsResult = CogsCalculator::calculateForTransactions($transactions);
            $monthlyIncome = (float) $cogsResult['total_income'];
            $monthlyCogs = (float) $cogsResult['total_cogs'];
            $grossProfit = (float) $cogsResult['total_gross_profit'];

            // Beban operasional murni (is_cogs = 0 & category_type = Operasional) cabang ini
            $monthlyOpexQuery = CashFlow::withoutGlobalScope('branch')
                ->where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('type', 'expense')
                ->whereNotIn('flow_type', ['cash_handover', 'cash_refund', 'stock_purchase', 'deposit_refund'])
                ->whereBetween('date', [$startOfMonth, $endOfMonth]);

            if (config('accounting.use_cashflow_is_cogs', false)) {
                $monthlyOpexQuery->where('is_cogs', 0);
            }

            $monthlyOpexQuery->whereHas('category', function ($q) {
                $q->where('is_cogs', 0)
                  ->where('category_type', 'Operasional');
            });

            $monthlyExpense = (float) $monthlyOpexQuery->sum('amount');
            $netProfit = $grossProfit - $monthlyExpense;

            $closingData = [
                'business_id'     => $businessId,
                'branch_id'       => $branchId,
                'period_month'    => $month,
                'period_year'     => $year,
                'monthly_income'  => $monthlyIncome,
                'monthly_cogs'    => $monthlyCogs,
                'gross_profit'    => $grossProfit,
                'monthly_expense' => $monthlyExpense,
                'net_profit'      => $netProfit,
                'status'          => 'completed',
                'closed_at'       => now(),
                'closed_by'       => $closedBy,
                'notes'           => $notes,
            ];

            if ($dryRun) {
                return $closingData;
            }

            return BranchMonthlyClosing::updateOrCreate(
                [
                    'business_id'  => $businessId,
                    'branch_id'    => $branchId,
                    'period_month' => $month,
                    'period_year'  => $year,
                ],
                $closingData
            );
        }, $businessId);
    }

    /**
     * Memproses tutup buku bulanan:
     * 1. Menghitung & menyimpan closing masing-masing cabang ke branch_monthly_closings
     * 2. Menghitung beban holding korporat (owner_expenses & unbranched cash_flow)
     * 3. Mengagregasi laba bersih konsolidasi ke tabel owner_profits
     */
    public function processMonthlyClosing(
        string $period,
        ?int $businessId = null,
        ?int $closedBy = null,
        bool $dryRun = false
    ): OwnerProfit|array {
        $businessId = $businessId ?? (Auth::check() ? Auth::user()->business_id : null);
        if (!$businessId) {
            throw new \InvalidArgumentException('Business ID wajib ditentukan untuk proses tutup buku.');
        }

        $date = Carbon::createFromFormat('Y-m', $period);
        $month = $date->month;
        $year = $date->year;
        $startOfMonth = $date->copy()->startOfMonth();
        $endOfMonth = $date->copy()->endOfMonth();

        $existingProfit = OwnerProfit::where('business_id', $businessId)
            ->where('period_month', $month)
            ->where('period_year', $year)
            ->first();

        if ($existingProfit && $existingProfit->status === 'completed' && !$dryRun) {
            return $existingProfit;
        }

        // Kumpulkan semua cabang: yang aktif saat ini maupun yang memiliki riwayat di periode terkait
        $activeBranches = Branch::where('business_id', $businessId)
            ->where('is_active', true)
            ->get();

        $historicalBranchIds = DB::table('transactions')
            ->where('business_id', $businessId)
            ->whereBetween('transaction_date', [$startOfMonth, $endOfMonth])
            ->whereNotNull('branch_id')
            ->distinct()
            ->pluck('branch_id')
            ->merge(
                DB::table('cash_flow')
                    ->where('business_id', $businessId)
                    ->whereBetween('date', [$startOfMonth, $endOfMonth])
                    ->whereNotNull('branch_id')
                    ->distinct()
                    ->pluck('branch_id')
            )
            ->unique()
            ->all();

        $allBranchIds = $activeBranches->pluck('id')->merge($historicalBranchIds)->unique()->values();

        $branches = Branch::where('business_id', $businessId)
            ->whereIn('id', $allBranchIds)
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get();

        $execute = function () use (
            $businessId, $branches, $month, $year, $closedBy, $dryRun, 
            $startOfMonth, $endOfMonth
        ) {
            $branchResults = [];
            $totalBranchIncome = 0.0;
            $totalBranchCogs = 0.0;
            $totalBranchGross = 0.0;
            $totalBranchExpense = 0.0;
            $totalBranchNet = 0.0;

            foreach ($branches as $branch) {
                $bRes = $this->computeBranchClosing(
                    $businessId,
                    $branch->id,
                    $month,
                    $year,
                    $closedBy,
                    null,
                    $dryRun
                );

                $bArray = is_array($bRes) ? $bRes : $bRes->toArray();
                $bArray['branch_name'] = $branch->name;
                $bArray['branch_code'] = $branch->code;
                $bArray['is_main'] = $branch->is_main;

                $branchResults[] = $bArray;

                $totalBranchIncome += (float) $bArray['monthly_income'];
                $totalBranchCogs += (float) $bArray['monthly_cogs'];
                $totalBranchGross += (float) $bArray['gross_profit'];
                $totalBranchExpense += (float) $bArray['monthly_expense'];
                $totalBranchNet += (float) $bArray['net_profit'];
            }

            // Beban Korporat / Holding (owner_expenses + cash_flow tanpa cabang)
            $holdingOwnerExpenses = (float) OwnerExpense::where('business_id', $businessId)
                ->whereBetween('date', [$startOfMonth, $endOfMonth])
                ->sum('amount');

            $holdingCashFlowExpenses = (float) CashFlow::where('business_id', $businessId)
                ->whereNull('branch_id')
                ->where('type', 'expense')
                ->whereBetween('date', [$startOfMonth, $endOfMonth])
                ->sum('amount');

            $totalHoldingExpense = $holdingOwnerExpenses + $holdingCashFlowExpenses;

            // Total Konsolidasi Holding
            $consolidatedIncome = $totalBranchIncome;
            $consolidatedGross = $totalBranchGross;
            $consolidatedExpense = $totalBranchExpense + $totalHoldingExpense;
            $consolidatedNetProfit = $consolidatedGross - $consolidatedExpense;

            if ($dryRun) {
                return [
                    'business_id'             => $businessId,
                    'period'                  => $startOfMonth->format('Y-m'),
                    'branches'                => $branchResults,
                    'total_branch_income'     => $totalBranchIncome,
                    'total_branch_cogs'       => $totalBranchCogs,
                    'total_branch_gross'      => $totalBranchGross,
                    'total_branch_expense'    => $totalBranchExpense,
                    'total_branch_net'        => $totalBranchNet,
                    'holding_owner_expenses'  => $holdingOwnerExpenses,
                    'holding_cf_expenses'     => $holdingCashFlowExpenses,
                    'total_holding_expense'   => $totalHoldingExpense,
                    'consolidated_income'     => $consolidatedIncome,
                    'consolidated_gross'      => $consolidatedGross,
                    'consolidated_expense'    => $consolidatedExpense,
                    'consolidated_net_profit' => $consolidatedNetProfit,
                ];
            }

            $ownerProfit = OwnerProfit::updateOrCreate(
                [
                    'business_id'  => $businessId,
                    'period_month' => $month,
                    'period_year'  => $year,
                ],
                [
                    'monthly_income'  => $consolidatedIncome,
                    'monthly_expense' => $consolidatedExpense,
                    'gross_profit'    => $consolidatedGross,
                    'net_profit'      => $consolidatedNetProfit,
                    'status'          => 'pending',
                    'allocated_at'    => null,
                    'allocated_funds' => 0,
                    'recorded_at'     => now(),
                    'updated_at'      => now(),
                ]
            );

            BranchCache::flush($businessId);

            return $ownerProfit;
        };

        if ($dryRun) {
            return $execute();
        }

        return DB::transaction($execute);
    }

    public function getAvailablePeriodsForClosing(): array
    {
        $businessId = Auth::user()->business_id;

        $context = app(\App\Support\BranchContext::class);

        $txQuery = DB::table('transactions')
            ->select(DB::raw('YEAR(transaction_date) as year, MONTH(transaction_date) as month'))
            ->where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', 'completed');
        $context->applyTo($txQuery);
        $transactionPeriods = $txQuery->distinct()->get();

        $expQuery = DB::table('cash_flow')
            ->select(DB::raw('YEAR(date) as year, MONTH(date) as month'))
            ->where('business_id', $businessId)
            ->where('type', 'expense');
        $context->applyTo($expQuery);
        $expensePeriods = $expQuery->distinct()->get();

        $periods = collect($transactionPeriods)->merge($expensePeriods)
            ->unique(function ($item) {
                return $item->year . '-' . str_pad($item->month, 2, '0', STR_PAD_LEFT);
            })
            ->sortByDesc(function ($item) {
                return $item->year . '-' . str_pad($item->month, 2, '0', STR_PAD_LEFT);
            });

        $result = [];
        foreach ($periods as $period) {
            $yearMonth = $period->year . '-' . str_pad($period->month, 2, '0', STR_PAD_LEFT);
            $monthName = Carbon::create($period->year, $period->month, 1)->format('F Y');

            $isClosed = OwnerProfit::where('business_id', $businessId)
                ->where('period_year', $period->year)
                ->where('period_month', $period->month)
                ->exists();

            $result[] = [
                'period'    => $yearMonth,
                'label'     => $monthName,
                'is_closed' => $isClosed,
                'year'      => $period->year,
                'month'     => $period->month,
            ];
        }

        return $result;
    }

    /**
     * [FIXED]: lazy() and Revenue - COGS calculation.
     */
    public function getClosingSummaryForPeriod(string $period): array
    {
        $businessId = Auth::user()->business_id;
        $date = Carbon::createFromFormat('Y-m', $period);
        $month = $date->month;
        $year = $date->year;

        $startOfMonth = $date->copy()->startOfMonth();
        $endOfMonth = $date->copy()->endOfMonth();
        $monthName = $date->format('F Y');

        $monthlyIncome = Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', 'completed')
            ->whereBetween('transaction_date', [$startOfMonth, $endOfMonth])
            ->sum('total_amount');

        $transactions = Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', 'completed')
            ->whereBetween('transaction_date', [$startOfMonth, $endOfMonth])
            ->with(['details.product'])
            ->get();

        $cogsResult = CogsCalculator::calculateForTransactions($transactions);
        $monthlyIncome = $cogsResult['total_income'];
        $monthlyGrossProfit = $cogsResult['total_gross_profit'];

        $monthlyOpexQuery = $this->basePureExpenseQuery($businessId)
            ->whereBetween('date', [$startOfMonth, $endOfMonth]);
        $monthlyOpex = $monthlyOpexQuery->sum('amount');

        $netProfit = $monthlyGrossProfit - $monthlyOpex;

        $existingClosing = OwnerProfit::where('business_id', $businessId)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->first();

        // Karena query di atas sekarang lazy, count() akan menghabiskan query lagi. Kita pakai direct DB count.
        $transactionsCount = Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', 'completed')
            ->whereBetween('transaction_date', [$startOfMonth, $endOfMonth])
            ->count();

        return [
            'period'             => $period,
            'month_name'         => $monthName,
            'monthly_income'     => (float) $monthlyIncome,
            'monthly_expense'    => (float) $monthlyOpex,
            'gross_profit'       => (float) $monthlyGrossProfit,
            'net_profit'         => (float) $netProfit,
            'is_already_closed'  => $existingClosing ? true : false,
            'closing_data'       => $existingClosing,
            'transactions_count'   => $transactionsCount,
            'expenses_count'       => CashFlow::where('business_id', $businessId)
                ->where('type', 'expense')
                ->whereBetween('date', [$startOfMonth, $endOfMonth])
                ->count(),
            'missing_cogs_count'   => $cogsResult['missing_cogs_count'],
            'missing_cogs_revenue' => $cogsResult['missing_cogs_revenue'],
        ];
    }

    public function getUnallocatedProfits(): array
    {
        $businessId = Auth::user()->business_id;

        $unallocatedProfits = OwnerProfit::where('business_id', $businessId)
            ->where('status', 'pending')
            ->where('net_profit', '>', 0)
            ->orderBy('period_year', 'desc')
            ->orderBy('period_month', 'desc')
            ->get();

        $totalUnallocated = $unallocatedProfits->sum('net_profit');

        return [
            'profits'            => $unallocatedProfits,
            'total_unallocated'  => $totalUnallocated,
        ];
    }

    public function allocateProfits(array $allocations): void
    {
        $businessId = Auth::user()->business_id;

        $unallocatedProfits = OwnerProfit::where('business_id', $businessId)
            ->where('status', 'pending')
            ->where('net_profit', '>', 0)
            ->get();

        $totalAllocated = 0;

        foreach ($unallocatedProfits as $profit) {
            $profit->update([
                'status'          => 'allocated',
                'allocated_at'    => now(),
                'allocated_funds' => $profit->net_profit,
            ]);

            $totalAllocated += $profit->net_profit;
        }

        if ($totalAllocated > 0) {
            foreach ($allocations as $allocation) {
                if ($allocation['amount'] > 0) {
                    CashFlow::create([
                        'business_id' => $businessId,
                        'type'        => 'allocation',
                        'category_id' => null,
                        'amount'      => $allocation['amount'],
                        'description' => 'Alokasi Dana: ' . $allocation['description'],
                        'date'        => now(),
                        'created_by'  => Auth::id(),
                    ]);
                }
            }
        }
    }

    public function initializeBusinessFinancialData(float $initialCapital): array
    {
        $this->storeOrUpdateCapital(['initial_capital' => $initialCapital]);
        $this->processMonthlyClosing(now()->format('Y-m'));

        return [
            'message'         => 'Data finansial awal berhasil diinisialisasi.',
            'initial_capital' => $initialCapital,
        ];
    }

    public function getCashFlowWithPagination(int $perPage = 20): LengthAwarePaginator
    {
        return CashFlow::where('business_id', Auth::user()->business_id)
            ->with('category', 'createdBy')
            ->latest('date')
            ->paginate($perPage);
    }

    public function getExpensesWithPagination(int $perPage = 20): LengthAwarePaginator
    {
        return CashFlow::where('type', 'expense')
            ->where('business_id', Auth::user()->business_id)
            ->with('category', 'createdBy')
            ->latest('date')
            ->paginate($perPage);
    }

    public function getExpenseCategories()
    {
        return ExpenseCategory::where('business_id', Auth::user()->business_id)->get();
    }

    public function createExpense(array $data): void
    {
        $rawCategoryName = trim($data['category_name']);
        $businessId = Auth::user()->business_id;
        $branchId = app(\App\Support\BranchContext::class)->requireBranchId();

        // Cek Period Lock: pastikan pembukuan bulan tersebut masih terbuka
        AccountingPeriodGuard::ensurePeriodOpen($businessId, $branchId, $data['date']);

        // Cek case-insensitive agar tidak terjadi duplikasi seperti 'Bensin' vs 'bensin'
        $category = ExpenseCategory::where('business_id', $businessId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($rawCategoryName)])
            ->first();

        if (!$category) {
            $category = ExpenseCategory::create([
                'business_id' => $businessId,
                'name'        => $rawCategoryName,
                'type'        => $data['type'] ?? 'Operasional',
                'is_active'   => true,
                'created_by'  => Auth::id(),
                'is_cogs'     => $data['is_cogs'] ?? false,
            ]);
        }

        $isSalary = (bool) preg_match('/gaji|salary|payroll/i', $rawCategoryName . ' ' . ($data['description'] ?? ''));

        // SOP Operasional: Pengeluaran gaji karyawan dikeluarkan menggunakan dana bos/eksternal setiap tgl 15 dan 30,
        // sehingga tetap tercatat sebagai beban operasional tetapi TIDAK MEMOTONG uang fisik kas di laci kasir secara real-time.
        if ($isSalary && empty($data['funding_source'])) {
            $fundingSource = 'external';
        } else {
            $fundingSource = $data['funding_source'] ?? 'owner';
        }
        $affectsDrawer = ($fundingSource === 'drawer');
        $flowType = ($isSalary && $fundingSource === 'external')
            ? 'salary_external'
            : ((bool) $category->is_cogs ? 'stock_purchase' : 'expense');

        $expensePayload = [
            'business_id'    => $businessId,
            'type'           => 'expense',
            'flow_type'      => $flowType,
            'category_id'    => $category->id,
            'is_cogs'        => (bool) $category->is_cogs,
            'amount'         => $data['amount'],
            'payment_method' => $data['payment_method'],
            'funding_source' => $fundingSource,
            'affects_drawer' => $affectsDrawer,
            'description'    => $data['description'],
            'date'           => $data['date'],
            'created_by'     => Auth::id(),
        ];

        if (!empty($data['receipt_image'])) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('cash_flow', 'receipt_image')) {
                $expensePayload['receipt_image'] = $data['receipt_image'];
            }
        }

        $expensePayload['branch_id'] = $branchId;

        CashFlow::create($expensePayload);
        \App\Support\BranchCache::flush($businessId);
    }

    public function updateExpense(CashFlow $expense, array $data): void
    {
        $rawCategoryName = trim($data['category_name']);
        $businessId = Auth::user()->business_id;
        $branchId = $expense->branch_id ?? app(\App\Support\BranchContext::class)->requireBranchId();

        // Cek Period Lock: pastikan pembukuan bulan tanggal LAMA dan tanggal BARU masih terbuka
        AccountingPeriodGuard::ensurePeriodOpen($businessId, $branchId, $expense->date);
        AccountingPeriodGuard::ensurePeriodOpen($businessId, $branchId, $data['date']);

        // Cek case-insensitive agar tidak terjadi duplikasi
        $category = ExpenseCategory::where('business_id', $businessId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($rawCategoryName)])
            ->first();

        if (!$category) {
            $category = ExpenseCategory::create([
                'business_id' => $businessId,
                'name'        => $rawCategoryName,
                'type'        => 'Operasional',
                'is_active'   => true,
                'created_by'  => Auth::id(),
                'is_cogs'     => false,
            ]);
        }

        $updateData = [
            'category_id'    => $category->id,
            'is_cogs'        => (bool) $category->is_cogs,
            'amount'         => $data['amount'],
            'payment_method' => $data['payment_method'],
            'description'    => $data['description'],
            'date'           => $data['date'],
        ];

        $isSalary = (bool) preg_match('/gaji|salary|payroll/i', $rawCategoryName . ' ' . ($data['description'] ?? ''));

        if (isset($data['funding_source'])) {
            $updateData['funding_source'] = $data['funding_source'];
            $updateData['affects_drawer'] = ($data['funding_source'] === 'drawer');
        } elseif ($isSalary) {
            $updateData['funding_source'] = 'external';
            $updateData['affects_drawer'] = false;
        }

        $effectiveFundingSource = $updateData['funding_source'] ?? $expense->funding_source;
        if (in_array($expense->flow_type, ['expense', 'stock_purchase', 'salary_external', null], true)) {
            $updateData['flow_type'] = ($isSalary && $effectiveFundingSource === 'external')
                ? 'salary_external'
                : ((bool) $category->is_cogs ? 'stock_purchase' : 'expense');
        }

        if (!empty($data['receipt_image'])) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('cash_flow', 'receipt_image')) {
                if ($expense->receipt_image && $expense->receipt_image !== $data['receipt_image']) {
                    \App\Services\ProofUploadService::deleteProof($expense->receipt_image);
                }
                $updateData['receipt_image'] = $data['receipt_image'];
            }
        }

        $expense->update($updateData);
        \App\Support\BranchCache::flush($businessId);
    }

    public function deleteExpense(CashFlow $expense): void
    {
        $bizId = $expense->business_id;
        $branchId = $expense->branch_id;

        // Cek Period Lock sebelum menghapus pengeluaran
        AccountingPeriodGuard::ensurePeriodOpen($bizId, $branchId, $expense->date);

        if ($expense->receipt_image) {
            \App\Services\ProofUploadService::deleteProof($expense->receipt_image);
        }
        $expense->delete();
        \App\Support\BranchCache::flush($bizId);
    }

    public function createExpenseCategory(array $data): void
    {
        $rawName = trim($data['name']);
        $businessId = Auth::user()->business_id;
        $categoryType = $data['category_type'] ?? 'Operasional';
        $isCogs = $data['is_cogs'] ?? ($categoryType === 'HPP');

        $existing = ExpenseCategory::where('business_id', $businessId)
            ->whereRaw('LOWER(TRIM(name)) = ?', [strtolower($rawName)])
            ->first();

        if (!$existing) {
            ExpenseCategory::create([
                'business_id'   => $businessId,
                'name'          => $rawName,
                'type'          => $data['type'] ?? $categoryType,
                'category_type' => $categoryType,
                'is_active'     => true,
                'created_by'    => Auth::id(),
                'is_cogs'       => $isCogs,
            ]);
        } else {
            $existing->update([
                'category_type' => $categoryType,
                'is_cogs'       => $isCogs,
            ]);

            CashFlow::withoutGlobalScope('branch')
                ->where('business_id', $businessId)
                ->where('category_id', $existing->id)
                ->where('type', 'expense')
                ->whereIn('flow_type', ['expense', 'stock_purchase'])
                ->update([
                    'is_cogs'   => (bool) $isCogs,
                    'flow_type' => $isCogs ? 'stock_purchase' : 'expense',
                ]);

            BranchCache::flush($businessId);
        }
    }

    public function getAllocationHistory(): array
    {
        $businessId = Auth::user()->business_id;

        $allocatedProfits = OwnerProfit::where('business_id', $businessId)
            ->where('status', 'allocated')
            ->orderBy('allocated_at', 'desc')
            ->get();

        $totalAllocated = $allocatedProfits->sum('allocated_funds');

        return [
            'allocations'      => $allocatedProfits,
            'total_allocated'  => $totalAllocated,
        ];
    }

    public function getMonthlyFinancialStats(?int $year = null): array
    {
        $businessId = Auth::user()->business_id;
        $year = $year ?? now()->year;

        $monthlyStats = OwnerProfit::where('business_id', $businessId)
            ->where('period_year', $year)
            ->orderBy('period_month')
            ->get()
            ->keyBy('period_month');

        $stats = [];
        for ($month = 1; $month <= 12; $month++) {
            $stats[$month] = [
                'month'        => $month,
                'month_name'   => Carbon::create()->month($month)->format('F'),
                'income'       => $monthlyStats->get($month)?->monthly_income ?? 0,
                'expense'      => $monthlyStats->get($month)?->monthly_expense ?? 0,
                'gross_profit' => $monthlyStats->get($month)?->gross_profit ?? 0,
                'net_profit'   => $monthlyStats->get($month)?->net_profit ?? 0,
                'status'       => $monthlyStats->get($month)?->status ?? 'not_processed',
            ];
        }

        return [
            'year'               => $year,
            'monthly_stats'      => $stats,
            'total_income'       => collect($stats)->sum('income'),
            'total_expense'      => collect($stats)->sum('expense'),
            'total_gross_profit' => collect($stats)->sum('gross_profit'),
            'total_net_profit'   => collect($stats)->sum('net_profit'),
        ];
    }

    public function getNetProfitOnly(array $filters): float
    {
        $businessId = Auth::user()->business_id;

        $transactions = Transaction::where('type', 'sale')
            ->where('business_id', $businessId)
            ->where('status', 'completed')
            ->with(['details.product']);

        $this->applyDateFilters($transactions, $filters, 'transaction_date');
        $transactions = $transactions->get();

        $cogsResult = CogsCalculator::calculateForTransactions($transactions);
        $totalGrossProfit = $cogsResult['total_gross_profit'];

        $expenseQuery = $this->basePureExpenseQuery($businessId);
        $this->applyDateFilters($expenseQuery, $filters, 'date');
        $totalExpense = $expenseQuery->sum('amount');

        return $totalGrossProfit - $totalExpense;
    }

    /**
     * Membangun base query beban operasional murni (is_cogs = 0 & category_type = Operasional).
     * Mengecualikan mutasi kas internal (cash_handover, cash_refund, stock_purchase).
     * Jika accounting.use_cashflow_is_cogs aktif, membaca langsung kolom cash_flow.is_cogs.
     * Jika tidak aktif (default), membaca relasi category.is_cogs.
     */
    private function basePureExpenseQuery(int $businessId)
    {
        $query = CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->whereNotIn('flow_type', ['cash_handover', 'cash_refund', 'stock_purchase', 'deposit_refund']);

        if (config('accounting.use_cashflow_is_cogs', false)) {
            $query->where('is_cogs', 0);
        }

        return $query->whereHas('category', function ($q) {
            $q->where('is_cogs', 0)
              ->where('category_type', 'Operasional');
        });
    }

    /**
     * Membuka kembali periode tutup buku bulanan cabang yang sudah selesai.
     */
    public function reopenBranchClosing(int $closingId, string $reason, int $reopenedBy): BranchMonthlyClosing
    {
        $closing = BranchMonthlyClosing::findOrFail($closingId);

        $closing->update([
            'status' => 'draft',
            'notes'  => ($closing->notes ? $closing->notes . ' | ' : '') . "Reopened by User #{$reopenedBy} on " . now()->format('Y-m-d H:i:s') . ": {$reason}",
        ]);

        return $closing;
    }

    private function applyDateFilters($query, array $filters, string $dateColumn): void
    {
        if (!empty($filters['start_date']) && !empty($filters['end_date'])) {
            $startDate = Carbon::parse($filters['start_date'])->startOfDay();
            $endDate = Carbon::parse($filters['end_date'])->endOfDay();
            $query->whereBetween($dateColumn, [$startDate, $endDate]);
        } elseif (!empty($filters['start_date'])) {
            $query->where($dateColumn, '>=', Carbon::parse($filters['start_date'])->startOfDay());
        } elseif (!empty($filters['end_date'])) {
            $query->where($dateColumn, '<=', Carbon::parse($filters['end_date'])->endOfDay());
        }
    }
}
