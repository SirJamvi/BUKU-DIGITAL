<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CashFlow;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\BranchContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BusinessIntelligenceKaizenTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Branch $branchA;
    protected Branch $branchB;
    protected User $admin;
    protected ExpenseCategory $bbmCat;
    protected ExpenseCategory $listrikCat;
    protected ExpenseCategory $hppCat;
    protected ExpenseCategory $nonOpCat;
    protected Product $ballProduct;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin BI',
            'email' => 'admin-bi@test.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'Bisnis Es BI',
            'owner_id' => $this->admin->id,
        ]);

        $this->branchA = Branch::create([
            'business_id' => $this->business->id,
            'code' => 'PST',
            'name' => 'Cabang Pusat',
            'is_main' => true,
            'is_active' => true,
        ]);

        $this->branchB = Branch::create([
            'business_id' => $this->business->id,
            'code' => 'SLT',
            'name' => 'Cabang Selatan',
            'is_main' => false,
            'is_active' => true,
        ]);

        $this->admin->update([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
        ]);

        app(BranchContext::class)->runUnscoped(function () {
            $this->bbmCat = ExpenseCategory::create([
                'business_id' => $this->business->id,
                'name' => 'BBM Armada',
                'type' => 'Operasional',
                'category_type' => 'Operasional',
                'is_cogs' => false,
                'is_active' => true,
            ]);

            $this->listrikCat = ExpenseCategory::create([
                'business_id' => $this->business->id,
                'name' => 'Listrik Pabrik',
                'type' => 'Operasional',
                'category_type' => 'Operasional',
                'is_cogs' => false,
                'is_active' => true,
            ]);

            $this->hppCat = ExpenseCategory::create([
                'business_id' => $this->business->id,
                'name' => 'Beli Stok Es',
                'type' => 'Operasional',
                'category_type' => 'Operasional',
                'is_cogs' => true,
                'is_active' => true,
            ]);

            $this->nonOpCat = ExpenseCategory::create([
                'business_id' => $this->business->id,
                'name' => 'Prive Owner',
                'type' => 'Non-usaha',
                'category_type' => 'Non-usaha',
                'is_cogs' => false,
                'is_active' => true,
            ]);

            $this->ballProduct = Product::create([
                'business_id' => $this->business->id,
                'name' => 'Es Ball 20kg',
                'unit' => 'Ball',
                'base_price' => 25000,
                'cost_price' => 12000,
                'is_active' => true,
            ]);
        });
    }

    public function test_bi_displays_pareto_operational_expenses_and_opname_break_unit_analytics(): void
    {
        $today = now()->toDateString();

        app(BranchContext::class)->runUnscoped(function () use ($today) {
            // 1. Beban Operasional valid (harus masuk & terurut descending)
            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->listrikCat->id,
                'is_cogs' => false,
                'amount' => 800000,
                'payment_method' => 'cash',
                'funding_source' => 'owner',
                'affects_drawer' => false,
                'description' => 'Tagihan PLN',
                'date' => $today,
                'created_by' => $this->admin->id,
            ]);

            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchB->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->bbmCat->id,
                'is_cogs' => false,
                'amount' => 200000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => true,
                'description' => 'Solar mobil box',
                'date' => $today,
                'created_by' => $this->admin->id,
            ]);

            // 2. Pengeluaran yang HARUS dikecualikan (HPP, cash_handover, Non-usaha)
            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'expense',
                'flow_type' => 'stock_purchase',
                'category_id' => $this->hppCat->id,
                'is_cogs' => true,
                'amount' => 5000000,
                'payment_method' => 'cash',
                'funding_source' => 'owner',
                'affects_drawer' => false,
                'description' => 'Restock barang dagang',
                'date' => $today,
                'created_by' => $this->admin->id,
            ]);

            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'expense',
                'flow_type' => 'cash_handover',
                'category_id' => $this->bbmCat->id,
                'is_cogs' => false,
                'amount' => 1500000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => true,
                'description' => 'Setoran kasir ke owner',
                'date' => $today,
                'created_by' => $this->admin->id,
            ]);

            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->nonOpCat->id,
                'is_cogs' => false,
                'amount' => 900000,
                'payment_method' => 'cash',
                'funding_source' => 'owner',
                'affects_drawer' => false,
                'description' => 'Penarikan prive',
                'date' => $today,
                'created_by' => $this->admin->id,
            ]);

            // 3. Opname Mismatch & Sesi Opname
            StockMovement::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'product_id' => $this->ballProduct->id,
                'type' => 'adjustment',
                'quantity' => -4,
                'unit_cost' => 12000,
                'notes' => 'Stock Opname: Cair',
                'created_by' => $this->admin->id,
            ]);

            StockMovement::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchB->id,
                'product_id' => $this->ballProduct->id,
                'type' => 'opname',
                'quantity' => 2,
                'unit_cost' => 12000,
                'notes' => 'Selisih lebih',
                'created_by' => $this->admin->id,
            ]);

            DB::table('opname_sessions')->insert([
                [
                    'business_id' => $this->business->id,
                    'created_by' => $this->admin->id,
                    'items_count' => 10,
                    'difference_count' => 2,
                    'total_system' => 100,
                    'total_actual' => 98,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                [
                    'business_id' => $this->business->id,
                    'created_by' => $this->admin->id,
                    'items_count' => 10,
                    'difference_count' => 0,
                    'total_system' => 98,
                    'total_actual' => 98,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
            ]);

            // 4. Pecah Ball (ketiga format catatan)
            StockMovement::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'product_id' => $this->ballProduct->id,
                'type' => 'out',
                'quantity' => 3,
                'notes' => 'Pecah Ball (Bahan Baku)',
                'created_by' => $this->admin->id,
            ]);

            StockMovement::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'product_id' => $this->ballProduct->id,
                'type' => 'out',
                'quantity' => 2,
                'notes' => 'Pecah Ball: Es Ball 20kg | Qty: 2',
                'created_by' => $this->admin->id,
            ]);

            StockMovement::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchB->id,
                'product_id' => $this->ballProduct->id,
                'type' => 'out',
                'quantity' => 5,
                'notes' => 'Pecah ball ke eceran | Dari: Es Ball 20kg',
                'created_by' => $this->admin->id,
            ]);
        });

        $response = $this->actingAs($this->admin)
            ->get(route('admin.bi.index', ['period' => '7d']));

        $response->assertOk();
        $response->assertSee('Expenses Operasional Paling Tinggi');
        $response->assertSee('Akurasi Opname (Mismatch)');
        $response->assertSee('Listrik Pabrik');
        $response->assertSee('BBM Armada');
        $response->assertDontSee('Beli Stok Es');
        $response->assertDontSee('Prive Owner');

        $insights = $response->viewData('insights');
        $opExp = $insights['operational_expenses'];
        $this->assertEquals(1000000.0, $opExp['total_amount']);
        $this->assertSame('Listrik Pabrik', $opExp['categories'][0]['category_name']);
        $this->assertSame(80.0, $opExp['categories'][0]['share_pct']);
        $this->assertSame(100.0, $opExp['categories'][1]['cumulative_pct']);

        $opnameStats = $insights['opname_and_break_unit']['opname'];
        $this->assertSame(2, $opnameStats['total_events']);
        $this->assertSame(6, $opnameStats['total_abs_qty']);
        $this->assertSame(4, $opnameStats['total_minus_qty']);
        $this->assertSame(2, $opnameStats['total_plus_qty']);
        $this->assertEquals(48000.0, $opnameStats['estimated_loss']);
        $this->assertSame(2, $opnameStats['total_sessions']);
        $this->assertSame(1, $opnameStats['sessions_with_mismatch']);
        $this->assertSame(50.0, $opnameStats['mismatch_rate_pct']);

        $breakStats = $insights['opname_and_break_unit']['break_unit'];
        $this->assertSame(3, $breakStats['total_events']);
        $this->assertSame(10, $breakStats['total_ball_broken']);
    }
}
