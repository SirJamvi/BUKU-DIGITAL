<?php

namespace App\Services\Kasir;

use App\Models\Transaction;
use App\Models\Product;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\CashFlow;
use App\Models\Inventory;
use App\Models\StockMovement;
use App\Services\Kasir\PosService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TransactionService
{
    /**
     * Mendapatkan riwayat transaksi berdasarkan ID kasir untuk bisnis saat ini.
     */
    public function getTransactionsByKasir(int $kasirId, int $perPage = 15): LengthAwarePaginator
    {
        return Transaction::where('created_by', $kasirId)
            ->with(['customer', 'branch'])
            ->latest('transaction_date')
            ->paginate($perPage);
    }

    /**
     * Mendapatkan detail lengkap dari sebuah transaksi.
     */
    public function getTransactionDetails(Transaction $transaction): array
    {
        $transaction->load('customer', 'createdBy', 'details.product', 'branch');

        return [
            'transaction' => $transaction,
        ];
    }

    /**
     * [UPDATE] Mengambil data yang diperlukan untuk halaman edit transaksi.
     */
    public function getEditTransactionData(Transaction $transaction): array
    {
        // Ambil data produk dan customer
        $products = Product::where('business_id', $transaction->business_id)
            ->where('is_active', true)
            ->get();

        $customers = Customer::where('business_id', $transaction->business_id)
            ->where('status', 'active')
            ->get();

        // [BARU] Ambil Metode Pembayaran dari database
        $paymentMethods = PaymentMethod::where('business_id', $transaction->business_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        return [
            'transaction'    => $transaction->load('details.product'),
            'products'       => $products,
            'customers'      => $customers,
            'paymentMethods' => $paymentMethods, // [BARU] Kirim ke view
        ];
    }

    /**
     * Logika inti untuk memperbarui transaksi dan menyinkronkan CashFlow.
     */
    public function updateTransaction(Transaction $transaction, array $data): Transaction
    {
        return DB::transaction(function () use ($transaction, $data) {
            $transaction = Transaction::withoutGlobalScopes()
                ->with('details')
                ->lockForUpdate()
                ->findOrFail($transaction->id);

            $branchId = $transaction->branch_id;
            $businessId = $transaction->business_id;

            \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
                (int) $businessId,
                $branchId ? (int) $branchId : null,
                $transaction->transaction_date ?? now()
            );

            // Kumpulkan snapshot lama per product_id menurut urutan id detail (FIFO queue)
            $oldSnapshotsByProduct = [];
            foreach ($transaction->details()->orderBy('id')->get() as $oldDetail) {
                $oldSnapshotsByProduct[$oldDetail->product_id][] = (float) ($oldDetail->cost_price ?? 0);
            }

            // 1. Kembalikan stok dari item-item lama ke inventaris cabang transaksi
            foreach ($transaction->details as $oldDetail) {
                if ($oldDetail->product_id) {
                    $oldInv = Inventory::withoutGlobalScope('branch')
                        ->where('business_id', $businessId)
                        ->where('branch_id', $branchId)
                        ->where('product_id', $oldDetail->product_id)
                        ->first();
                    if ($oldInv) {
                        $oldInv->increment('current_stock', $oldDetail->quantity);
                        StockMovement::create([
                            'business_id'    => $businessId,
                            'branch_id'      => $branchId,
                            'product_id'     => $oldDetail->product_id,
                            'type'           => 'adjustment',
                            'quantity'       => $oldDetail->quantity,
                            'unit_cost'      => (float) ($oldDetail->cost_price ?? 0),
                            'reference_type' => Transaction::class,
                            'reference_id'   => (string) $transaction->id,
                            'notes'          => "Koreksi Edit Transaksi #{$transaction->id} (Restorasi Stok)",
                            'created_by'     => Auth::id(),
                        ]);
                    }
                }
            }
            // Hapus detail transaksi yang lama
            $transaction->details()->delete();

            // 2. Proses item baru: kurangi stok & buat detail baru
            foreach ($data['items'] as $item) {
                $product = Product::findOrFail($item['product_id']);

                $inventory = Inventory::withoutGlobalScope('branch')
                    ->where('business_id', $businessId)
                    ->where('branch_id', $branchId)
                    ->where('product_id', $product->id)
                    ->first();

                // Pastikan stok cukup untuk item baru
                if (!$inventory || (float) $inventory->current_stock < (float) $item['quantity']) {
                    throw new \Exception("Stok untuk produk '{$product->name}' di cabang transaksi tidak mencukupi.");
                }

                // Kurangi stok inventaris cabang transaksi
                $inventory->decrement('current_stock', $item['quantity']);

                // Snapshot cost_price:
                // - Produk jasa = 0
                // - Antrian snapshot lama jika ada untuk product_id ini
                // - Item baru memakai HPP cabang transaksi, fallback ke master produk
                if ($product->isService()) {
                    $snapshotCost = 0.0;
                } elseif (!empty($oldSnapshotsByProduct[$product->id])) {
                    $snapshotCost = array_shift($oldSnapshotsByProduct[$product->id]);
                } else {
                    $snapshotCost = (float) ($inventory->cost_price > 0 ? $inventory->cost_price : ($product->cost_price ?? 0));
                }

                $item['cost_price'] = $snapshotCost;
                $transaction->details()->create($item);

                StockMovement::create([
                    'business_id'    => $businessId,
                    'branch_id'      => $branchId,
                    'product_id'     => $product->id,
                    'type'           => 'sale',
                    'quantity'       => $item['quantity'],
                    'unit_cost'      => $snapshotCost,
                    'reference_type' => Transaction::class,
                    'reference_id'   => (string) $transaction->id,
                    'notes'          => "Koreksi Edit Transaksi #{$transaction->id}",
                    'created_by'     => Auth::id(),
                ]);
            }

            // 3. Perbarui data transaksi utama & hitung ulang net_payable_amount
            $paymentMethod = $data['payment_method'];
            $isKasbon = strtolower($paymentMethod) === 'kasbon' || (($data['payment_status'] ?? '') === 'pending');

            $newTotal = round((float) $data['total_amount'], 2);
            $depositUsed = min($newTotal, max(0.0, round((float) ($transaction->deposit_used ?? 0), 2)));
            $netPayable = max(0.0, round($newTotal - $depositUsed, 2));

            $updatePayload = [
                'total_amount'       => $newTotal,
                'deposit_used'       => $depositUsed,
                'net_payable_amount' => $netPayable,
                'customer_id'        => $data['customer_id'] ?? null,
                'payment_method'     => $paymentMethod,
                'payment_status'     => $isKasbon ? 'pending' : ($data['payment_status'] ?? 'paid'),
                'notes'              => $data['notes'] ?? null,
            ];

            $transaction->update($updatePayload);

            // 4. Sinkronisasi Arus Kas (CashFlow) lintas cabang (abaikan mutasi customer_deposit)
            $existingIncomeFlows = CashFlow::withoutGlobalScope('branch')
                ->where('business_id', $businessId)
                ->where('type', 'income')
                ->where(function ($q) use ($transaction) {
                    $q->where('reference_id', (string) $transaction->id)
                      ->orWhere('reference_id', 'TX-' . $transaction->id);
                })
                ->where(function ($q) {
                    $q->whereNull('flow_type')
                      ->orWhere('flow_type', '!=', 'customer_deposit');
                })
                ->orderBy('id')
                ->get();

            if ($transaction->payment_status === 'pending' || $netPayable <= 0) {
                if ($existingIncomeFlows->isNotEmpty()) {
                    CashFlow::withoutGlobalScope('branch')
                        ->whereIn('id', $existingIncomeFlows->pluck('id')->all())
                        ->delete();
                }
            } else {
                $isCash = strtolower($transaction->payment_method ?? '') === 'cash';
                $primaryFlow = $existingIncomeFlows->first();

                if ($primaryFlow) {
                    $flowUpdate = [
                        'amount'         => $netPayable,
                        'payment_method' => $transaction->payment_method,
                        'funding_source' => $isCash ? 'drawer' : 'owner',
                        'affects_drawer' => $isCash ? 1 : 0,
                    ];

                    if (empty($primaryFlow->flow_type) || $primaryFlow->flow_type === 'expense') {
                        $flowUpdate['flow_type'] = 'sale_direct';
                    }

                    $primaryFlow->update($flowUpdate);

                    // Bersihkan duplikat jika ada lebih dari 1 baris CashFlow income untuk transaksi ini
                    if ($existingIncomeFlows->count() > 1) {
                        CashFlow::withoutGlobalScope('branch')
                            ->whereIn('id', $existingIncomeFlows->slice(1)->pluck('id')->all())
                            ->delete();
                    }
                } else {
                    $incomeCat = \App\Models\ExpenseCategory::where('business_id', $businessId)
                        ->where('type', 'income')
                        ->first();
                    $categoryId = $incomeCat ? $incomeCat->id : 1;

                    CashFlow::create([
                        'business_id'    => $transaction->business_id,
                        'branch_id'      => $transaction->branch_id,
                        'type'           => 'income',
                        'flow_type'      => 'sale_direct',
                        'reference_type' => 'transaction',
                        'category_id'    => $categoryId,
                        'payment_method' => $transaction->payment_method,
                        'funding_source' => $isCash ? 'drawer' : 'owner',
                        'affects_drawer' => $isCash ? 1 : 0,
                        'amount'         => $netPayable,
                        'description'    => 'Pendapatan dari penjualan #' . $transaction->id,
                        'date'           => $transaction->transaction_date ?? now(),
                        'reference_id'   => $transaction->id,
                        'created_by'     => Auth::id() ?? $transaction->created_by,
                    ]);
                }
            }

            return $transaction;
        });
    }
}