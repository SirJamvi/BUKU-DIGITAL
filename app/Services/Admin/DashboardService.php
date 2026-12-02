<?php

namespace App\Services\Admin;

use App\Models\Transaction;
use App\Models\TransactionDetail;
use App\Models\Inventory;
use App\Models\Branch;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Models\TransactionEditLog;
use App\Models\FundAllocationSetting;
use App\Models\CashFlow;
use App\Models\CashierOpeningBalance;
use App\Models\Customer;
use App\Models\CustomerDepositLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
use App\Services\Admin\FinancialService;
use App\Services\Accounting\DailyTransactionSummaryService;
use App\Support\BranchCache;
use App\Support\BranchContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Services\Accounting\CogsCalculator;

class DashboardService
{
    protected FinancialService $financialService;
    protected DailyTransactionSummaryService $summaryService;

    /**
     * Injeksi Service FinancialService & DailyTransactionSummaryService ke dalam Constructor
     */
    public function __construct(
        FinancialService $financialService,
        ?DailyTransactionSummaryService $summaryService = null
    ) {
        $this->financialService = $financialService;
        $this->summaryService = $summaryService ?? app(DailyTransactionSummaryService::class);
    }

    /**
     * Mengambil semua data yang diperlukan untuk dashboard admin.
     */
    public function getDashboardData(?Carbon $filterDate = null): array
    {
        $businessId = Auth::user()->business_id;
        
        // Setup Tanggal Sinkron dengan Filter Date
        $targetDate = $filterDate ? $filterDate->copy()->startOfDay() : Carbon::today();
        $previousDate = $targetDate->copy()->subDay();
        $startOfMonth = $targetDate->copy()->startOfMonth();
        $endOfMonth = $targetDate->copy()->endOfMonth();
        $startOfLastMonth = $targetDate->copy()->subMonth()->startOfMonth();
        $endOfLastMonth = $targetDate->copy()->subMonth()->endOfMonth();

        // 1. Metrik Utama (Penjualan Sesuai Tanggal Filter)
        $salesToday = $this->getSalesForDate($businessId, $targetDate);

        // 2. Perhitungan Laba Bersih (Dengan BranchCache terisolasi cabang & tenant)
        // Bulan Ini (Cache 60 detik)
        $thisMonthFilters = [
            'start_date' => $startOfMonth->toDateString(), 
            'end_date' => $endOfMonth->toDateString()
        ];
        $netProfitThisMonth = BranchCache::remember('dashboard_profit_' . $startOfMonth->format('Y_m'), 60, function () use ($thisMonthFilters) {
            return $this->financialService->getNetProfitOnly($thisMonthFilters);
        });

        // Bulan Lalu (Cache 1 jam karena data bulan lalu statis)
        $lastMonthFilters = [
            'start_date' => $startOfLastMonth->toDateString(), 
            'end_date' => $endOfLastMonth->toDateString()
        ];
        $netProfitLastMonth = BranchCache::remember('dashboard_profit_' . $startOfLastMonth->format('Y_m'), 3600, function () use ($lastMonthFilters) {
            return $this->financialService->getNetProfitOnly($lastMonthFilters);
        });

        // 3. Perbandingan & Persentase (Penjualan hari sebelumnya di-cache 1 jam)
        $salesYesterday = BranchCache::remember('sales_prev_' . $previousDate->toDateString(), 3600, function () use ($businessId, $previousDate) {
            return $this->getSalesForDate($businessId, $previousDate);
        }, $previousDate->toDateString());
        $salesChangePercentage = $this->calculatePercentageChange($salesToday, $salesYesterday);
        $profitChangePercentage = $this->calculatePercentageChange($netProfitThisMonth, $netProfitLastMonth);

        // 4. Metrik Operasional Harian Pabrik Es (Abaikan Ongkos Kirim / Ongkir)
        $totalBallSoldToday = (int) TransactionDetail::whereHas('transaction', function ($q) use ($businessId, $targetDate) {
            $q->where('business_id', $businessId)
              ->where('type', 'sale')
              ->where('status', '!=', 'cancelled')
              ->whereDate('transaction_date', $targetDate);
        })
        ->whereHas('product', function ($q) {
            $q->where('name', 'NOT LIKE', '%ongkos kirim%')
              ->where('name', 'NOT LIKE', '%ongkir%');
        })
        ->sum('quantity');

        $cashInToday = (float) Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('payment_status', 'paid')
            ->where('status', 'completed')
            ->whereDate('transaction_date', $targetDate)
            ->sum('total_amount');

        $pendingToday = (float) Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('payment_status', 'pending')
            ->where('status', '!=', 'cancelled')
            ->whereDate('transaction_date', $targetDate)
            ->sum('total_amount');

        // Rincian Saluran Pembayaran Tanggal Filter:
        // A. Penjualan Langsung Lunas di Kasir (Cash SSOT dari cash_flow, DANA, Transfer)
        $todaySalesCash = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'income')
            ->where('flow_type', 'sale_direct')
            ->where('affects_drawer', 1)
            ->whereDate('date', $targetDate)
            ->whereRaw('LOWER(payment_method) = ?', ['cash'])
            ->sum('amount');

        $todaySalesDana = (float) Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('payment_status', 'paid')
            ->where('payment_method', 'dana')
            ->where('status', 'completed')
            ->whereDate('transaction_date', $targetDate)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('cash_flow')
                    ->whereColumn('cash_flow.reference_id', 'transactions.id')
                    ->where(function ($sub) {
                        $sub->where('cash_flow.flow_type', 'debt_settlement')
                            ->orWhere(function ($legacy) {
                                $legacy->whereNull('cash_flow.flow_type')
                                       ->where('cash_flow.description', 'LIKE', '%Pelunasan%');
                            });
                    });
            })
            ->sum('total_amount');

        $todaySalesTransfer = (float) Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('payment_status', 'paid')
            ->whereIn('payment_method', ['transfer', 'transfer-bank', 'transfer_bank', 'bank_transfer'])
            ->where('status', 'completed')
            ->whereDate('transaction_date', $targetDate)
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('cash_flow')
                    ->whereColumn('cash_flow.reference_id', 'transactions.id')
                    ->where(function ($sub) {
                        $sub->where('cash_flow.flow_type', 'debt_settlement')
                            ->orWhere(function ($legacy) {
                                $legacy->whereNull('cash_flow.flow_type')
                                       ->where('cash_flow.description', 'LIKE', '%Pelunasan%');
                            });
                    });
            })
            ->sum('total_amount');

        // B. Pelunasan Kasbon & Pengiriman yang Cair pada Tanggal Filter
        $pelunasanCashToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'income')
            ->where('payment_method', 'cash')
            ->whereDate('date', $targetDate)
            ->where(function ($q) {
                $q->where('flow_type', 'debt_settlement')
                  ->orWhere(function ($legacy) {
                      $legacy->whereNull('flow_type')
                             ->where('description', 'LIKE', '%Pelunasan%');
                  });
            })
            ->sum('amount');

        $pelunasanDanaToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'income')
            ->where('payment_method', 'dana')
            ->whereDate('date', $targetDate)
            ->where(function ($q) {
                $q->where('flow_type', 'debt_settlement')
                  ->orWhere(function ($legacy) {
                      $legacy->whereNull('flow_type')
                             ->where('description', 'LIKE', '%Pelunasan%');
                  });
            })
            ->sum('amount');

        $pelunasanTransferToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'income')
            ->whereIn('payment_method', ['transfer', 'transfer-bank', 'transfer_bank', 'bank_transfer'])
            ->whereDate('date', $targetDate)
            ->where(function ($q) {
                $q->where('flow_type', 'debt_settlement')
                  ->orWhere(function ($legacy) {
                      $legacy->whereNull('flow_type')
                             ->where('description', 'LIKE', '%Pelunasan%');
                  });
            })
            ->sum('amount');

        // C. Pengembalian Dana / Void Hari Ini (cash_refund) untuk Menyesuaikan Arus Kas Riil Netto
        $refundCashToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->where('flow_type', 'cash_refund')
            ->where('payment_method', 'cash')
            ->whereDate('date', $targetDate)
            ->sum('amount');

        $refundDanaToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->where('flow_type', 'cash_refund')
            ->where('payment_method', 'dana')
            ->whereDate('date', $targetDate)
            ->sum('amount');

        $refundTransferToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->where('flow_type', 'cash_refund')
            ->whereIn('payment_method', ['transfer', 'transfer-bank', 'transfer_bank', 'bank_transfer'])
            ->whereDate('date', $targetDate)
            ->sum('amount');

        // C2. Penerimaan & Pengembalian Deposit Pelanggan (Titipan Non-P&L Masuk Kas Riil)
        $depositCashToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'income')
            ->where('flow_type', 'customer_deposit')
            ->where('payment_method', 'cash')
            ->whereDate('date', $targetDate)
            ->sum('amount');

        $depositDanaToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'income')
            ->where('flow_type', 'customer_deposit')
            ->where('payment_method', 'dana')
            ->whereDate('date', $targetDate)
            ->sum('amount');

        $depositTransferToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'income')
            ->where('flow_type', 'customer_deposit')
            ->whereIn('payment_method', ['transfer', 'transfer-bank', 'transfer_bank', 'bank_transfer'])
            ->whereDate('date', $targetDate)
            ->sum('amount');

        $depositRefundCashToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->where('flow_type', 'deposit_refund')
            ->where('payment_method', 'cash')
            ->whereDate('date', $targetDate)
            ->sum('amount');

        $depositRefundDanaToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->where('flow_type', 'deposit_refund')
            ->where('payment_method', 'dana')
            ->whereDate('date', $targetDate)
            ->sum('amount');

        $depositRefundTransferToday = (float) CashFlow::where('business_id', $businessId)
            ->where('type', 'expense')
            ->where('flow_type', 'deposit_refund')
            ->whereIn('payment_method', ['transfer', 'transfer-bank', 'transfer_bank', 'bank_transfer'])
            ->whereDate('date', $targetDate)
            ->sum('amount');

        // Total per saluran masuk uang hari ini (termasuk deposit, dikurangkan refund void & deposit refund)
        $totalInflowCash = max(0.0, ($todaySalesCash + $pelunasanCashToday + $depositCashToday) - ($refundCashToday + $depositRefundCashToday));
        $totalInflowDana = max(0.0, ($todaySalesDana + $pelunasanDanaToday + $depositDanaToday) - ($refundDanaToday + $depositRefundDanaToday));
        $totalInflowTransfer = max(0.0, ($todaySalesTransfer + $pelunasanTransferToday + $depositTransferToday) - ($refundTransferToday + $depositRefundTransferToday));
        $totalAllInflowToday = $totalInflowCash + $totalInflowDana + $totalInflowTransfer;

        // Info Pelunasan Kasbon Lalu Cair Hari Ini
        $pelunasanCairTotal = $pelunasanCashToday + $pelunasanDanaToday + $pelunasanTransferToday;
        $pelunasanCairCash = $pelunasanCashToday;
        $pelunasanCairNonCash = $pelunasanDanaToday + $pelunasanTransferToday;

        // [SSOT] Matriks Ringkasan Transaksi Full (Penjualan, Pelunasan, Deposit, Potong Deposit, Refund/Void, Kasbon)
        $transactionSummary = $this->summaryService->getForBusinessScope($businessId, $targetDate, 0.0);

        // Snapshot Piutang Kasbon Aktif & Saldo Deposit Pelanggan Aktif & Pengiriman Berjalan
        $activeKasbonRows = Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', '!=', 'cancelled')
            ->whereNull('voided_at')
            ->where('payment_status', 'pending')
            ->where(function ($q) {
                $q->whereNull('order_status')
                  ->orWhere('order_status', '!=', 'delivering');
            })
            ->where(function ($q) {
                $q->whereNull('delivery_status')
                  ->orWhere('delivery_status', '!=', 'delivering');
            })
            ->get(['id', 'total_amount', 'deposit_used', 'net_payable_amount']);

        $totalActiveKasbonCount = $activeKasbonRows->count();
        $totalActiveKasbonAmount = (float) $activeKasbonRows->sum(fn ($tx) => (float) $tx->effective_payable_amount);

        $totalActiveDepositBalance = (float) Customer::where('business_id', $businessId)
            ->where('deposit_balance', '>', 0)
            ->sum('deposit_balance');

        $activeDeliveriesRows = Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', '!=', 'cancelled')
            ->whereNull('voided_at')
            ->whereNotIn('order_status', ['cancelled', 'delivered'])
            ->whereNotIn('delivery_status', ['cancelled', 'delivered'])
            ->where(function ($q) {
                $q->where('order_status', 'delivering')
                  ->orWhere('delivery_status', 'delivering');
            })
            ->get(['id', 'total_amount', 'deposit_used', 'net_payable_amount']);

        $activeDeliveriesCount = $activeDeliveriesRows->count();
        $activeDeliveriesAmount = (float) $activeDeliveriesRows->sum(fn ($tx) => (float) $tx->effective_payable_amount);

        // Sisa Stok Cold Storage Hanya untuk Produk Fisik Es Kristal (Abaikan Ongkos Kirim)
        $totalReadyStock = (int) Inventory::where('business_id', $businessId)
            ->whereHas('product', function ($q) {
                $q->where('name', 'NOT LIKE', '%ongkos kirim%')
                  ->where('name', 'NOT LIKE', '%ongkir%');
            })
            ->sum('current_stock');

        $readyStockItems = Inventory::with('product')
            ->where('business_id', $businessId)
            ->whereHas('product', function ($q) {
                $q->where('name', 'NOT LIKE', '%ongkos kirim%')
                  ->where('name', 'NOT LIKE', '%ongkir%');
            })
            ->where('current_stock', '>', 0)
            ->orderBy('current_stock', 'desc')
            ->get();

        // 5. Metrik Pendukung (Stock Warning, User, Activity, Allocation)
        $lowStockItems = Inventory::where('business_id', $businessId)
            ->whereHas('product', function ($q) {
                $q->where('name', 'NOT LIKE', '%ongkos kirim%')
                  ->where('name', 'NOT LIKE', '%ongkir%');
            })
            ->whereColumn('current_stock', '<=', 'min_stock')
            ->count();

        $totalUsers = User::where('business_id', $businessId)->count();
        $activeUsers = 1; // Placeholder
        
        $recentActivities = UserActivityLog::with('user')
            ->where('business_id', $businessId)
            ->latest()
            ->limit(5)
            ->get();

        $fundAllocationSettings = FundAllocationSetting::where('business_id', $businessId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        // 6. DATA GRAFIK
        // A. Data Bulanan (6 Bulan)
        $monthlyPerformance = $this->getMonthlyPerformanceData($businessId, 6);
        
        // B. [BARU] Data Mingguan (4 Minggu Terakhir)
        $weeklyPerformance = $this->getWeeklyPerformanceData($businessId);

        // 7. Hitung Rata-rata & Margin (Menggunakan data bulanan sebagai acuan)
        $salesArr = $monthlyPerformance['sales'];
        $profitArr = $monthlyPerformance['profits'];
        
        $count = count($salesArr);
        $avgSales = $count ? round(array_sum($salesArr) / $count, 2) : 0;
        $avgProfit = $count ? round(array_sum($profitArr) / $count, 2) : 0;
        $profitMargin = $avgSales > 0 
            ? round(($avgProfit / $avgSales) * 100, 2) 
            : 0;

        return [
            'salesToday' => $salesToday,
            'salesChangePercentage' => $salesChangePercentage,
            'totalBallSoldToday' => $totalBallSoldToday,
            'cashInToday' => $cashInToday,
            'pendingToday' => $pendingToday,
            'totalInflowCash' => $totalInflowCash,
            'totalInflowDana' => $totalInflowDana,
            'totalInflowTransfer' => $totalInflowTransfer,
            'totalAllInflowToday' => $totalAllInflowToday,
            'pelunasanCairTotal' => $pelunasanCairTotal,
            'pelunasanCairCash' => $pelunasanCairCash,
            'pelunasanCairNonCash' => $pelunasanCairNonCash,
            'transactionSummary' => $transactionSummary,
            'totalActiveKasbonCount' => $totalActiveKasbonCount,
            'totalActiveKasbonAmount' => $totalActiveKasbonAmount,
            'totalActiveDepositBalance' => $totalActiveDepositBalance,
            'activeDeliveriesCount' => $activeDeliveriesCount,
            'activeDeliveriesAmount' => $activeDeliveriesAmount,
            'totalReadyStock' => $totalReadyStock,
            'readyStockItems' => $readyStockItems,
            'netProfitThisMonth' => $netProfitThisMonth,
            'profitChangePercentage' => $profitChangePercentage,
            'lowStockItems' => $lowStockItems,
            'activeUsers' => $activeUsers,
            'totalUsers' => $totalUsers,
            'recentActivities' => $recentActivities,
            'fundAllocationData' => $fundAllocationSettings,
            'monthlyPerformanceData' => $monthlyPerformance,
            'weeklyPerformanceData' => $weeklyPerformance, // [BARU] Ditambahkan ke return array
            'avgSales' => $avgSales,
            'avgProfit' => $avgProfit,
            'profitMargin' => $profitMargin,
        ];
    }

    /**
     * Mengambil total penjualan untuk tanggal tertentu.
     */
    private function getSalesForDate(int $businessId, Carbon $date): float
    {
        return Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', '!=', 'cancelled')
            ->whereDate('transaction_date', $date)
            ->sum('total_amount');
    }

    /**
     * Mengambil total penjualan untuk rentang tanggal tertentu.
     */
    private function getSalesForDateRange(int $businessId, Carbon $startDate, Carbon $endDate): float
    {
        return Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', '!=', 'cancelled')
            ->whereBetween('transaction_date', [$startDate, $endDate])
            ->sum('total_amount');
    }

    /**
     * Menghitung persentase perubahan.
     */
    private function calculatePercentageChange(float $current, float $previous): float
    {
        if ($previous == 0) {
            return $current > 0 ? 100.0 : 0.0;
        }
        return round((($current - $previous) / $previous) * 100, 2);
    }

    /**
     * Mengambil data performa bulanan untuk chart.
     */
    private function getMonthlyPerformanceData(int $businessId, int $months): array
    {
        return BranchCache::remember('dashboard_monthly_perf', 600, function () use ($businessId, $months) {
            $labels = [];
            $salesData = [];
            $profitData = [];

            for ($i = $months - 1; $i >= 0; $i--) {
                $date = Carbon::now()->subMonths($i);
                $labels[] = $date->isoFormat('MMMM');
                $startOfMonth = $date->copy()->startOfMonth();
                $endOfMonth = $date->copy()->endOfMonth();

                // Penjualan (Jutaan)
                $sales = $this->getSalesForDateRange($businessId, $startOfMonth, $endOfMonth);
                $salesData[] = round($sales / 1000000, 2);

                // Profit (Jutaan) via FinancialService
                $monthFilters = [
                    'start_date' => $startOfMonth->toDateString(), 
                    'end_date' => $endOfMonth->toDateString()
                ];
                $netProfit = $this->financialService->getNetProfitOnly($monthFilters);
                $profitData[] = round($netProfit / 1000000, 2);
            }

            return [
                'labels' => $labels,
                'sales' => $salesData,
                'profits' => $profitData,
            ];
        }, $months);
    }

    /**
     * [BARU] Mengambil data performa mingguan (4 minggu terakhir)
     */
    private function getWeeklyPerformanceData(int $businessId): array
    {
        return BranchCache::remember('dashboard_weekly_perf', 600, function () use ($businessId) {
            $labels = [];
            $salesData = [];
            $profitData = [];

            // Loop 4 minggu terakhir (0 = minggu ini, 3 = 3 minggu lalu)
            for ($i = 3; $i >= 0; $i--) {
                $date = Carbon::now()->subWeeks($i);
                
                // Tentukan awal dan akhir minggu
                $startOfWeek = $date->copy()->startOfWeek();
                $endOfWeek = $date->copy()->endOfWeek();

                // Label range tanggal
                $labels[] = $startOfWeek->format('d M') . ' - ' . $endOfWeek->format('d M');

                // Hitung Penjualan Mingguan
                $sales = $this->getSalesForDateRange($businessId, $startOfWeek, $endOfWeek);
                $salesData[] = round($sales / 1000000, 2); // Dalam Jutaan

                // Hitung Profit Mingguan via FinancialService
                $weekFilters = [
                    'start_date' => $startOfWeek->toDateString(), 
                    'end_date' => $endOfWeek->toDateString()
                ];
                $netProfit = $this->financialService->getNetProfitOnly($weekFilters);
                $profitData[] = round($netProfit / 1000000, 2); // Dalam Jutaan
            }

            return [
                'labels' => $labels,
                'sales' => $salesData,
                'profits' => $profitData,
            ];
        });
    }

    /**
     * Menghitung Dual-Metric Kasir (Saldo Fisik Laci & Estimasi Laba Bersih Shift).
     * 1. Saldo Fisik Laci: [Kas Awal] + [Kas Masuk] + [Pelunasan] - [Semua Kas Keluar Laci]
     * 2. Estimasi Laba Shift: [Omset Penjualan] - [COGS Snapshot] - [Beban Ops Murni (is_cogs = 0)]
     */
    public function getCashierCashOnHandData(int $businessId, Carbon $filterDate): array
    {
        // Ambil user yang memiliki role 'kasir' (role utama maupun rangkap) yang aktif atau memiliki aktivitas transaksi / kas masuk-keluar di tanggal ini
        $users = User::with('branch')
            ->where('business_id', $businessId)
            ->where(function ($q) {
                $q->where('role', 'kasir')
                  ->orWhereJsonContains('secondary_roles', 'kasir');
            })
            ->where(function ($q) use ($filterDate) {
                $q->where('is_active', true)
                  ->orWhereHas('transactions', function ($tq) use ($filterDate) {
                      $tq->whereDate('transaction_date', $filterDate);
                  })
                  ->orWhereIn('id', function ($cq) use ($filterDate) {
                      $cq->select('created_by')->from('cash_flow')->whereDate('date', $filterDate);
                  });
            })
            ->orderBy('name', 'asc')
            ->get();

        $cashierData = [];
        $dateStr = $filterDate->toDateString();

        // Batch-fetch untuk mencegah N+1 saat membangun Matriks Transaksi Full per kasir
        $allCashFlowsForDate = CashFlow::where('business_id', $businessId)
            ->whereIn('type', ['income', 'expense'])
            ->whereDate('date', $dateStr)
            ->get()
            ->groupBy('created_by');

        $depositDebitsQuery = CustomerDepositLog::where('business_id', $businessId)
            ->where('type', 'debit')
            ->whereDate('created_at', $dateStr)
            ->where(function ($q) {
                $q->whereNull('transaction_id')
                    ->orWhereHas('transaction', function ($tq) {
                        $tq->withoutGlobalScopes()
                            ->where('status', '!=', 'cancelled')
                            ->whereNull('voided_at');
                    });
            });
        app(BranchContext::class)->applyTo($depositDebitsQuery, 'customer_deposit_logs', 'branch_id');
        $allDepositDebitsForDate = $depositDebitsQuery->get()->groupBy('created_by');

        $allActiveSalesForDate = Transaction::where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', '!=', 'cancelled')
            ->whereNull('voided_at')
            ->whereDate('transaction_date', $dateStr)
            ->get()
            ->groupBy('created_by');

        foreach ($users as $user) {
            // Validasi ketat: Abaikan akun non-kasir
            if (!$user->hasRole('kasir')) {
                continue;
            }

            // 1. Transaksi Penjualan Tunai Lunas Langsung di Meja Kasir (Masuk ke Laci)
            // HANYA transaksi tunai yang dibuat langsung lunas di POS oleh kasir ini
            // Mengecualikan transaksi yang dilunasi lewat proses pelunasan kasbon/pengiriman driver agar:
            // - Mencegah double-counting
            // - Mencegah uang pelunasan shift sore (Kasir B) salah masuk ke laci pembuat nota shift pagi (Kasir A)
            // Penjualan Tunai Meja Langsung Lunas (SSOT 100% dari tabel cash_flow)
            $cashSalesQuery = CashFlow::where('business_id', $businessId)
                ->where('created_by', $user->id)
                ->where('type', 'income')
                ->where('flow_type', 'sale_direct')
                ->where('affects_drawer', 1)
                ->whereDate('date', $filterDate)
                ->whereRaw('LOWER(payment_method) = ?', ['cash']);

            $cashSalesAmount = (float) $cashSalesQuery->sum('amount');
            $cashOrdersCount = $cashSalesQuery->count();

            // 2. Pelunasan Kasbon & Setoran Driver Tunai yang Diterima Kasir Ini (dari tabel cash_flow)
            // Uang kas fisik masuk 100% ke kasir yang menerima uang & menekan tombol pelunasan/selesaikan pengiriman
            // (hanya yang memotong/menambah laci kasir: affects_drawer = 1 & cash)
            $pelunasanCashAmount = (float) CashFlow::where('cash_flow.business_id', $businessId)
                ->where('cash_flow.created_by', $user->id)
                ->where('cash_flow.type', 'income')
                ->where('cash_flow.payment_method', 'cash')
                ->where('cash_flow.affects_drawer', 1)
                ->whereDate('cash_flow.date', $filterDate)
                ->where(function ($q) {
                    $q->where('cash_flow.flow_type', 'debt_settlement')
                      ->orWhere(function ($legacy) {
                          $legacy->whereNull('cash_flow.flow_type')
                                 ->where('cash_flow.description', 'LIKE', '%Pelunasan%');
                      });
                })
                ->sum('amount');

            // 2b. Penerimaan Deposit Pelanggan Tunai di Laci Kasir (Non-P&L)
            $depositCashAmount = (float) CashFlow::where('cash_flow.business_id', $businessId)
                ->where('cash_flow.created_by', $user->id)
                ->where('cash_flow.type', 'income')
                ->where('cash_flow.payment_method', 'cash')
                ->where('cash_flow.flow_type', 'customer_deposit')
                ->where('cash_flow.affects_drawer', 1)
                ->whereDate('cash_flow.date', $filterDate)
                ->sum('amount');

            $totalCashIn = $cashSalesAmount + $pelunasanCashAmount + $depositCashAmount;

            // 3. Seluruh Penjualan Hari Ini (Tunai, Non-Tunai & Kasbon) untuk Perhitungan Omset & COGS
            $allSalesToday = Transaction::with(['details.product'])
                ->where('business_id', $businessId)
                ->where('created_by', $user->id)
                ->where('type', 'sale')
                ->where('status', 'completed')
                ->whereDate('transaction_date', $filterDate)
                ->get();

            $totalSalesRevenue = (float) $allSalesToday->sum('total_amount');

            // 4. Hitung COGS / HPP Berdasarkan CogsCalculator Terpusat
            $cogsResult = CogsCalculator::calculateForTransactions($allSalesToday);
            $cogsAmount = $cogsResult['total_cogs'];
            $itemsSoldBreakdown = [];
            $strict = (bool) config('accounting.strict_cogs', false);

            foreach ($allSalesToday as $trx) {
                foreach ($trx->details as $detail) {
                    $product = $detail->product;
                    // Abaikan produk jasa (misal: ongkos kirim)
                    if ($product && $product->isService()) {
                        continue;
                    }

                    $pName = optional($product)->name ?? 'Produk';
                    $qty = (float) $detail->quantity;
                    $rawCost = $detail->cost_price;
                    if ($rawCost === null) {
                        $branchCost = null;
                        $branchId = $trx->branch_id;
                        $productId = $detail->product_id;
                        if ($branchId && $productId) {
                            $inv = Inventory::withoutGlobalScope('branch')
                                ->where('branch_id', $branchId)
                                ->where('product_id', $productId)
                                ->first();
                            if ($inv && (float) $inv->cost_price > 0) {
                                $branchCost = (float) $inv->cost_price;
                            }
                        }
                        $costPrice = ($branchCost !== null)
                            ? $branchCost
                            : ($strict ? 0.0 : (float) (optional($product)->cost_price ?? 0));
                    } else {
                        $costPrice = (float) $rawCost;
                    }
                    $subCogs = $costPrice * $qty;

                    if (!isset($itemsSoldBreakdown[$pName])) {
                        $itemsSoldBreakdown[$pName] = [
                            'name'       => $pName,
                            'qty'        => 0,
                            'unit'       => optional($product)->unit ?? 'Ball',
                            'cost_price' => $costPrice,
                            'total_cogs' => 0,
                        ];
                    }
                    $itemsSoldBreakdown[$pName]['qty'] += $qty;
                    $itemsSoldBreakdown[$pName]['total_cogs'] += $subCogs;
                }
            }

            // 5. METRIK 1: Saldo Fisik Laci ($physicalCashDrawer / Cash on Hand)
            // Modal awal laci kasir (kas kemarin)
            $openingRecord = CashierOpeningBalance::where('business_id', $businessId)
                ->where('user_id', $user->id)
                ->whereDate('date', $filterDate)
                ->first();
            $openingCash = $openingRecord ? (float) $openingRecord->amount : 0.0;

            // Kas keluar fisik dari laci kasir (hanya yang memotong laci kasir: affects_drawer = 1 & cash)
            $drawerCashExpensesQuery = CashFlow::with('category')
                ->where('business_id', $businessId)
                ->where('created_by', $user->id)
                ->where('type', 'expense')
                ->where('affects_drawer', 1)
                ->where('payment_method', 'cash')
                ->whereIn('flow_type', ['expense', 'stock_purchase', 'cash_handover', 'cash_refund', 'deposit_refund'])
                ->whereDate('date', $filterDate);

            $allCashExpensesAmount = (float) $drawerCashExpensesQuery->sum('amount');

            // Ambil SEMUA daftar pengeluaran kasir ini untuk modal rincian (baik yang potong laci maupun uang bos)
            $expensesList = CashFlow::with('category')
                ->where('business_id', $businessId)
                ->where('created_by', $user->id)
                ->where('type', 'expense')
                ->whereDate('date', $filterDate)
                ->get();

            $physicalCashDrawer = $openingCash + $cashSalesAmount + $pelunasanCashAmount + $depositCashAmount - $allCashExpensesAmount;

            // 6. METRIK 2: Estimasi Laba Bersih Shift ($shiftNetProfit)
            // Hanya memperhitungkan beban operasional murni (is_cogs = 0 & category_type = Operasional) agar tidak double-counting dengan COGS
            // Serta mengecualikan gaji eksternal (funding_source = external) dan mutasi internal
            $operationalExpensesAmount = (float) CashFlow::where('business_id', $businessId)
                ->where('created_by', $user->id)
                ->where('type', 'expense')
                ->where('funding_source', '!=', 'external')
                ->where('flow_type', 'expense')
                ->whereHas('category', function ($q) {
                    $q->where('is_cogs', 0)
                      ->where('category_type', 'Operasional');
                })
                ->whereDate('date', $filterDate)
                ->sum('amount');

            // Laba Bersih = Omset Penjualan - COGS - Beban Operasional Murni
            $shiftNetProfit = $totalSalesRevenue - $cogsAmount - $operationalExpensesAmount;

            // 7. Transaksi Non-Tunai Langsung Hari Ini (DANA & Transfer Bank)
            $nonCashDana = (float) Transaction::where('business_id', $businessId)
                ->where('created_by', $user->id)
                ->where('type', 'sale')
                ->where('payment_status', 'paid')
                ->where('payment_method', 'dana')
                ->where('status', 'completed')
                ->whereDate('transaction_date', $filterDate)
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('cash_flow')
                        ->whereColumn('cash_flow.reference_id', 'transactions.id')
                        ->where(function ($sub) {
                            $sub->where('cash_flow.flow_type', 'debt_settlement')
                                ->orWhere(function ($legacy) {
                                    $legacy->whereNull('cash_flow.flow_type')
                                           ->where('cash_flow.description', 'LIKE', '%Pelunasan%');
                                });
                        });
                })
                ->sum('total_amount');

            $nonCashTransfer = (float) Transaction::where('business_id', $businessId)
                ->where('created_by', $user->id)
                ->where('type', 'sale')
                ->where('payment_status', 'paid')
                ->whereIn('payment_method', ['transfer', 'transfer-bank', 'transfer_bank', 'bank_transfer'])
                ->where('status', 'completed')
                ->whereDate('transaction_date', $filterDate)
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('cash_flow')
                        ->whereColumn('cash_flow.reference_id', 'transactions.id')
                        ->where(function ($sub) {
                            $sub->where('cash_flow.flow_type', 'debt_settlement')
                                ->orWhere(function ($legacy) {
                                    $legacy->whereNull('cash_flow.flow_type')
                                           ->where('cash_flow.description', 'LIKE', '%Pelunasan%');
                                });
                        });
                })
                ->sum('total_amount');

            $nonCashSalesAmount = $nonCashDana + $nonCashTransfer;

            // 8. Pelunasan Kasbon via Non-Tunai yang Diproses Kasir Ini (Tidak Masuk Laci Fisik)
            $pelunasanDanaAmount = (float) CashFlow::where('cash_flow.business_id', $businessId)
                ->where('cash_flow.created_by', $user->id)
                ->where('cash_flow.type', 'income')
                ->where('cash_flow.payment_method', 'dana')
                ->whereDate('cash_flow.date', $filterDate)
                ->where(function ($q) {
                    $q->where('cash_flow.flow_type', 'debt_settlement')
                      ->orWhere(function ($legacy) {
                          $legacy->whereNull('cash_flow.flow_type')
                                 ->where('cash_flow.description', 'LIKE', '%Pelunasan%');
                      });
                })
                ->sum('amount');

            $pelunasanTransferAmount = (float) CashFlow::where('cash_flow.business_id', $businessId)
                ->where('cash_flow.created_by', $user->id)
                ->where('cash_flow.type', 'income')
                ->whereIn('cash_flow.payment_method', ['transfer', 'transfer-bank', 'transfer_bank', 'bank_transfer'])
                ->whereDate('cash_flow.date', $filterDate)
                ->where(function ($q) {
                    $q->where('cash_flow.flow_type', 'debt_settlement')
                      ->orWhere(function ($legacy) {
                          $legacy->whereNull('cash_flow.flow_type')
                                 ->where('cash_flow.description', 'LIKE', '%Pelunasan%');
                      });
                })
                ->sum('amount');

            $pelunasanNonCashTotal = $pelunasanDanaAmount + $pelunasanTransferAmount;

            // 9. Kasbon Baru Hari Ini
            $kasbonAmount = (float) Transaction::where('business_id', $businessId)
                ->where('created_by', $user->id)
                ->where('type', 'sale')
                ->where('payment_status', 'pending')
                ->where('status', 'completed')
                ->whereDate('transaction_date', $filterDate)
                ->sum('total_amount');

            // 10. [SSOT] Matriks Transaksi Full Per Kasir (100% identik dengan Dashboard Kasir)
            $userCashFlows = $allCashFlowsForDate->get($user->id, collect());
            $userDepositDebits = $allDepositDebitsForDate->get($user->id, collect());
            $userActiveSales = $allActiveSalesForDate->get($user->id, collect());
            $txSummary = $this->summaryService->buildFromCollections(
                $userCashFlows,
                $userDepositDebits,
                $userActiveSales,
                $openingCash
            );

            $depositDanaAmount = (float) $txSummary['deposit']['in_dana'];
            $depositTransferAmount = (float) $txSummary['deposit']['in_transfer'];
            $depositTotalAmount = (float) $txSummary['deposit']['in_total'];
            $depositUsedTotal = (float) $txSummary['deposit']['used_total'];
            $depositRefundTotal = (float) $txSummary['deposit']['refund_total'];
            $cashRefundTotal = (float) $txSummary['rows']['refund_void']['total_money'];

            $hasActivity = (
                $openingCash > 0
                || $totalCashIn > 0
                || $allCashExpensesAmount > 0
                || $cogsAmount > 0
                || $nonCashDana > 0
                || $nonCashTransfer > 0
                || $pelunasanNonCashTotal > 0
                || $depositTotalAmount > 0
                || $depositUsedTotal > 0
                || $kasbonAmount > 0
                || $cashOrdersCount > 0
                || $expensesList->isNotEmpty()
            );

            // Jika kasir tidak aktif dan sama sekali tidak ada aktivitas di tanggal filter, jangan tampilkan
            if (!$user->is_active && !$hasActivity) {
                continue;
            }

            $cashierData[] = [
                'user_id'                  => $user->id,
                'name'                     => $user->name,
                'branch_name'              => $user->branch->name ?? '-',
                'branch_code'              => $user->branch->code ?? '-',
                'role'                     => $user->role,
                'phone'                    => $user->phone ?? '-',
                'total_cash_in'            => $totalCashIn,
                'cash_sales'               => $cashSalesAmount,
                'pelunasan_cash'           => $pelunasanCashAmount,
                'deposit_cash'             => $depositCashAmount,
                'deposit_dana'             => $depositDanaAmount,
                'deposit_transfer'         => $depositTransferAmount,
                'deposit_total'            => $depositTotalAmount,
                'deposit_used_total'       => $depositUsedTotal,
                'deposit_refund_total'     => $depositRefundTotal,
                'cash_refund_total'        => $cashRefundTotal,
                'cash_orders_count'        => $cashOrdersCount,
                'sales_revenue'            => $totalSalesRevenue,
                'cogs'                     => $cogsAmount,
                'items_sold'               => array_values($itemsSoldBreakdown),
                'expenses'                 => $allCashExpensesAmount,
                'expenses_list'            => $expensesList,
                'operational_expenses'     => $operationalExpensesAmount,
                'opening_cash'             => $openingCash,
                'physical_drawer'          => $physicalCashDrawer,
                'shift_net_profit'         => $shiftNetProfit,
                'real_cash_on_hand'        => $physicalCashDrawer, // Alias untuk kompatibilitas
                'non_cash_sales'           => $nonCashSalesAmount,
                'non_cash_dana'            => $nonCashDana,
                'non_cash_transfer'        => $nonCashTransfer,
                'pelunasan_non_cash_total' => $pelunasanNonCashTotal,
                'pelunasan_dana'           => $pelunasanDanaAmount,
                'pelunasan_transfer'       => $pelunasanTransferAmount,
                'kasbon'                   => $kasbonAmount,
                'has_activity'             => $hasActivity,
                'missing_cogs_count'       => $cogsResult['missing_cogs_count'],
                'missing_cogs_revenue'     => $cogsResult['missing_cogs_revenue'],
                'transaction_summary'      => $txSummary,
            ];
        }

        // Urutkan: Kasir Aktif di paling depan/kiri atas,
        // disusul Saldo Fisik Laci terbesar, lalu kasir Standby di urutan belakang.
        usort($cashierData, function ($a, $b) {
            if ($a['has_activity'] !== $b['has_activity']) {
                return $b['has_activity'] <=> $a['has_activity'];
            }
            if ($a['has_activity']) {
                return $b['physical_drawer'] <=> $a['physical_drawer'];
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return $cashierData;
    }

    /**
     * Menghitung total agregasi ringkasan kasir di Service SSOT (Bebas kalkulasi di Blade).
     */
    public function computeCashierSummaryTotals(array $cashierMonitoring): array
    {
        $coll = collect($cashierMonitoring);
        return [
            'total_cashiers_count'   => $coll->count(),
            'active_cashiers_count'  => $coll->where('has_activity', true)->count(),
            'standby_cashiers_count' => $coll->where('has_activity', false)->count(),
            'total_cash_in'          => (float) $coll->sum('total_cash_in'),
            'total_cogs'             => (float) $coll->sum('cogs'),
            'total_expenses'         => (float) $coll->sum('expenses'),
            'total_drawer'           => (float) $coll->sum('physical_drawer'),
            'total_shift_profit'     => (float) $coll->sum('shift_net_profit'),
            'missing_cogs_count'     => (int) $coll->sum('missing_cogs_count'),
            'missing_cogs_revenue'   => (float) $coll->sum('missing_cogs_revenue'),
        ];
    }

    /**
     * Mengambil log aktivitas pelunasan pending payment / kasbon / pengiriman pada tanggal filter berjalan.
     * Berdasarkan waktu klik / created_at pada cash_flow.
     */
    public function getSettlementAuditLogs(int $businessId, Carbon $filterDate): \Illuminate\Support\Collection
    {
        return CashFlow::with(['createdBy', 'transaction.customer', 'transaction.driver'])
            ->where('business_id', $businessId)
            ->where('type', 'income')
            ->where(function ($q) {
                $q->where('flow_type', 'debt_settlement')
                  ->orWhere(function ($legacy) {
                      $legacy->whereNull('flow_type')
                             ->where('description', 'LIKE', '%Pelunasan%');
                  });
            })
            ->whereDate('created_at', $filterDate)
            ->orderBy('created_at', 'desc')
            ->get();
    }

    /**
     * Mengambil log audit edit transaksi (Before → After) pada tanggal filter berjalan.
     */
    public function getTransactionEditLogs(int $businessId, Carbon $filterDate, int $limit = 20): \Illuminate\Support\Collection
    {
        if (!Schema::hasTable('transaction_edit_logs')) {
            return collect();
        }

        return TransactionEditLog::with(['transaction', 'editor', 'branch'])
            ->where('business_id', $businessId)
            ->whereDate('created_at', $filterDate)
            ->latest('created_at')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * Mengambil data perbandingan performa harian seluruh cabang aktif (Mode Konsolidasi).
     * Menggunakan query agregasi GROUP BY branch_id tunggal untuk omzet, kas, dan stok kritis.
     */
    public function getBranchComparisonData(int $businessId, Carbon $date): array
    {
        $branches = Branch::where('business_id', $businessId)
            ->where('is_active', true)
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get();

        $dateStr = $date->toDateString();

        // 1. Omzet Penjualan Hari Ini per Cabang
        $omzetByBranch = DB::table('transactions')
            ->select('branch_id', DB::raw('SUM(total_amount) as total_omzet'))
            ->where('business_id', $businessId)
            ->where('type', 'sale')
            ->where('status', '!=', 'cancelled')
            ->whereDate('transaction_date', $dateStr)
            ->whereNotNull('branch_id')
            ->groupBy('branch_id')
            ->pluck('total_omzet', 'branch_id')
            ->all();

        // 2. Kas Masuk Tunai Hari Ini per Cabang
        $cashInByBranch = DB::table('cash_flow')
            ->select('branch_id', DB::raw('SUM(amount) as total_cash_in'))
            ->where('business_id', $businessId)
            ->where('type', 'income')
            ->where('payment_method', 'cash')
            ->whereDate('date', $dateStr)
            ->whereNotNull('branch_id')
            ->groupBy('branch_id')
            ->pluck('total_cash_in', 'branch_id')
            ->all();

        // 3. Kas Keluar Tunai Hari Ini per Cabang
        $cashOutByBranch = DB::table('cash_flow')
            ->select('branch_id', DB::raw('SUM(amount) as total_cash_out'))
            ->where('business_id', $businessId)
            ->where('type', 'expense')
            ->where('payment_method', 'cash')
            ->whereDate('date', $dateStr)
            ->whereNotNull('branch_id')
            ->groupBy('branch_id')
            ->pluck('total_cash_out', 'branch_id')
            ->all();

        // 4. Jumlah Produk Stok Kritis per Cabang (current_stock <= min_stock)
        $criticalStockByBranch = DB::table('inventory')
            ->join('products', 'inventory.product_id', '=', 'products.id')
            ->select('inventory.branch_id', DB::raw('COUNT(inventory.id) as critical_count'))
            ->where('inventory.business_id', $businessId)
            ->where('products.is_active', true)
            ->where('products.name', 'NOT LIKE', '%ongkos kirim%')
            ->where('products.name', 'NOT LIKE', '%ongkir%')
            ->whereRaw('inventory.current_stock <= inventory.min_stock')
            ->whereNotNull('inventory.branch_id')
            ->groupBy('inventory.branch_id')
            ->pluck('critical_count', 'branch_id')
            ->all();

        $result = [];
        foreach ($branches as $branch) {
            $bId = $branch->id;
            $omzet = (float) ($omzetByBranch[$bId] ?? 0);
            $cashIn = (float) ($cashInByBranch[$bId] ?? 0);
            $cashOut = (float) ($cashOutByBranch[$bId] ?? 0);
            $netCash = $cashIn - $cashOut;
            $criticalCount = (int) ($criticalStockByBranch[$bId] ?? 0);

            $result[] = [
                'branch_id'            => $branch->id,
                'branch_name'          => $branch->name,
                'branch_code'          => $branch->code,
                'is_main'              => (bool) $branch->is_main,
                'omzet_today'          => $omzet,
                'cash_today'           => $netCash,
                'critical_stock_count' => $criticalCount,
            ];
        }

        return $result;
    }
}