<?php

namespace Tests\Feature\Admin;

use App\Mail\DailyAnomalyAndonMail;
use App\Models\Branch;
use App\Models\Business;
use App\Models\CashFlow;
use App\Models\CashierShiftClosing;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Transaction;
use App\Models\TransactionEditLog;
use App\Models\User;
use App\Support\BranchContext;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DailyAnomalyAndonTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Branch $branchA;
    protected Branch $branchB;
    protected User $admin;
    protected User $cashier;
    protected Customer $customer;
    protected ExpenseCategory $opexCategory;
    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name' => 'Owner Andon',
            'email' => 'owner-andon@test.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name' => 'Es Kristal Kaizen',
            'owner_id' => $this->admin->id,
        ]);

        $this->admin->update(['business_id' => $this->business->id]);

        $this->branchA = Branch::create([
            'business_id' => $this->business->id,
            'code' => 'PST',
            'name' => 'Cabang Pusat',
            'is_main' => true,
            'is_active' => true,
        ]);

        $this->branchB = Branch::create([
            'business_id' => $this->business->id,
            'code' => 'UTARA',
            'name' => 'Cabang Utara',
            'is_main' => false,
            'is_active' => true,
        ]);

        $this->cashier = User::create([
            'business_id' => $this->business->id,
            'branch_id' => $this->branchA->id,
            'name' => 'Kasir Pagi',
            'email' => 'kasir-andon@test.com',
            'password' => bcrypt('password'),
            'role' => 'kasir',
            'is_active' => true,
        ]);

        app(BranchContext::class)->runUnscoped(function () {
            $this->customer = Customer::create([
                'business_id' => $this->business->id,
                'name' => 'Warung Berkah',
                'phone' => '081234567890',
                'status' => 'active',
            ]);

            $this->opexCategory = ExpenseCategory::create([
                'business_id' => $this->business->id,
                'name' => 'Beli BBM',
                'type' => 'Operasional',
                'category_type' => 'Operasional',
                'is_cogs' => false,
                'is_active' => true,
            ]);

            $this->product = Product::create([
                'business_id' => $this->business->id,
                'name' => 'Es Kristal 10kg',
                'unit' => 'Ball',
                'base_price' => 15000,
                'cost_price' => 8000,
                'is_active' => true,
            ]);
        });
    }

    public function test_clean_day_does_not_send_andon_email(): void
    {
        Mail::fake();

        $targetDate = '2026-12-07';

        app(BranchContext::class)->runUnscoped(function () use ($targetDate) {
            CashierShiftClosing::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'user_id' => $this->cashier->id,
                'date' => $targetDate,
                'shift_code' => 'pagi',
                'opening_cash' => 100000,
                'expected_drawer_cash' => 250000,
                'actual_cash_counted' => 250000,
                'variance' => 0,
                'closed_at' => Carbon::parse($targetDate . ' 21:00:00'),
                'closed_by' => $this->cashier->id,
            ]);

            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->opexCategory->id,
                'amount' => 50000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => true,
                'description' => 'Beli plastik',
                'receipt_image' => 'receipts/plastik.jpg',
                'date' => $targetDate,
                'created_by' => $this->cashier->id,
            ]);

            Transaction::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'sale',
                'customer_id' => $this->customer->id,
                'total_amount' => 150000,
                'payment_method' => 'transfer-bank',
                'payment_status' => 'paid',
                'status' => 'completed',
                'payment_proof' => 'proofs/trf-ok.jpg',
                'transaction_date' => Carbon::parse($targetDate . ' 11:00:00'),
                'created_by' => $this->cashier->id,
            ]);
        });

        $this->artisan('andon:daily-anomaly', [
            '--business_id' => $this->business->id,
            '--date' => $targetDate,
        ])->assertExitCode(0);

        Mail::assertNothingSent();
    }

    public function test_detects_all_anomaly_types_and_sends_andon_email(): void
    {
        Mail::fake();

        $targetDate = '2026-12-07';

        app(BranchContext::class)->runUnscoped(function () use ($targetDate) {
            // 1. Shift variance di Cabang A
            CashierShiftClosing::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'user_id' => $this->cashier->id,
                'date' => $targetDate,
                'shift_code' => 'pagi',
                'opening_cash' => 100000,
                'expected_drawer_cash' => 500000,
                'actual_cash_counted' => 455000,
                'variance' => -45000,
                'closed_at' => Carbon::parse($targetDate . ' 21:00:00'),
                'closed_by' => $this->cashier->id,
            ]);

            // 2. Cabang B punya transaksi cash tapi belum tutup shift
            $cashTx = Transaction::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchB->id,
                'type' => 'sale',
                'customer_id' => $this->customer->id,
                'total_amount' => 90000,
                'payment_method' => 'cash',
                'payment_status' => 'paid',
                'status' => 'completed',
                'transaction_date' => Carbon::parse($targetDate . ' 14:00:00'),
                'created_by' => $this->cashier->id,
            ]);

            // 3. Pengeluaran >= Rp 300.000 & pengeluaran tanpa struk (2 item)
            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->opexCategory->id,
                'amount' => 350000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => true,
                'description' => 'Service genset besar',
                'receipt_image' => 'receipts/genset.jpg',
                'date' => $targetDate,
                'created_by' => $this->cashier->id,
            ]);

            CashFlow::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'expense',
                'flow_type' => 'expense',
                'category_id' => $this->opexCategory->id,
                'amount' => 75000,
                'payment_method' => 'cash',
                'funding_source' => 'drawer',
                'affects_drawer' => true,
                'description' => 'Beli bensin tanpa nota',
                'receipt_image' => null,
                'date' => $targetDate,
                'created_by' => $this->cashier->id,
            ]);

            // 4. Pelunasan non-tunai tanpa bukti WA
            Transaction::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'type' => 'sale',
                'customer_id' => $this->customer->id,
                'total_amount' => 220000,
                'payment_method' => 'qris',
                'payment_status' => 'paid',
                'status' => 'completed',
                'payment_proof' => null,
                'transaction_date' => Carbon::parse($targetDate . ' 15:30:00'),
                'created_by' => $this->cashier->id,
            ]);

            // 5. Log edit transaksi
            $editLog = TransactionEditLog::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchB->id,
                'transaction_id' => $cashTx->id,
                'edited_by' => $this->cashier->id,
                'editor_role' => 'kasir',
                'edit_reason' => 'Salah qty',
                'minutes_since_created' => 12,
                'seconds_since_created' => 720,
                'before_total' => 120000,
                'after_total' => 90000,
                'amount_diff' => -30000,
            ]);
            $editLog->created_at = Carbon::parse($targetDate . ' 14:15:00');
            $editLog->save();

            // 6. Opname mismatch
            $opnameMovement = StockMovement::create([
                'business_id' => $this->business->id,
                'branch_id' => $this->branchA->id,
                'product_id' => $this->product->id,
                'type' => 'adjustment',
                'quantity' => -3,
                'unit_cost' => 8000,
                'notes' => 'Stock Opname: Rusak/meleleh',
                'created_by' => $this->cashier->id,
            ]);
            $opnameMovement->created_at = Carbon::parse($targetDate . ' 20:45:00');
            $opnameMovement->save();
        });

        // Dry-run tidak mengirim email
        $this->artisan('andon:daily-anomaly', [
            '--business_id' => $this->business->id,
            '--date' => $targetDate,
            '--dry-run' => true,
        ])->assertExitCode(0);
        Mail::assertNothingQueued();
        Mail::assertNothingSent();

        // Live run mengirim ke email Admin
        $this->artisan('andon:daily-anomaly', [
            '--business_id' => $this->business->id,
            '--date' => $targetDate,
        ])->assertExitCode(0);

        Mail::assertQueued(DailyAnomalyAndonMail::class, function (DailyAnomalyAndonMail $mail) {
            $summary = $mail->report['summary'] ?? [];
            $rendered = $mail->render();

            return $mail->hasTo($this->admin->email)
                && $summary['shift_variances_count'] === 1
                && $summary['missing_shift_closings_count'] === 1
                && $summary['high_risk_expenses_count'] === 2
                && $summary['unproven_non_cash_count'] === 1
                && $summary['edited_transactions_count'] === 1
                && $summary['opname_mismatches_count'] === 1
                && $summary['total_anomalies'] === 7
                && str_contains($rendered, 'Cabang Utara')
                && str_contains($rendered, 'Es Kristal 10kg');
        });
    }
}
