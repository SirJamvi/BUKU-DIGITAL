<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CashFlow;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Inventory;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Admin\FinancialService;
use App\Services\Kasir\CashierClosingService;
use App\Support\BranchContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class FinancialTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Branch $branch;
    protected User $admin;
    protected User $cashier;
    protected Customer $customer;
    protected Product $product;
    protected ExpenseCategory $opexCategory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create(['name' => 'Bisnis Es Kristal Finance Test']);
        $this->branch = Branch::create([
            'business_id' => $this->business->id,
            'name'        => 'Cabang Pusat',
            'code'        => 'CB-PUSAT',
            'is_main'     => true,
            'is_active'   => true,
        ]);

        $this->admin = User::create([
            'business_id' => $this->business->id,
            'branch_id'   => $this->branch->id,
            'name'        => 'Admin Finance',
            'email'       => 'admin-finance@test.com',
            'password'    => bcrypt('password'),
            'role'        => 'admin',
            'is_active'   => true,
        ]);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'branch_id'   => $this->branch->id,
            'name'        => 'Kasir Shift',
            'email'       => 'kasir-shift@test.com',
            'password'    => bcrypt('password'),
            'role'        => 'kasir',
            'is_active'   => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name'        => 'Agen Es Makmur',
            'phone'       => '081234567899',
        ]);

        $prodCat = ProductCategory::create([
            'business_id' => $this->business->id,
            'name'        => 'Es Kristal',
            'is_active'   => true,
            'created_by'  => $this->admin->id,
        ]);

        $this->product = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $prodCat->id,
            'name'        => 'Es Kristal 10kg',
            'unit'        => 'Ball',
            'base_price'  => 20000,
            'cost_price'  => 10000,
            'is_service'  => false,
            'is_active'   => true,
            'created_by'  => $this->admin->id,
        ]);

        Inventory::updateOrCreate(
            [
                'business_id' => $this->business->id,
                'branch_id'   => $this->branch->id,
                'product_id'  => $this->product->id,
            ],
            [
                'cost_price'    => 10000,
                'current_stock' => 1000,
                'min_stock'     => 10,
            ]
        );

        PaymentMethod::create(['business_id' => $this->business->id, 'name' => 'Cash', 'slug' => 'cash', 'is_active' => true]);
        PaymentMethod::create(['business_id' => $this->business->id, 'name' => 'Dana', 'slug' => 'dana', 'is_active' => true]);
        PaymentMethod::create(['business_id' => $this->business->id, 'name' => 'Transfer Bank', 'slug' => 'transfer-bank', 'is_active' => true]);

        $this->opexCategory = ExpenseCategory::create([
            'business_id'   => $this->business->id,
            'name'          => 'Gaji & Operasional',
            'type'          => 'Operasional',
            'category_type' => 'Operasional',
            'is_cogs'       => 0,
            'is_active'     => 1,
        ]);
    }

    public function test_shift_handover_does_not_double_cut_cash_and_payroll_deducts_selected_method(): void
    {
        Auth::login($this->admin);
        app(BranchContext::class)->setConsolidated();

        $date = '2026-11-15';

        // 1. Penjualan Lunas Cash Rp 10.000.000 (500 ball @ 20k, HPP 5.000.000)
        $txCash = Transaction::withoutGlobalScopes()->create([
            'business_id'      => $this->business->id,
            'branch_id'        => $this->branch->id,
            'type'             => 'sale',
            'customer_id'      => $this->customer->id,
            'total_amount'     => 10000000,
            'payment_method'   => 'cash',
            'payment_status'   => 'paid',
            'status'           => 'completed',
            'transaction_date' => Carbon::parse($date . ' 10:00:00'),
            'created_by'       => $this->cashier->id,
        ]);
        $txCash->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 500,
            'cost_price'  => 10000,
            'unit_price'  => 20000,
            'total_price' => 10000000,
        ]);
        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'sale_direct',
            'reference_type' => 'transaction',
            'reference_id'   => (string) $txCash->id,
            'category_id'    => $this->opexCategory->id,
            'amount'         => 10000000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Penjualan Tunai',
            'date'           => $date,
            'created_by'     => $this->cashier->id,
        ]);

        // 2. Penjualan Lunas Dana Rp 2.000.000 (100 ball @ 20k, HPP 1.000.000)
        $txDana = Transaction::withoutGlobalScopes()->create([
            'business_id'      => $this->business->id,
            'branch_id'        => $this->branch->id,
            'type'             => 'sale',
            'customer_id'      => $this->customer->id,
            'total_amount'     => 2000000,
            'payment_method'   => 'dana',
            'payment_status'   => 'paid',
            'status'           => 'completed',
            'transaction_date' => Carbon::parse($date . ' 11:00:00'),
            'created_by'       => $this->cashier->id,
        ]);
        $txDana->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 100,
            'cost_price'  => 10000,
            'unit_price'  => 20000,
            'total_price' => 2000000,
        ]);
        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'sale_direct',
            'reference_type' => 'transaction',
            'reference_id'   => (string) $txDana->id,
            'category_id'    => $this->opexCategory->id,
            'amount'         => 2000000,
            'payment_method' => 'dana',
            'funding_source' => 'owner',
            'affects_drawer' => 0,
            'description'    => 'Penjualan Dana',
            'date'           => $date,
            'created_by'     => $this->cashier->id,
        ]);

        // 3. Setoran akhir shift kasir ke Owner Rp 8.000.000 (pindah dari laci ke simpanan Cash Owner)
        app(BranchContext::class)->runAs($this->branch->id, function () use ($date) {
            app(CashierClosingService::class)->recordCashHandover(
                $this->business->id,
                $this->branch->id,
                $this->cashier->id,
                8000000,
                'Setor akhir shift ke Owner',
                'shift_closing',
                'SHIFT-001',
                $date
            );
        }, $this->business->id);

        // 4. Pencairan Gaji Payroll: Rp 1.500.000 via Cash (simpanan Owner) & Rp 500.000 via Dana
        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'expense',
            'flow_type'      => 'salary_external',
            'reference_type' => 'attendance_salary',
            'reference_id'   => 'ATT-PAY-CASH-1',
            'category_id'    => $this->opexCategory->id,
            'is_cogs'        => 0,
            'amount'         => 1500000,
            'payment_method' => 'cash',
            'funding_source' => 'external',
            'affects_drawer' => 0,
            'description'    => 'Gaji Kasir via Cash Owner',
            'date'           => $date,
            'created_by'     => $this->admin->id,
        ]);

        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'expense',
            'flow_type'      => 'salary_external',
            'reference_type' => 'attendance_salary',
            'reference_id'   => 'ATT-PAY-DANA-2',
            'category_id'    => $this->opexCategory->id,
            'is_cogs'        => 0,
            'amount'         => 500000,
            'payment_method' => 'dana',
            'funding_source' => 'external',
            'affects_drawer' => 0,
            'description'    => 'Gaji Driver via Dana',
            'date'           => $date,
            'created_by'     => $this->admin->id,
        ]);

        app(BranchContext::class)->setConsolidated();
        $report = app(FinancialService::class)->getFinancialReport([
            'start_date' => '2026-11-01',
            'end_date'   => '2026-11-30',
        ]);

        // P&L: Income 12jt - COGS 6jt = Gross 6jt; Opex (Gaji) 2jt -> Laba Bersih = 4jt
        $this->assertEquals(12000000.0, (float) $report['total_income']);
        $this->assertEquals(6000000.0, (float) $report['total_cogs']);
        $this->assertEquals(2000000.0, (float) $report['total_expense']);
        $this->assertEquals(4000000.0, (float) $report['net_profit']);

        $balancesBySlug = collect($report['balances'])->keyBy('slug');

        // Cash: Masuk 10jt - Gaji Cash 1.5jt = 8.5jt (TIDAK dipotong ganda oleh handover 8jt!)
        // Rincian Cash: Di Laci = 10jt - 8jt handover = 2jt; Disimpan Owner = 8jt handover - 1.5jt gaji = 6.5jt
        $this->assertEquals(8500000.0, (float) $balancesBySlug['cash']['balance']);
        $this->assertEquals(2000000.0, (float) $balancesBySlug['cash']['drawer_balance']);
        $this->assertEquals(6500000.0, (float) $balancesBySlug['cash']['owner_held_balance']);
        $this->assertEquals(8000000.0, (float) $balancesBySlug['cash']['handover_to_owner']);

        // Dana: Masuk 2jt - Gaji Dana 500rb = 1.5jt
        $this->assertEquals(1500000.0, (float) $balancesBySlug['dana']['balance']);
        $this->assertEquals(0.0, (float) $balancesBySlug['transfer-bank']['balance']);

        // Rekonsiliasi: Laba Bersih 4jt + HPP Non-Kas 6jt = 10jt (= Cash 8.5jt + Dana 1.5jt)
        $recon = $report['reconciliation'];
        $this->assertTrue($recon['is_balanced']);
        $this->assertEquals(10000000.0, (float) $recon['total_payment_balances']);
        $this->assertEquals(10000000.0, (float) $recon['reconciled_cash_total']);
    }

    public function test_reconciliation_bridge_matches_with_kasbon_stock_purchase_deposit_and_non_opex(): void
    {
        Auth::login($this->admin);
        app(BranchContext::class)->setConsolidated();

        $cogsCategory = ExpenseCategory::create([
            'business_id'   => $this->business->id,
            'name'          => 'Refill Es Batu',
            'type'          => 'Operasional',
            'category_type' => 'HPP',
            'is_cogs'       => 1,
            'is_active'     => 1,
        ]);

        $piutangCategory = ExpenseCategory::create([
            'business_id'   => $this->business->id,
            'name'          => 'Kasbon Karyawan',
            'type'          => 'Operasional',
            'category_type' => 'Piutang Karyawan',
            'is_cogs'       => 0,
            'is_active'     => 1,
        ]);

        // 1. Nota Kasbon Bulan Ini Belum Lunas: Rp 1.000.000 (50 ball, HPP Rp 500.000)
        $txKasbon = Transaction::withoutGlobalScopes()->create([
            'business_id'      => $this->business->id,
            'branch_id'        => $this->branch->id,
            'type'             => 'sale',
            'customer_id'      => $this->customer->id,
            'total_amount'     => 1000000,
            'payment_method'   => 'kasbon',
            'payment_status'   => 'pending',
            'status'           => 'completed',
            'transaction_date' => Carbon::parse('2026-11-10 09:00:00'),
            'created_by'       => $this->cashier->id,
        ]);
        $txKasbon->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 50,
            'cost_price'  => 10000,
            'unit_price'  => 20000,
            'total_price' => 1000000,
        ]);

        // 2. Pelunasan Kasbon dari Nota Bulan Oktober via Transfer Bank: Rp 600.000
        $txOct = Transaction::withoutGlobalScopes()->create([
            'business_id'      => $this->business->id,
            'branch_id'        => $this->branch->id,
            'type'             => 'sale',
            'customer_id'      => $this->customer->id,
            'total_amount'     => 600000,
            'payment_method'   => 'transfer-bank',
            'payment_status'   => 'paid',
            'status'           => 'completed',
            'transaction_date' => Carbon::parse('2026-10-25 14:00:00'),
            'created_by'       => $this->cashier->id,
        ]);
        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'debt_settlement',
            'reference_type' => 'transaction',
            'reference_id'   => (string) $txOct->id,
            'category_id'    => $this->opexCategory->id,
            'amount'         => 600000,
            'payment_method' => 'transfer-bank',
            'funding_source' => 'owner',
            'affects_drawer' => 0,
            'description'    => 'Pelunasan Nota Oktober',
            'date'           => '2026-11-12',
            'created_by'     => $this->cashier->id,
        ]);

        // 3. Top-up Deposit Pelanggan Rp 400.000 via Cash, lalu dipakai belanja Rp 300.000 (sisa tagihan Rp 100.000 Cash)
        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'customer_deposit',
            'reference_type' => 'customer_deposit',
            'category_id'    => $this->opexCategory->id,
            'amount'         => 400000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Topup Deposit Pelanggan',
            'date'           => '2026-11-13',
            'created_by'     => $this->cashier->id,
        ]);

        $txDep = Transaction::withoutGlobalScopes()->create([
            'business_id'        => $this->business->id,
            'branch_id'          => $this->branch->id,
            'type'               => 'sale',
            'customer_id'        => $this->customer->id,
            'total_amount'       => 400000,
            'deposit_used'       => 300000,
            'net_payable_amount' => 100000,
            'payment_method'     => 'cash',
            'payment_status'     => 'paid',
            'status'             => 'completed',
            'transaction_date'   => Carbon::parse('2026-11-14 15:00:00'),
            'created_by'         => $this->cashier->id,
        ]);
        $txDep->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 20,
            'cost_price'  => 10000,
            'unit_price'  => 20000,
            'total_price' => 400000,
        ]);
        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'sale_direct',
            'reference_type' => 'transaction',
            'reference_id'   => (string) $txDep->id,
            'category_id'    => $this->opexCategory->id,
            'amount'         => 100000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Sisa bayar tunai nota potong deposit',
            'date'           => '2026-11-14',
            'created_by'     => $this->cashier->id,
        ]);

        // 4. Belanja Stok Riil Rp 800.000 & Kasbon Karyawan Rp 150.000 via Cash
        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'expense',
            'flow_type'      => 'stock_purchase',
            'category_id'    => $cogsCategory->id,
            'is_cogs'        => 1,
            'amount'         => 800000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Belanja stok es',
            'date'           => '2026-11-16',
            'created_by'     => $this->cashier->id,
        ]);

        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'expense',
            'flow_type'      => 'expense',
            'category_id'    => $piutangCategory->id,
            'is_cogs'        => 0,
            'amount'         => 150000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Kasbon karyawan',
            'date'           => '2026-11-17',
            'created_by'     => $this->cashier->id,
        ]);

        $report = app(FinancialService::class)->getFinancialReport([
            'start_date' => '2026-11-01',
            'end_date'   => '2026-11-30',
        ]);

        $sumBalances = collect($report['balances'])->sum('balance');
        $recon = $report['reconciliation'];

        $this->assertTrue($recon['is_balanced']);
        $this->assertEquals($sumBalances, $recon['total_payment_balances']);
        $this->assertEquals($sumBalances, $recon['reconciled_cash_total']);
        $this->assertEquals(1000000.0, (float) $recon['uncollected_period_sales']);
        $this->assertEquals(300000.0, (float) $recon['deposit_used_on_sales']);
        $this->assertEquals(600000.0, (float) $recon['prior_or_cross_branch_settlement']);
        $this->assertEquals(400000.0, (float) $recon['customer_deposit_net']);
        $this->assertEquals(800000.0, (float) $recon['stock_purchase_cash_out']);
        $this->assertEquals(150000.0, (float) $recon['non_operating_expense_out']);
    }

    public function test_overcollected_and_uncollected_period_sales_are_separated_in_reconciliation(): void
    {
        Auth::login($this->admin);
        app(BranchContext::class)->setConsolidated();

        // 1. Nota Kasbon belum lunas Rp 100.000
        $txUnpaid = Transaction::withoutGlobalScopes()->create([
            'business_id'        => $this->business->id,
            'branch_id'          => $this->branch->id,
            'type'               => 'sale',
            'customer_id'        => $this->customer->id,
            'total_amount'       => 100000,
            'net_payable_amount' => 100000,
            'payment_method'     => 'kasbon',
            'payment_status'     => 'pending',
            'status'             => 'completed',
            'transaction_date'   => Carbon::parse('2026-11-10 09:00:00'),
            'created_by'         => $this->cashier->id,
        ]);
        $txUnpaid->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 5,
            'cost_price'  => 10000,
            'unit_price'  => 20000,
            'total_price' => 100000,
        ]);

        // 2. Nota Rp 40.000 yang tercatat CashFlow income ganda (Rp 40.000 x 2 = Rp 80.000 -> overcollected Rp 40.000)
        $txDup = Transaction::withoutGlobalScopes()->create([
            'business_id'        => $this->business->id,
            'branch_id'          => $this->branch->id,
            'type'               => 'sale',
            'customer_id'        => $this->customer->id,
            'total_amount'       => 40000,
            'net_payable_amount' => 40000,
            'payment_method'     => 'cash',
            'payment_status'     => 'paid',
            'status'             => 'completed',
            'transaction_date'   => Carbon::parse('2026-11-12 10:00:00'),
            'created_by'         => $this->cashier->id,
        ]);
        $txDup->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 2,
            'cost_price'  => 10000,
            'unit_price'  => 20000,
            'total_price' => 40000,
        ]);
        for ($i = 0; $i < 2; $i++) {
            CashFlow::withoutGlobalScopes()->create([
                'business_id'    => $this->business->id,
                'branch_id'      => $this->branch->id,
                'type'           => 'income',
                'flow_type'      => 'debt_settlement',
                'reference_type' => 'transaction',
                'reference_id'   => (string) $txDup->id,
                'category_id'    => $this->opexCategory->id,
                'amount'         => 40000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => 1,
                'description'    => 'Pelunasan duplikat #' . $txDup->id,
                'date'           => '2026-11-12',
                'created_by'     => $this->cashier->id,
            ]);
        }

        $report = app(FinancialService::class)->getFinancialReport([
            'start_date' => '2026-11-01',
            'end_date'   => '2026-11-30',
        ]);

        $recon = $report['reconciliation'];
        $this->assertTrue($recon['is_balanced']);
        $this->assertEquals(100000.0, (float) $recon['uncollected_period_sales']);
        $this->assertEquals(40000.0, (float) $recon['overcollected_period_sales']);
        $this->assertEquals(80000.0, (float) $recon['total_payment_balances']);
        $this->assertEquals(80000.0, (float) $recon['reconciled_cash_total']);
    }

    public function test_mark_as_paid_and_bulk_mark_as_paid_prevent_duplicate_settlement_cashflow(): void
    {
        $txSingle = Transaction::withoutGlobalScopes()->create([
            'business_id'        => $this->business->id,
            'branch_id'          => $this->branch->id,
            'type'               => 'sale',
            'customer_id'        => $this->customer->id,
            'total_amount'       => 60000,
            'net_payable_amount' => 60000,
            'payment_method'     => 'kasbon',
            'payment_status'     => 'pending',
            'status'             => 'completed',
            'transaction_date'   => now(),
            'created_by'         => $this->cashier->id,
        ]);

        $txBulk = Transaction::withoutGlobalScopes()->create([
            'business_id'        => $this->business->id,
            'branch_id'          => $this->branch->id,
            'type'               => 'sale',
            'customer_id'        => $this->customer->id,
            'total_amount'       => 40000,
            'net_payable_amount' => 40000,
            'payment_method'     => 'kasbon',
            'payment_status'     => 'pending',
            'status'             => 'completed',
            'transaction_date'   => now(),
            'created_by'         => $this->cashier->id,
        ]);

        // 1. Panggil markAsPaid dua kali berturut-turut untuk nota yang sama
        $this->actingAs($this->cashier)
            ->put(route('kasir.transactions.markAsPaid', $txSingle), ['payment_method' => 'cash'])
            ->assertSessionHas('success');

        $this->actingAs($this->cashier)
            ->put(route('kasir.transactions.markAsPaid', $txSingle), ['payment_method' => 'cash'])
            ->assertSessionHas('error');

        $this->assertEquals(
            1,
            CashFlow::withoutGlobalScopes()
                ->where('reference_id', (string) $txSingle->id)
                ->where('type', 'income')
                ->count()
        );

        // 2. Panggil bulkMarkAsPaid dua kali berturut-turut untuk nota yang sama
        $this->actingAs($this->cashier)
            ->post(route('kasir.transactions.bulkMarkAsPaid'), [
                'transaction_ids' => [$txBulk->id],
                'payment_method'  => 'cash',
            ])
            ->assertSessionHas('success');

        $this->actingAs($this->cashier)
            ->post(route('kasir.transactions.bulkMarkAsPaid'), [
                'transaction_ids' => [$txBulk->id],
                'payment_method'  => 'cash',
            ])
            ->assertSessionHas('error');

        $this->assertEquals(
            1,
            CashFlow::withoutGlobalScopes()
                ->where('reference_id', (string) $txBulk->id)
                ->where('type', 'income')
                ->count()
        );
    }

    public function test_update_transaction_recalculates_net_payable_and_syncs_sale_direct_cashflow(): void
    {
        Auth::login($this->cashier);
        app(BranchContext::class)->setBranchId($this->branch->id);

        $tx = Transaction::withoutGlobalScopes()->create([
            'business_id'        => $this->business->id,
            'branch_id'          => $this->branch->id,
            'type'               => 'sale',
            'customer_id'        => $this->customer->id,
            'total_amount'       => 40000,
            'deposit_used'       => 0,
            'net_payable_amount' => 40000,
            'payment_method'     => 'cash',
            'payment_status'     => 'paid',
            'status'             => 'completed',
            'transaction_date'   => Carbon::parse('2026-11-29 10:00:00'),
            'created_by'         => $this->cashier->id,
        ]);
        $tx->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 2,
            'cost_price'  => 10000,
            'unit_price'  => 20000,
            'total_price' => 40000,
        ]);

        // Edit nota dari Rp 40.000 menjadi Rp 20.000 (1 ball)
        $updated = app(\App\Services\Kasir\TransactionService::class)->updateTransaction($tx, [
            'total_amount'   => 20000,
            'customer_id'    => $this->customer->id,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
            'items'          => [
                [
                    'product_id'  => $this->product->id,
                    'quantity'    => 1,
                    'unit_price'  => 20000,
                    'total_price' => 20000,
                ],
            ],
        ]);

        $this->assertEquals(20000.0, (float) $updated->total_amount);
        $this->assertEquals(20000.0, (float) $updated->net_payable_amount);
        $this->assertEquals(20000.0, (float) $updated->effective_payable_amount);

        $cf = CashFlow::withoutGlobalScopes()
            ->where('business_id', $this->business->id)
            ->where('reference_id', (string) $tx->id)
            ->where('type', 'income')
            ->get();

        $this->assertCount(1, $cf);
        $this->assertEquals('sale_direct', $cf->first()->flow_type);
        $this->assertEquals(20000.0, (float) $cf->first()->amount);
    }

    public function test_fix_finance_anomalies_command_dry_run_and_apply(): void
    {
        Auth::login($this->admin);
        app(BranchContext::class)->setConsolidated();

        // A. Kategori salah klasifikasi: Listrik & Kasbon
        $listrikCat = ExpenseCategory::create([
            'business_id'   => $this->business->id,
            'name'          => 'Listrik',
            'type'          => 'Operasional',
            'category_type' => 'Operasional',
            'is_cogs'       => 1,
            'is_active'     => 1,
        ]);
        $listrikCf = CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'expense',
            'flow_type'      => 'stock_purchase',
            'category_id'    => $listrikCat->id,
            'is_cogs'        => 1,
            'amount'         => 400000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Token listrik',
            'date'           => '2026-11-18',
            'created_by'     => $this->cashier->id,
        ]);

        // B. Nota duplikat 2x debt_settlement (15.000 x 2)
        $this->customer->update(['total_purchases' => 100000]);
        $txDup = Transaction::withoutGlobalScopes()->create([
            'business_id'        => $this->business->id,
            'branch_id'          => $this->branch->id,
            'type'               => 'sale',
            'customer_id'        => $this->customer->id,
            'total_amount'       => 15000,
            'net_payable_amount' => 15000,
            'payment_method'     => 'cash',
            'payment_status'     => 'paid',
            'status'             => 'completed',
            'transaction_date'   => Carbon::parse('2026-11-08 09:00:00'),
            'created_by'         => $this->cashier->id,
        ]);
        $txDup->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 1,
            'cost_price'  => 10000,
            'unit_price'  => 15000,
            'total_price' => 15000,
        ]);
        for ($i = 0; $i < 2; $i++) {
            CashFlow::withoutGlobalScopes()->create([
                'business_id'    => $this->business->id,
                'branch_id'      => $this->branch->id,
                'type'           => 'income',
                'flow_type'      => 'debt_settlement',
                'reference_type' => 'transaction',
                'reference_id'   => (string) $txDup->id,
                'category_id'    => $this->opexCategory->id,
                'amount'         => 15000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => 1,
                'description'    => 'Pelunasan Bulk #' . $txDup->id,
                'date'           => '2026-11-08',
                'created_by'     => $this->cashier->id,
            ]);
        }

        // C. Kasus seperti Nota #23901: total_amount 10.000, net_payable basi 40.000, 1 flow 'expense' 10.000 + 1 flow 'debt_settlement' 40.000
        $txEdit = Transaction::withoutGlobalScopes()->create([
            'business_id'        => $this->business->id,
            'branch_id'          => $this->branch->id,
            'type'               => 'sale',
            'customer_id'        => $this->customer->id,
            'total_amount'       => 10000,
            'net_payable_amount' => 40000,
            'payment_method'     => 'cash',
            'payment_status'     => 'paid',
            'status'             => 'completed',
            'transaction_date'   => Carbon::parse('2026-11-29 09:00:00'),
            'created_by'         => $this->cashier->id,
        ]);
        $txEdit->details()->create([
            'product_id'  => $this->product->id,
            'quantity'    => 1,
            'cost_price'  => 5000,
            'unit_price'  => 10000,
            'total_price' => 10000,
        ]);
        $badExpenseFlow = CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'expense',
            'reference_type' => 'transaction',
            'reference_id'   => (string) $txEdit->id,
            'category_id'    => $this->opexCategory->id,
            'amount'         => 10000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Pendapatan penjualan #' . $txEdit->id,
            'date'           => '2026-11-30',
            'created_by'     => $this->cashier->id,
        ]);
        $settlementFlow = CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'debt_settlement',
            'reference_type' => 'transaction',
            'reference_id'   => (string) $txEdit->id,
            'category_id'    => $this->opexCategory->id,
            'amount'         => 40000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Pelunasan #' . $txEdit->id,
            'date'           => '2026-11-30',
            'created_by'     => $this->cashier->id,
        ]);

        // 1. Jalankan DRY-RUN: pastikan data belum berubah
        $this->artisan('finance:fix-anomalies', [
            '--business-id' => $this->business->id,
            '--from'        => '2026-11-01',
            '--to'          => '2026-11-30',
        ])->assertExitCode(0);

        $this->assertEquals(40000.0, (float) $txEdit->fresh()->net_payable_amount);
        $this->assertEquals(2, CashFlow::withoutGlobalScopes()->where('reference_id', (string) $txDup->id)->count());
        $this->assertEquals(1, (int) $listrikCat->fresh()->is_cogs);

        // 2. Jalankan --apply: seluruh anomali bersih tuntas
        $this->artisan('finance:fix-anomalies', [
            '--business-id' => $this->business->id,
            '--from'        => '2026-11-01',
            '--to'          => '2026-11-30',
            '--apply'       => true,
        ])->assertExitCode(0);

        $this->assertEquals(10000.0, (float) $txEdit->fresh()->net_payable_amount);
        $this->assertNull(CashFlow::withoutGlobalScopes()->find($badExpenseFlow->id));
        $this->assertEquals(10000.0, (float) $settlementFlow->fresh()->amount);

        $this->assertEquals(1, CashFlow::withoutGlobalScopes()->where('reference_id', (string) $txDup->id)->count());
        $this->assertEquals(75000.0, (float) $this->customer->fresh()->total_purchases); // 100k - 15k (txDup) - 10k (badExpenseFlow)

        $this->assertEquals(0, (int) $listrikCat->fresh()->is_cogs);
        $this->assertEquals('Operasional', $listrikCat->fresh()->category_type);
        $this->assertEquals('expense', $listrikCf->fresh()->flow_type);
        $this->assertEquals(0, (int) $listrikCf->fresh()->is_cogs);

        $report = app(FinancialService::class)->getFinancialReport([
            'start_date' => '2026-11-01',
            'end_date'   => '2026-11-30',
        ]);
        $this->assertEquals(0.0, (float) $report['reconciliation']['overcollected_period_sales']);
        $this->assertEquals(400000.0, (float) $report['total_expense']);
        $this->assertTrue($report['reconciliation']['is_balanced']);
    }

    public function test_export_service_builds_summaries_without_loading_all_rows_unless_requested(): void
    {
        Auth::login($this->admin);
        app(BranchContext::class)->setConsolidated($this->business->id);

        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'sale_direct',
            'category_id'    => $this->opexCategory->id,
            'amount'         => 150000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Penjualan Es Kristal Harian',
            'date'           => '2026-11-10',
            'created_by'     => $this->cashier->id,
        ]);

        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'expense',
            'flow_type'      => 'expense',
            'category_id'    => $this->opexCategory->id,
            'amount'         => 45000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Bensin Operasional',
            'date'           => '2026-11-10',
            'created_by'     => $this->admin->id,
        ]);

        $filters = ['start_date' => '2026-11-01', 'end_date' => '2026-11-30'];
        $service = app(FinancialService::class);

        $pdfData = $service->getFinancialReportForExport($filters, false);
        $this->assertEquals(2, $pdfData['cash_flows_count']);
        $this->assertCount(0, $pdfData['cash_flows']);
        $this->assertNotEmpty($pdfData['category_summary']);
        $labels = collect($pdfData['category_summary'])->pluck('flow_label')->all();
        $this->assertContains('Penjualan Langsung', $labels);
        $this->assertContains('Beban Operasional', $labels);
        $this->assertCount(1, $pdfData['daily_summary']);
        $this->assertEquals(150000.0, (float) $pdfData['daily_summary'][0]['income']);
        $this->assertEquals(45000.0, (float) $pdfData['daily_summary'][0]['real_expense']);

        $excelData = $service->getFinancialReportForExport($filters, true);
        $this->assertCount(2, $excelData['cash_flows']);
    }

    public function test_financial_report_pdf_and_excel_export_routes_return_valid_downloads(): void
    {
        CashFlow::withoutGlobalScopes()->create([
            'business_id'    => $this->business->id,
            'branch_id'      => $this->branch->id,
            'type'           => 'income',
            'flow_type'      => 'sale_direct',
            'category_id'    => $this->opexCategory->id,
            'amount'         => 100000,
            'payment_method' => 'cash',
            'funding_source' => 'drawer',
            'affects_drawer' => 1,
            'description'    => 'Penjualan Test Export',
            'date'           => '2026-11-15',
            'created_by'     => $this->cashier->id,
        ]);

        $pdfResponse = $this->actingAs($this->admin)->get(route('admin.reports.financial.export.pdf', [
            'start_date' => '2026-11-01',
            'end_date'   => '2026-11-30',
        ]));
        $pdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $pdfResponse->headers->get('content-type'));

        $excelResponse = $this->actingAs($this->admin)->get(route('admin.reports.financial.export.excel', [
            'start_date' => '2026-11-01',
            'end_date'   => '2026-11-30',
        ]));
        $excelResponse->assertOk();
        $this->assertStringContainsString(
            'spreadsheetml',
            (string) $excelResponse->headers->get('content-type')
        );
    }
}
