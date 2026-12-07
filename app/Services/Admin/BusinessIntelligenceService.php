<?php

namespace App\Services\Admin;

use App\Models\Product;
use App\Models\Customer;
use App\Models\Transaction;
use App\Support\BranchContext;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BusinessIntelligenceService
{
    /**
     * Menyediakan wawasan bisnis berdasarkan data untuk bisnis saat ini,
     * termasuk analitik Kaizen (Expenses Operasional Tertinggi serta Opname Mismatch & Pecah Ball).
     */
    public function getBusinessInsights(?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $businessId = Auth::user()->business_id;
        $context = app(BranchContext::class);

        $end = ($endDate ? $endDate->copy() : Carbon::today())->endOfDay();
        $start = ($startDate ? $startDate->copy() : Carbon::today()->subDays(29))->startOfDay();
        if ($start->gt($end)) {
            [$start, $end] = [$end->copy()->startOfDay(), $start->copy()->endOfDay()];
        }

        $topCustomers = Customer::where('business_id', $businessId)
            ->where('customer_type', Customer::TYPE_LOYAL)
            ->orderByDesc('total_purchases')
            ->limit(5)
            ->get();

        $topProductsQuery = Transaction::join('transaction_details', 'transactions.id', '=', 'transaction_details.transaction_id')
            ->join('products', 'transaction_details.product_id', '=', 'products.id')
            ->select('products.name', DB::raw('SUM(transaction_details.quantity) as total_sold'))
            ->where('transactions.type', 'sale')
            ->where('transactions.status', '!=', 'cancelled')
            ->where('transactions.business_id', $businessId)
            ->where('products.name', 'NOT LIKE', '%ongkos kirim%')
            ->where('products.name', 'NOT LIKE', '%ongkir%');

        $context->applyTo($topProductsQuery, 'transactions');

        $topProducts = $topProductsQuery->groupBy('products.name')
            ->orderByDesc('total_sold')
            ->limit(5)
            ->get();

        if ($context->isBranch() && $context->getBranchId() !== null) {
            $branchId = $context->getBranchId();
            $profitMargin = Product::leftJoin('inventory', function ($join) use ($branchId) {
                    $join->on('products.id', '=', 'inventory.product_id')
                         ->where('inventory.branch_id', '=', $branchId);
                })
                ->where('products.business_id', $businessId)
                ->where('products.is_active', true)
                ->where('products.base_price', '>', 0)
                ->where('products.name', 'NOT LIKE', '%ongkos kirim%')
                ->where('products.name', 'NOT LIKE', '%ongkir%')
                ->select(
                    'products.name',
                    DB::raw('ROUND(((products.base_price - COALESCE(NULLIF(inventory.cost_price, 0), products.cost_price, 0)) / products.base_price) * 100, 2) as margin')
                )
                ->orderByDesc('margin')
                ->limit(5)
                ->get();
        } else {
            // Mode Pusat: margin dihitung dari rata-rata tertimbang HPP seluruh cabang aktif
            $products = Product::where('business_id', $businessId)
                ->where('is_active', true)
                ->where('base_price', '>', 0)
                ->where('name', 'NOT LIKE', '%ongkos kirim%')
                ->where('name', 'NOT LIKE', '%ongkir%')
                ->with(['inventories' => function ($q) {
                    $q->withoutGlobalScope('branch')
                      ->whereHas('branch', fn($b) => $b->where('is_active', true));
                }])
                ->get();

            $profitMargin = $products->map(function ($p) {
                $totalStock = (float) $p->inventories->sum('current_stock');
                $totalVal = (float) $p->inventories->sum(fn($inv) => (float) $inv->current_stock * (float) $inv->cost_price);
                if ($totalStock > 0 && $totalVal > 0) {
                    $cogs = $totalVal / $totalStock;
                } else {
                    $cogs = (float) ($p->inventories->avg('cost_price') ?: ($p->cost_price ?? 0));
                }
                $basePrice = (float) $p->base_price;
                $margin = $basePrice > 0 ? round((($basePrice - $cogs) / $basePrice) * 100, 2) : 0.0;
                return (object) ['name' => $p->name, 'margin' => $margin];
            })->sortByDesc('margin')->values()->take(5);
        }

        return [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'top_customers' => $topCustomers,
            'top_selling_products' => $topProducts,
            'highest_margin_products' => $profitMargin,
            'operational_expenses' => $this->getOperationalExpenseAnalytics($businessId, $context, $start, $end),
            'opname_and_break_unit' => $this->getOpnameAndBreakUnitAnalytics($businessId, $context, $start, $end),
        ];
    }

    /**
     * Analitik Kaizen 1: Pengeluaran Operasional Paling Tinggi (Pareto)
     * Selaras SSOT P&L: mengecualikan HPP (is_cogs=1), setor laci (cash_handover),
     * pembelian stok (stock_purchase), refund, dan pengeluaran Non-Operasional.
     */
    private function getOperationalExpenseAnalytics(
        int $businessId,
        BranchContext $context,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $hasIsCogsCf = Schema::hasColumn('cash_flow', 'is_cogs');
        $hasFlowType = Schema::hasColumn('cash_flow', 'flow_type');
        $hasIsCogsCat = Schema::hasColumn('expense_categories', 'is_cogs');
        $hasCategoryType = Schema::hasColumn('expense_categories', 'category_type');

        $query = DB::table('cash_flow')
            ->leftJoin('expense_categories', 'cash_flow.category_id', '=', 'expense_categories.id')
            ->where('cash_flow.business_id', $businessId)
            ->where('cash_flow.type', 'expense')
            ->whereBetween('cash_flow.date', [$startDate->toDateString(), $endDate->toDateString()]);

        if ($hasFlowType) {
            $query->where(function ($q) {
                $q->whereNull('cash_flow.flow_type')
                  ->orWhereIn('cash_flow.flow_type', ['expense', 'salary_external']);
            });
        }

        if ($hasIsCogsCf && $hasIsCogsCat) {
            $query->whereRaw('COALESCE(cash_flow.is_cogs, expense_categories.is_cogs, 0) = 0');
        } elseif ($hasIsCogsCf) {
            $query->whereRaw('COALESCE(cash_flow.is_cogs, 0) = 0');
        } elseif ($hasIsCogsCat) {
            $query->whereRaw('COALESCE(expense_categories.is_cogs, 0) = 0');
        }

        if ($hasCategoryType) {
            $query->where(function ($q) {
                $q->whereNull('expense_categories.category_type')
                  ->orWhere('expense_categories.category_type', '')
                  ->orWhere('expense_categories.category_type', 'Operasional');
            });
        }

        $context->applyTo($query, 'cash_flow');

        $rows = $query
            ->selectRaw("COALESCE(expense_categories.name, 'Operasional Lainnya') as category_name")
            ->selectRaw('SUM(cash_flow.amount) as total_amount')
            ->selectRaw('COUNT(cash_flow.id) as tx_count')
            ->groupByRaw("COALESCE(expense_categories.name, 'Operasional Lainnya')")
            ->orderByDesc('total_amount')
            ->get();

        $totalAmount = (float) $rows->sum('total_amount');
        $totalTransactions = (int) $rows->sum('tx_count');

        $runningTotal = 0.0;
        $categories = [];
        $labels = [];
        $amounts = [];
        $shares = [];
        $cumulativePcts = [];

        foreach ($rows as $row) {
            $amount = (float) $row->total_amount;
            $runningTotal += $amount;
            $sharePct = $totalAmount > 0 ? round(($amount / $totalAmount) * 100, 1) : 0.0;
            $cumPct = $totalAmount > 0 ? round(($runningTotal / $totalAmount) * 100, 1) : 0.0;

            $categories[] = [
                'category_name' => (string) $row->category_name,
                'total_amount' => $amount,
                'tx_count' => (int) $row->tx_count,
                'share_pct' => $sharePct,
                'cumulative_pct' => $cumPct,
            ];

            $labels[] = (string) $row->category_name;
            $amounts[] = $amount;
            $shares[] = $sharePct;
            $cumulativePcts[] = $cumPct;
        }

        return [
            'total_amount' => $totalAmount,
            'total_transactions' => $totalTransactions,
            'top_category' => $categories[0] ?? null,
            'categories' => $categories,
            'chart' => [
                'labels' => $labels,
                'amounts' => $amounts,
                'shares' => $shares,
                'cumulative_pcts' => $cumulativePcts,
            ],
        ];
    }

    /**
     * Analitik Kaizen 2: Frekuensi & Dampak Opname Mismatch serta Aktivitas Pecah Ball.
     */
    private function getOpnameAndBreakUnitAnalytics(
        int $businessId,
        BranchContext $context,
        Carbon $startDate,
        Carbon $endDate
    ): array {
        $dailyMap = [];
        foreach (CarbonPeriod::create($startDate->copy()->startOfDay(), $endDate->copy()->startOfDay()) as $day) {
            $key = $day->toDateString();
            $dailyMap[$key] = [
                'label' => $day->format('d M'),
                'opname_events' => 0,
                'opname_abs_qty' => 0,
                'break_events' => 0,
                'break_qty' => 0,
            ];
        }

        // 1. Opname Mismatch dari stock_movements
        $opnameQuery = DB::table('stock_movements')
            ->leftJoin('products', 'stock_movements.product_id', '=', 'products.id')
            ->where('stock_movements.business_id', $businessId)
            ->whereBetween('stock_movements.created_at', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()])
            ->whereIn('stock_movements.type', ['adjustment', 'opname'])
            ->where('stock_movements.quantity', '!=', 0);

        $context->applyTo($opnameQuery, 'stock_movements');

        $opnameRows = $opnameQuery->select([
            'stock_movements.product_id',
            'stock_movements.quantity',
            'stock_movements.unit_cost',
            'stock_movements.created_at',
            'products.name as product_name',
        ])->get();

        $totalMismatchEvents = 0;
        $totalAbsQty = 0;
        $totalMinusQty = 0;
        $totalPlusQty = 0;
        $estimatedLoss = 0.0;
        $opnameProductAgg = [];

        foreach ($opnameRows as $row) {
            $qty = (int) $row->quantity;
            $absQty = abs($qty);
            $unitCost = (float) ($row->unit_cost ?? 0);
            $dayKey = Carbon::parse($row->created_at)->toDateString();

            $totalMismatchEvents++;
            $totalAbsQty += $absQty;
            if ($qty < 0) {
                $totalMinusQty += $absQty;
                $estimatedLoss += ($absQty * $unitCost);
            } else {
                $totalPlusQty += $qty;
            }

            if (isset($dailyMap[$dayKey])) {
                $dailyMap[$dayKey]['opname_events']++;
                $dailyMap[$dayKey]['opname_abs_qty'] += $absQty;
            }

            $pid = (int) $row->product_id;
            if (!isset($opnameProductAgg[$pid])) {
                $opnameProductAgg[$pid] = [
                    'product_id' => $pid,
                    'product_name' => $row->product_name ?: ('Produk #' . $pid),
                    'mismatch_count' => 0,
                    'net_qty' => 0,
                    'abs_qty' => 0,
                    'estimated_loss' => 0.0,
                ];
            }
            $opnameProductAgg[$pid]['mismatch_count']++;
            $opnameProductAgg[$pid]['net_qty'] += $qty;
            $opnameProductAgg[$pid]['abs_qty'] += $absQty;
            if ($qty < 0) {
                $opnameProductAgg[$pid]['estimated_loss'] += ($absQty * $unitCost);
            }
        }

        usort($opnameProductAgg, function ($a, $b) {
            return $b['abs_qty'] <=> $a['abs_qty'] ?: $b['mismatch_count'] <=> $a['mismatch_count'];
        });
        $topMismatchProducts = array_slice($opnameProductAgg, 0, 8);

        // Ringkasan sesi opname (jika tabel opname_sessions tersedia)
        $totalSessions = 0;
        $sessionsWithMismatch = 0;
        if (Schema::hasTable('opname_sessions')) {
            $sessionsQuery = DB::table('opname_sessions')
                ->where('business_id', $businessId)
                ->whereBetween('created_at', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()]);

            if (Schema::hasColumn('opname_sessions', 'branch_id')) {
                $context->applyTo($sessionsQuery, 'opname_sessions');
            }

            $sessionSummary = $sessionsQuery
                ->selectRaw('COUNT(*) as total_sessions')
                ->selectRaw('SUM(CASE WHEN difference_count > 0 THEN 1 ELSE 0 END) as mismatch_sessions')
                ->first();

            $totalSessions = (int) ($sessionSummary->total_sessions ?? 0);
            $sessionsWithMismatch = (int) ($sessionSummary->mismatch_sessions ?? 0);
        }
        $mismatchRatePct = $totalSessions > 0 ? round(($sessionsWithMismatch / $totalSessions) * 100, 1) : 0.0;

        // 2. Pecah Ball (menangkap semua 3 format catatan: "Pecah Ball (Bahan Baku)", "Pecah Ball: ...", "Pecah ball ke eceran | ...")
        $breakQuery = DB::table('stock_movements')
            ->leftJoin('products', 'stock_movements.product_id', '=', 'products.id')
            ->where('stock_movements.business_id', $businessId)
            ->whereBetween('stock_movements.created_at', [$startDate->copy()->startOfDay(), $endDate->copy()->endOfDay()])
            ->where('stock_movements.type', 'out')
            ->whereRaw("LOWER(COALESCE(stock_movements.notes, '')) LIKE 'pecah ball%'");

        $context->applyTo($breakQuery, 'stock_movements');

        $breakRows = $breakQuery->select([
            'stock_movements.product_id',
            'stock_movements.quantity',
            'stock_movements.created_at',
            'products.name as product_name',
        ])->get();

        $totalBreakEvents = 0;
        $totalBallBroken = 0;
        $breakProductAgg = [];

        foreach ($breakRows as $row) {
            $qty = abs((int) $row->quantity);
            $dayKey = Carbon::parse($row->created_at)->toDateString();

            $totalBreakEvents++;
            $totalBallBroken += $qty;

            if (isset($dailyMap[$dayKey])) {
                $dailyMap[$dayKey]['break_events']++;
                $dailyMap[$dayKey]['break_qty'] += $qty;
            }

            $pid = (int) $row->product_id;
            if (!isset($breakProductAgg[$pid])) {
                $breakProductAgg[$pid] = [
                    'product_id' => $pid,
                    'product_name' => $row->product_name ?: ('Produk #' . $pid),
                    'break_count' => 0,
                    'total_ball_broken' => 0,
                ];
            }
            $breakProductAgg[$pid]['break_count']++;
            $breakProductAgg[$pid]['total_ball_broken'] += $qty;
        }

        usort($breakProductAgg, function ($a, $b) {
            return $b['total_ball_broken'] <=> $a['total_ball_broken'] ?: $b['break_count'] <=> $a['break_count'];
        });
        $topBreakProducts = array_slice($breakProductAgg, 0, 8);

        return [
            'opname' => [
                'total_events' => $totalMismatchEvents,
                'total_abs_qty' => $totalAbsQty,
                'total_minus_qty' => $totalMinusQty,
                'total_plus_qty' => $totalPlusQty,
                'estimated_loss' => $estimatedLoss,
                'total_sessions' => $totalSessions,
                'sessions_with_mismatch' => $sessionsWithMismatch,
                'mismatch_rate_pct' => $mismatchRatePct,
                'top_products' => $topMismatchProducts,
            ],
            'break_unit' => [
                'total_events' => $totalBreakEvents,
                'total_ball_broken' => $totalBallBroken,
                'top_products' => $topBreakProducts,
            ],
            'chart' => [
                'labels' => array_values(array_column($dailyMap, 'label')),
                'opname_events' => array_values(array_column($dailyMap, 'opname_events')),
                'opname_abs_qty' => array_values(array_column($dailyMap, 'opname_abs_qty')),
                'break_events' => array_values(array_column($dailyMap, 'break_events')),
                'break_qty' => array_values(array_column($dailyMap, 'break_qty')),
            ],
        ];
    }
}