<?php

namespace Tests\Feature\Admin;

use App\Models\Branch;
use App\Models\Business;
use App\Models\CashFlow;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Transaction;
use App\Models\TransactionEditLog;
use App\Models\User;
use App\Support\BranchContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProofAuditLaneTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Branch $branch;
    protected User $admin;
    protected Customer $customer;
    protected ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Admin Audit',
            'email' => 'admin-audit@test.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'Bisnis Audit Kaizen',
            'owner_id' => $this->admin->id,
        ]);

        $this->branch = Branch::create([
            'business_id' => $this->business->id,
            'code' => 'PST',
            'name' => 'Cabang Pusat',
            'is_main' => true,
            'is_active' => true,
        ]);

        $this->admin->update([
            'business_id' => $this->business->id,
            'branch_id' => $this->branch->id,
        ]);

        app(BranchContext::class)->runUnscoped(function () {
            $this->customer = Customer::create([
                'business_id' => $this->business->id,
                'name' => 'Pelanggan Audit',
                'phone' => '081200001111',
                'status' => 'active',
            ]);

            $this->category = ExpenseCategory::create([
                'business_id' => $this->business->id,
                'name' => 'Operasional',
                'type' => 'Operasional',
                'category_type' => 'Operasional',
                'is_cogs' => false,
                'is_active' => true,
            ]);
        });
    }

    public function test_proof_audit_separates_red_lane_and_green_lane(): void
    {
        $today = now()->toDateString();

        app(BranchContext::class)->runUnscoped(function () use ($today) {
            // Expense Jalur Hijau: ada nota + < 300rb
            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branch->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->category->id,
                'amount' => 120000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => true,
                'description' => 'Expense Hijau Aman',
                'receipt_image' => 'receipts/ok.jpg',
                'date' => $today,
                'created_by' => $this->admin->id,
            ]);

            // Expense Jalur Merah: ada nota tapi >= 300rb
            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branch->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->category->id,
                'amount' => 450000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => true,
                'description' => 'Expense Merah Besar',
                'receipt_image' => 'receipts/besar.jpg',
                'date' => $today,
                'created_by' => $this->admin->id,
            ]);

            // Expense Jalur Merah: tanpa nota
            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branch->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->category->id,
                'amount' => 45000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => true,
                'description' => 'Expense Merah Tanpa Nota',
                'receipt_image' => null,
                'date' => $today,
                'created_by' => $this->admin->id,
            ]);

            // Payment Jalur Hijau: ada bukti + tidak pernah diedit
            Transaction::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branch->id,
                'type' => 'sale',
                'customer_id' => $this->customer->id,
                'total_amount' => 180000,
                'payment_method' => 'transfer-bank',
                'payment_status' => 'paid',
                'status' => 'completed',
                'payment_proof' => 'proofs/hijau.jpg',
                'notes' => 'Transfer Hijau Aman',
                'transaction_date' => now(),
                'created_by' => $this->admin->id,
            ]);

            // Payment Jalur Merah: tanpa bukti WA
            Transaction::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branch->id,
                'type' => 'sale',
                'customer_id' => $this->customer->id,
                'total_amount' => 210000,
                'payment_method' => 'qris',
                'payment_status' => 'paid',
                'status' => 'completed',
                'payment_proof' => null,
                'notes' => 'Transfer Merah Tanpa Bukti',
                'transaction_date' => now(),
                'created_by' => $this->admin->id,
            ]);

            // Payment Jalur Merah: ada bukti tapi pernah diedit
            $editedTx = Transaction::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branch->id,
                'type' => 'sale',
                'customer_id' => $this->customer->id,
                'total_amount' => 300000,
                'payment_method' => 'transfer-bank',
                'payment_status' => 'paid',
                'status' => 'completed',
                'payment_proof' => 'proofs/edited.jpg',
                'notes' => 'Transfer Merah Diedit',
                'transaction_date' => now(),
                'created_by' => $this->admin->id,
            ]);

            TransactionEditLog::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branch->id,
                'transaction_id' => $editedTx->id,
                'edited_by' => $this->admin->id,
                'editor_role' => 'admin',
                'edit_reason' => 'Koreksi harga',
                'before_total' => 320000,
                'after_total' => 300000,
                'amount_diff' => -20000,
            ]);
        });

        // Jalur Merah: hanya item merah yang tampil
        $redResponse = $this->actingAs($this->admin)
            ->get(route('admin.proof-audit.index', ['quick_date' => 'today', 'lane' => 'red']));

        $redResponse->assertOk();
        $redResponse->assertViewHas('totalRedLaneCount', 4);
        $redResponse->assertViewHas('totalGreenLaneCount', 2);
        $redResponse->assertSee('Expense Merah Besar');
        $redResponse->assertSee('Expense Merah Tanpa Nota');
        $redResponse->assertDontSee('Expense Hijau Aman');
        $redResponse->assertSee('Transfer Merah Tanpa Bukti');
        $redResponse->assertSee('Transfer Merah Diedit');
        $redResponse->assertDontSee('Transfer Hijau Aman');

        // Jalur Hijau: hanya item hijau yang tampil (mode detailed juga berfungsi)
        $greenResponse = $this->actingAs($this->admin)
            ->get(route('admin.proof-audit.index', ['quick_date' => 'today', 'lane' => 'green', 'view_mode' => 'detailed']));

        $greenResponse->assertOk();
        $greenResponse->assertSee('Expense Hijau Aman');
        $greenResponse->assertDontSee('Expense Merah Besar');
        $greenResponse->assertSee('Transfer Hijau Aman');
        $greenResponse->assertDontSee('Transfer Merah Diedit');
    }
}
