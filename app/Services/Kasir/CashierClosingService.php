<?php

namespace App\Services\Kasir;

use App\Models\CashFlow;
use App\Models\CashierOpeningBalance;
use App\Models\CashierShiftClosing;
use App\Models\ExpenseCategory;
use App\Models\Transaction;
use App\Services\Accounting\AccountingPeriodGuard;
use App\Support\BranchContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CashierClosingService
{
    /**
     * Mencatat mutasi kas fisik dari laci kasir ke rekening Owner atau Bank (Cash Handover / Drop).
     * Bukan beban P&L, melainkan transfer kas internal yang mengurangi saldo fisik laci.
     */
    public function recordCashHandover(
        int $businessId,
        int $branchId,
        int $cashierId,
        float $amount,
        ?string $notes = null,
        string $referenceType = 'handover',
        ?string $referenceId = null,
        ?string $date = null
    ): CashFlow {
        return app(BranchContext::class)->runUnscoped(function () use (
            $businessId,
            $branchId,
            $cashierId,
            $amount,
            $notes,
            $referenceType,
            $referenceId,
            $date
        ) {
            $targetDate = $date ? Carbon::parse($date)->toDateString() : now()->toDateString();
            AccountingPeriodGuard::ensurePeriodOpen($businessId, $branchId, $targetDate);

            $category = ExpenseCategory::firstOrCreate(
                [
                    'business_id' => $businessId,
                    'name'        => 'Setoran Kas Laci ke Owner/Bank',
                ],
                [
                    'type'          => 'Operasional',
                    'category_type' => 'Non-usaha',
                    'is_cogs'       => 0,
                    'is_active'     => 1,
                ]
            );

            return CashFlow::create([
                'business_id'    => $businessId,
                'branch_id'      => $branchId,
                'type'           => 'expense',
                'flow_type'      => 'cash_handover',
                'reference_type' => $referenceType,
                'reference_id'   => $referenceId,
                'category_id'    => $category->id,
                'amount'         => $amount,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => 1,
                'description'    => 'Setoran Kas Fisik Laci ke Owner/Bank' . ($notes ? ": {$notes}" : ''),
                'date'           => $targetDate,
                'created_by'     => $cashierId,
            ]);
        });
    }

    /**
     * Menghitung seluruh metrik kas laci kasir (SSOT untuk tutup shift & rekalkulasi historis).
     */
    public function calculateDrawerMetrics(
        int $businessId,
        int $branchId,
        int $userId,
        string $date,
        ?string $excludeClosingExternalRef = null
    ): array {
        return app(BranchContext::class)->runUnscoped(function () use (
            $businessId,
            $branchId,
            $userId,
            $date,
            $excludeClosingExternalRef
        ) {
            $targetDate = Carbon::parse($date)->toDateString();

            // 1. Modal Awal Laci (per kasir, dengan fallback ke Modal Awal cabang jika diinput kasir shift sebelumnya/admin)
            $openingCash = (float) CashierOpeningBalance::where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('user_id', $userId)
                ->whereDate('date', $targetDate)
                ->sum('amount');

            if ($openingCash <= 0) {
                $openingCash = (float) CashierOpeningBalance::where('business_id', $businessId)
                    ->where('branch_id', $branchId)
                    ->whereDate('date', $targetDate)
                    ->sum('amount');
            }

            // 2. Penjualan Tunai Meja Langsung Lunas (SSOT 100% dari tabel cash_flow)
            $cashSales = (float) CashFlow::where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('created_by', $userId)
                ->where('type', 'income')
                ->where('flow_type', 'sale_direct')
                ->where('affects_drawer', 1)
                ->whereRaw('LOWER(payment_method) = ?', ['cash'])
                ->whereDate('date', $targetDate)
                ->sum('amount');

            // 3. Pelunasan Piutang / Kasbon Tunai (Debt Settlement)
            $cashDebtCollection = (float) CashFlow::where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('created_by', $userId)
                ->where('type', 'income')
                ->whereRaw('LOWER(payment_method) = ?', ['cash'])
                ->where('affects_drawer', 1)
                ->where(function ($q) {
                    $q->where('flow_type', 'debt_settlement')
                      ->orWhere(function ($legacy) {
                          $legacy->whereNull('flow_type')
                                 ->where('description', 'LIKE', '%Pelunasan%');
                      });
                })
                ->whereDate('date', $targetDate)
                ->sum('amount');

            // 3b. Deposit Pelanggan Tunai di Laci Kasir (Non-P&L)
            $cashDeposits = (float) CashFlow::where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('created_by', $userId)
                ->where('type', 'income')
                ->whereRaw('LOWER(payment_method) = ?', ['cash'])
                ->where('affects_drawer', 1)
                ->where('flow_type', 'customer_deposit')
                ->whereDate('date', $targetDate)
                ->sum('amount');

            // 4. Pengeluaran Laci Kasir (Beban Operasional & Pembelian Stok Luar)
            $cashExpenses = (float) CashFlow::where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('created_by', $userId)
                ->where('type', 'expense')
                ->where(function ($q) {
                    $q->whereRaw('LOWER(payment_method) = ?', ['cash'])
                      ->orWhereNull('payment_method');
                })
                ->where('affects_drawer', 1)
                ->whereIn('flow_type', ['expense', 'stock_purchase'])
                ->whereDate('date', $targetDate)
                ->sum('amount');

            // 5. Setoran Fisik Laci Tengah Shift / Shift Sebelumnya (mengecualikan handover milik penutupan shift ini agar tidak memotong expected cash ganda)
            $midShiftHandoverQuery = CashFlow::where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('created_by', $userId)
                ->where('type', 'expense')
                ->where(function ($q) {
                    $q->whereRaw('LOWER(payment_method) = ?', ['cash'])
                      ->orWhereNull('payment_method');
                })
                ->where('affects_drawer', 1)
                ->where('flow_type', 'cash_handover')
                ->whereDate('date', $targetDate);

            if ($excludeClosingExternalRef) {
                $midShiftHandoverQuery->where(function ($q) use ($excludeClosingExternalRef) {
                    $q->whereNull('reference_type')
                      ->orWhere('reference_type', '!=', 'shift_closing')
                      ->orWhereNull('reference_id')
                      ->orWhere('reference_id', '!=', $excludeClosingExternalRef);
                });
            }

            $midShiftHandover = (float) $midShiftHandoverQuery->sum('amount');

            $closingHandover = 0.0;
            if ($excludeClosingExternalRef) {
                $closingHandover = (float) CashFlow::where('business_id', $businessId)
                    ->where('branch_id', $branchId)
                    ->where('type', 'expense')
                    ->where('flow_type', 'cash_handover')
                    ->where('reference_type', 'shift_closing')
                    ->where('reference_id', $excludeClosingExternalRef)
                    ->sum('amount');
            }

            // 6. Contra-Entry Refund / Void Tunai & Pengembalian Deposit
            $cashRefunds = (float) CashFlow::where('business_id', $businessId)
                ->where('branch_id', $branchId)
                ->where('created_by', $userId)
                ->where('type', 'expense')
                ->where(function ($q) {
                    $q->whereRaw('LOWER(payment_method) = ?', ['cash'])
                      ->orWhereNull('payment_method');
                })
                ->where('affects_drawer', 1)
                ->whereIn('flow_type', ['cash_refund', 'deposit_refund'])
                ->whereDate('date', $targetDate)
                ->sum('amount');

            // 7. Expected Drawer Cash
            $expectedDrawerCash = round(
                $openingCash + $cashSales + $cashDebtCollection + $cashDeposits
                - ($cashExpenses + $midShiftHandover + $cashRefunds),
                2
            );

            return [
                'opening_cash'         => round($openingCash, 2),
                'cash_sales'           => round($cashSales, 2),
                'cash_debt_collection' => round($cashDebtCollection, 2),
                'cash_deposits'        => round($cashDeposits, 2),
                'cash_expenses'        => round($cashExpenses, 2),
                'mid_shift_handover'   => round($midShiftHandover, 2),
                'closing_handover'     => round($closingHandover, 2),
                'cash_refunds'         => round($cashRefunds, 2),
                'expected_drawer_cash' => $expectedDrawerCash,
            ];
        });
    }

    /**
     * Menghitung rekonsiliasi dan menutup shift kasir harian (Cashier Shift Closing).
     * Mencatat Cash Over/Short (variance) secara permanen.
     */
    public function closeDailyShift(array $data): CashierShiftClosing
    {
        return app(BranchContext::class)->runUnscoped(function () use ($data) {
            $businessId = (int) $data['business_id'];
            $branchId = (int) $data['branch_id'];
            $userId = (int) $data['user_id'];
            $date = !empty($data['date']) ? Carbon::parse($data['date'])->toDateString() : now()->toDateString();
            $shiftCode = $data['shift_code'] ?? 'default';
            $actualCashCounted = (float) ($data['actual_cash_counted'] ?? 0);
            $endingCashForNextShift = (float) ($data['ending_cash_for_next_shift'] ?? 0);
            $notes = $data['notes'] ?? null;
            $closedBy = !empty($data['closed_by']) ? (int) $data['closed_by'] : (Auth::id() ?: $userId);

            AccountingPeriodGuard::ensurePeriodOpen($businessId, $branchId, $date);

            $metrics = $this->calculateDrawerMetrics($businessId, $branchId, $userId, $date);
            $variance = round($actualCashCounted - $metrics['expected_drawer_cash'], 2);

            return CashierShiftClosing::updateOrCreate(
                [
                    'business_id' => $businessId,
                    'branch_id'   => $branchId,
                    'user_id'     => $userId,
                    'date'        => $date,
                    'shift_code'  => $shiftCode,
                ],
                [
                    'opening_cash'               => $metrics['opening_cash'],
                    'cash_sales'                 => $metrics['cash_sales'],
                    'cash_debt_collection'       => $metrics['cash_debt_collection'],
                    'cash_expenses'              => $metrics['cash_expenses'],
                    'cash_handover_amount'       => $metrics['mid_shift_handover'],
                    'cash_refunds'               => $metrics['cash_refunds'],
                    'expected_drawer_cash'       => $metrics['expected_drawer_cash'],
                    'actual_cash_counted'        => $actualCashCounted,
                    'variance'                   => $variance,
                    'ending_cash_for_next_shift' => $endingCashForNextShift,
                    'notes'                      => $notes,
                    'closed_at'                  => now(),
                    'closed_by'                  => $closedBy,
                ]
            );
        });
    }
}
