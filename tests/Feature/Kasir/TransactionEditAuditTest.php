<?php

namespace Tests\Feature\Kasir;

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
use App\Models\TransactionEditLog;
use App\Models\User;
use App\Models\UserActivityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionEditAuditTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Branch $branch;
    protected User $admin;
    protected User $kasir;
    protected User $otherKasir;
    protected Customer $customer;
    protected Product $productKg;
    protected Product $productSmall;
    protected ExpenseCategory $incomeCategory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name'      => 'Admin Owner',
            'email'     => 'admin-edit@test.com',
            'password'  => bcrypt('password'),
            'role'      => 'admin',
            'is_active' => true,
        ]);

        $this->business = Business::create([
            'name'     => 'Adin Crystal Edit Audit Test',
            'owner_id' => $this->admin->id,
        ]);
        $this->admin->update(['business_id' => $this->business->id]);

        $this->branch = Branch::create([
            'business_id' => $this->business->id,
            'name'        => 'Cabang Pusat',
            'code'        => 'CB-01',
            'is_main'     => true,
            'is_active'   => true,
            'manager_id'  => $this->admin->id,
        ]);
        $this->admin->update(['branch_id' => $this->branch->id]);

        $this->kasir = User::create([
            'business_id' => $this->business->id,
            'branch_id'   => $this->branch->id,
            'name'        => 'Kasir Utama',
            'email'       => 'kasir-edit@test.com',
            'password'    => bcrypt('password'),
            'role'        => 'kasir',
            'is_active'   => true,
        ]);
        $this->kasir->syncBranches([$this->branch->id], $this->branch->id);

        $this->otherKasir = User::create([
            'business_id' => $this->business->id,
            'branch_id'   => $this->branch->id,
            'name'        => 'Kasir Lain',
            'email'       => 'kasir-lain@test.com',
            'password'    => bcrypt('password'),
            'role'        => 'kasir',
            'is_active'   => true,
        ]);
        $this->otherKasir->syncBranches([$this->branch->id], $this->branch->id);

        $this->customer = Customer::create([
            'business_id'     => $this->business->id,
            'name'            => 'Toko Sumber Segar',
            'phone'           => '081234567890',
            'join_date'       => now()->toDateString(),
            'deposit_balance' => 0,
            'total_purchases' => 0,
            'status'          => 'active',
            'created_by'      => $this->admin->id,
        ]);

        $this->incomeCategory = ExpenseCategory::create([
            'business_id'   => $this->business->id,
            'name'          => 'Pendapatan Penjualan',
            'type'          => 'income',
            'category_type' => 'Operasional',
            'is_cogs'       => 0,
            'is_active'     => 1,
        ]);

        PaymentMethod::create([
            'business_id' => $this->business->id,
            'name'        => 'Cash',
            'slug'        => 'cash',
            'is_active'   => true,
        ]);

        PaymentMethod::create([
            'business_id' => $this->business->id,
            'name'        => 'Transfer Bank',
            'slug'        => 'transfer-bank',
            'is_active'   => true,
        ]);

        $prodCat = ProductCategory::create([
            'business_id' => $this->business->id,
            'name'        => 'Es Kristal',
            'is_active'   => true,
            'created_by'  => $this->admin->id,
        ]);

        $this->productKg = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $prodCat->id,
            'sku'         => 'ES-KG-01',
            'name'        => 'Es Kristal',
            'cost_price'  => 500,
            'base_price'  => 1000,
            'unit'        => 'kg',
            'is_active'   => true,
            'created_by'  => $this->admin->id,
        ]);

        $this->productSmall = Product::create([
            'business_id' => $this->business->id,
            'category_id' => $prodCat->id,
            'sku'         => 'ES-10-01',
            'name'        => 'Es Kristal 10kg',
            'cost_price'  => 5000,
            'base_price'  => 10000,
            'unit'        => 'Ball',
            'is_active'   => true,
            'created_by'  => $this->admin->id,
        ]);

        Inventory::updateOrCreate(
            ['business_id' => $this->business->id, 'branch_id' => $this->branch->id, 'product_id' => $this->productKg->id],
            ['current_stock' => 100, 'cost_price' => 500]
        );
        Inventory::updateOrCreate(
            ['business_id' => $this->business->id, 'branch_id' => $this->branch->id, 'product_id' => $this->productSmall->id],
            ['current_stock' => 50, 'cost_price' => 5000]
        );
    }

    protected function createSampleSaleTransaction(array $overrides = []): Transaction
    {
        $qty = $overrides['qty'] ?? 20;
        $total = $qty * (float) $this->productKg->base_price;

        $tx = Transaction::create(array_merge([
            'business_id'               => $this->business->id,
            'branch_id'                 => $this->branch->id,
            'type'                      => 'sale',
            'customer_id'               => $this->customer->id,
            'total_amount'              => $total,
            'deposit_used'              => 0,
            'net_payable_amount'        => $total,
            'payment_method'            => 'cash',
            'initial_payment_method'    => 'cash',
            'settlement_payment_method' => 'cash',
            'settled_at'                => now(),
            'payment_status'            => 'paid',
            'status'                    => 'completed',
            'transaction_date'          => now(),
            'notes'                     => 'Catatan awal nota',
            'created_by'                => $this->kasir->id,
        ], collect($overrides)->except(['qty'])->all()));

        $tx->details()->create([
            'business_id' => $this->business->id,
            'product_id'  => $this->productKg->id,
            'quantity'    => $qty,
            'cost_price'  => 500,
            'unit_price'  => 1000,
            'total_price' => $total,
        ]);

        Inventory::where('business_id', $this->business->id)
            ->where('branch_id', $this->branch->id)
            ->where('product_id', $this->productKg->id)
            ->decrement('current_stock', $qty);

        if ($tx->payment_status === 'paid' && (float) $tx->effective_payable_amount > 0) {
            CashFlow::create([
                'business_id'    => $this->business->id,
                'branch_id'      => $this->branch->id,
                'type'           => 'income',
                'flow_type'      => 'sale_direct',
                'reference_type' => 'transaction',
                'category_id'    => $this->incomeCategory->id,
                'payment_method' => $tx->payment_method,
                'funding_source' => $tx->payment_method === 'cash' ? 'drawer' : 'owner',
                'affects_drawer' => $tx->payment_method === 'cash' ? 1 : 0,
                'amount'         => $tx->effective_payable_amount,
                'description'    => 'Pendapatan dari penjualan #' . $tx->id,
                'date'           => $tx->transaction_date,
                'reference_id'   => $tx->id,
                'created_by'     => $this->kasir->id,
            ]);

            $this->customer->increment('total_purchases', $total);
        }

        return $tx;
    }

    public function test_kasir_can_edit_within_6_minutes_multiple_times_requires_reason_and_logs_before_after(): void
    {
        $tx = $this->createSampleSaleTransaction(['qty' => 20]);

        // 1. Wajib alasan edit
        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->put(route('kasir.transactions.update', $tx->id), [
                'customer_id'    => $this->customer->id,
                'payment_method' => 'cash',
                'items'          => [
                    [
                        'product_id'  => $this->productKg->id,
                        'quantity'    => 10,
                        'unit_price'  => 1000,
                        'total_price' => 10000,
                    ],
                ],
                'edit_reason' => '',
            ])
            ->assertSessionHasErrors('edit_reason');

        // 2. Edit pertama (2 menit setelah input): 20 kg -> 10 kg
        $this->travel(2)->minutes();
        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->put(route('kasir.transactions.update', $tx->id), [
                'customer_id'    => $this->customer->id,
                'payment_method' => 'cash',
                'notes'          => 'Catatan tetap terjaga',
                'items'          => [
                    [
                        'product_id'  => $this->productKg->id,
                        'quantity'    => 10,
                        'unit_price'  => 1000,
                        'total_price' => 10000,
                    ],
                ],
                'edit_reason' => 'Pelanggan mengurangi pesanan dari 20kg ke 10kg',
            ])
            ->assertRedirect();

        $tx->refresh();
        $this->customer->refresh();

        $this->assertEquals(10000.0, (float) $tx->total_amount);
        $this->assertEquals('Catatan tetap terjaga', $tx->notes);
        $this->assertEquals(10000.0, (float) $this->customer->total_purchases);

        $inv = Inventory::where('branch_id', $this->branch->id)->where('product_id', $this->productKg->id)->first();
        $this->assertEquals(90.0, (float) $inv->current_stock);

        $cashFlow = CashFlow::where('reference_id', (string) $tx->id)->where('type', 'income')->first();
        $this->assertEquals(10000.0, (float) $cashFlow->amount);

        $log = TransactionEditLog::where('transaction_id', $tx->id)->first();
        $this->assertNotNull($log);
        $this->assertEquals('kasir', $log->editor_role);
        $this->assertEquals(20000.0, (float) $log->before_total);
        $this->assertEquals(10000.0, (float) $log->after_total);
        $this->assertEquals(-10000.0, (float) $log->amount_diff);
        $this->assertEquals('20 kg', $log->changes_summary[0]['before']);
        $this->assertEquals('10 kg', $log->changes_summary[0]['after']);

        // 3. Edit kedua pada menit ke-5 (masih <= 6 menit dari input pertama) harus diizinkan
        $this->travel(3)->minutes();
        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->put(route('kasir.transactions.update', $tx->id), [
                'customer_id'    => $this->customer->id,
                'payment_method' => 'transfer-bank',
                'items'          => [
                    [
                        'product_id'  => $this->productSmall->id,
                        'quantity'    => 1,
                        'unit_price'  => 10000,
                        'total_price' => 10000,
                    ],
                ],
                'edit_reason' => 'Ganti ke kemasan 10kg dan bayar transfer',
            ])
            ->assertRedirect();

        $this->assertEquals(2, TransactionEditLog::where('transaction_id', $tx->id)->count());
        $this->assertGreaterThanOrEqual(2, UserActivityLog::where('action', 'edit_transaction')->count());
    }

    public function test_kasir_cannot_edit_after_6_minutes_from_first_input(): void
    {
        $tx = $this->createSampleSaleTransaction(['qty' => 20]);

        $this->travel(6)->minutes()->addSeconds(5);

        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->get(route('kasir.transactions.edit', $tx->id))
            ->assertRedirect(route('kasir.transactions.index'))
            ->assertSessionHas('error');

        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->put(route('kasir.transactions.update', $tx->id), [
                'customer_id'    => $this->customer->id,
                'payment_method' => 'cash',
                'items'          => [
                    [
                        'product_id'  => $this->productKg->id,
                        'quantity'    => 5,
                        'unit_price'  => 1000,
                        'total_price' => 5000,
                    ],
                ],
                'edit_reason' => 'Percobaan edit lewat batas 6 menit',
            ])
            ->assertRedirect(route('kasir.transactions.index'))
            ->assertSessionHas('error');

        $tx->refresh();
        $this->assertEquals(20000.0, (float) $tx->total_amount);
        $this->assertEquals(0, TransactionEditLog::where('transaction_id', $tx->id)->count());
    }

    public function test_kasir_blocked_for_void_deposit_delivered_and_other_cashier_transactions(): void
    {
        $voidTx = $this->createSampleSaleTransaction(['status' => 'cancelled', 'voided_at' => now()]);
        $depositTx = $this->createSampleSaleTransaction(['deposit_used' => 5000, 'net_payable_amount' => 15000]);
        $deliveredTx = $this->createSampleSaleTransaction(['order_status' => 'delivered', 'delivery_status' => 'delivered']);
        $otherTx = $this->createSampleSaleTransaction(['created_by' => $this->otherKasir->id]);

        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->get(route('kasir.transactions.edit', $voidTx->id))
            ->assertRedirect(route('kasir.transactions.index'))
            ->assertSessionHas('error');

        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->get(route('kasir.transactions.edit', $depositTx->id))
            ->assertRedirect(route('kasir.transactions.index'))
            ->assertSessionHas('error');

        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->get(route('kasir.transactions.edit', $deliveredTx->id))
            ->assertRedirect(route('kasir.transactions.index'))
            ->assertSessionHas('error');

        $this->actingAs($this->kasir)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->get(route('kasir.transactions.edit', $otherTx->id))
            ->assertStatus(403);
    }

    public function test_admin_can_edit_after_6_minutes_and_logs_appear_on_shift_closings_and_dashboard(): void
    {
        $tx = $this->createSampleSaleTransaction(['qty' => 20]);

        $this->travel(30)->minutes();

        $this->actingAs($this->admin)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->put(route('admin.transactions.update', $tx->id), [
                'customer_id'    => $this->customer->id,
                'payment_method' => 'cash',
                'items'          => [
                    [
                        'product_id'  => $this->productKg->id,
                        'quantity'    => 10,
                        'unit_price'  => 1000,
                        'total_price' => 10000,
                    ],
                ],
                'edit_reason' => 'Koreksi Admin setelah rekonsiliasi',
            ])
            ->assertRedirect(route('admin.transactions.show', $tx->id));

        $log = TransactionEditLog::where('transaction_id', $tx->id)->first();
        $this->assertNotNull($log);
        $this->assertEquals('admin', $log->editor_role);

        $this->actingAs($this->admin)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->get(route('admin.financial.shift-closings.index', ['tab' => 'edit-logs']))
            ->assertStatus(200)
            ->assertSee('20 kg')
            ->assertSee('10 kg')
            ->assertSee('Koreksi Admin setelah rekonsiliasi');

        $this->actingAs($this->admin)
            ->withSession(['active_branch_id' => $this->branch->id])
            ->get(route('admin.dashboard'))
            ->assertStatus(200)
            ->assertSee('Log Edit Transaksi')
            ->assertSee('20 kg')
            ->assertSee('10 kg');
    }
}
