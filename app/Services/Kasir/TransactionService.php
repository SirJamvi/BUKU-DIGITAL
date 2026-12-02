<?php

namespace App\Services\Kasir;

use App\Models\Transaction;
use App\Models\TransactionEditLog;
use App\Models\Product;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\CashFlow;
use App\Models\Inventory;
use App\Models\StockMovement;
use App\Models\UserActivityLog;
use App\Services\Kasir\PosService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TransactionService
{
    /**
     * Mendapatkan riwayat transaksi berdasarkan ID kasir untuk bisnis saat ini.
     */
    public function getTransactionsByKasir(int $kasirId, int $perPage = 15): LengthAwarePaginator
    {
        $query = Transaction::where('created_by', $kasirId)
            ->with(['customer', 'branch']);

        if (Schema::hasTable('transaction_edit_logs')) {
            $query->withCount('editLogs');
        }

        return $query->latest('transaction_date')->paginate($perPage);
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
     * Logika inti untuk memperbarui transaksi, menyinkronkan stok & CashFlow, serta mencatat audit log Before → After.
     */
    public function updateTransaction(Transaction $transaction, array $data, array $auditContext = []): Transaction
    {
        return DB::transaction(function () use ($transaction, $data, $auditContext) {
            $transaction = Transaction::withoutGlobalScopes()
                ->with(['details.product', 'customer', 'branch'])
                ->lockForUpdate()
                ->findOrFail($transaction->id);

            $user = Auth::user();
            if (!empty($auditContext['enforce_kasir_window']) && $user && !$user->hasRole('admin')) {
                $blockReason = $transaction->getKasirEditBlockReason($user);
                if ($blockReason !== null) {
                    throw new \RuntimeException($blockReason);
                }
            }

            $branchId = $transaction->branch_id;
            $businessId = $transaction->business_id;

            \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
                (int) $businessId,
                $branchId ? (int) $branchId : null,
                $transaction->transaction_date ?? now()
            );

            // Tangkap snapshot SEBELUM edit untuk audit log Before → After
            $beforeSnapshot = $this->captureTransactionSnapshot($transaction);
            $oldPaymentStatus = $transaction->payment_status;
            $oldPaymentMethod = $transaction->payment_method;
            $oldCustomerId = $transaction->customer_id;
            $oldTotalAmount = (float) $transaction->total_amount;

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
                        ->lockForUpdate()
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
                    ->lockForUpdate()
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
            $paymentMethod = $data['payment_method'] ?? $transaction->payment_method ?? 'cash';
            $isKasbon = strtolower((string) $paymentMethod) === 'kasbon' || (($data['payment_status'] ?? '') === 'pending');
            $newPaymentStatus = $isKasbon ? 'pending' : ($data['payment_status'] ?? 'paid');

            $newTotal = round((float) $data['total_amount'], 2);
            $depositUsed = min($newTotal, max(0.0, round((float) ($transaction->deposit_used ?? 0), 2)));
            $netPayable = max(0.0, round($newTotal - $depositUsed, 2));
            $newCustomerId = array_key_exists('customer_id', $data) ? ($data['customer_id'] ?: null) : $transaction->customer_id;

            $updatePayload = [
                'total_amount'       => $newTotal,
                'deposit_used'       => $depositUsed,
                'net_payable_amount' => $netPayable,
                'customer_id'        => $newCustomerId,
                'payment_method'     => $paymentMethod,
                'payment_status'     => $newPaymentStatus,
                'notes'              => array_key_exists('notes', $data) ? $data['notes'] : $transaction->notes,
            ];

            if ($newPaymentStatus === 'pending') {
                $updatePayload['settled_at'] = null;
                $updatePayload['settlement_payment_method'] = null;
            } else {
                $updatePayload['settlement_payment_method'] = $paymentMethod;
                if (!$transaction->settled_at) {
                    $updatePayload['settled_at'] = now();
                }
                if ($transaction->initial_payment_method === $oldPaymentMethod && strtolower((string) $oldPaymentMethod) !== 'kasbon') {
                    $updatePayload['initial_payment_method'] = $paymentMethod;
                }
            }

            $transaction->update($updatePayload);

            // Sinkronkan akumulasi belanja customer jika status paid berubah atau nominal/customer berubah
            if ($oldPaymentStatus === 'paid' && $oldCustomerId) {
                $oldCust = Customer::where('id', $oldCustomerId)->lockForUpdate()->first();
                if ($oldCust) {
                    $oldCust->update([
                        'total_purchases' => max(0, round((float) ($oldCust->total_purchases ?? 0) - $oldTotalAmount, 2)),
                    ]);
                }
            }
            if ($newPaymentStatus === 'paid' && $newCustomerId) {
                $newCust = Customer::where('id', $newCustomerId)->lockForUpdate()->first();
                if ($newCust) {
                    $newCust->increment('total_purchases', $newTotal);
                }
            }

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

            // 5. Tangkap snapshot SESUDAH edit & simpan Audit Log Before → After
            $transaction->load(['details.product', 'customer']);
            $afterSnapshot = $this->captureTransactionSnapshot($transaction);
            $changesSummary = $this->buildEditChangesSummary($beforeSnapshot, $afterSnapshot);

            $editorRole = $auditContext['editor_role']
                ?? (($user && $user->hasRole('admin')) ? 'admin' : 'kasir');
            $editReason = trim((string) ($auditContext['edit_reason'] ?? ($data['edit_reason'] ?? '')));
            if ($editReason === '') {
                $editReason = $editorRole === 'admin' ? 'Diperbarui oleh Admin' : 'Koreksi transaksi oleh Kasir';
            }
            $secondsSinceCreated = $transaction->created_at
                ? max(0, (int) $transaction->created_at->diffInSeconds(now()))
                : null;
            $minutesSinceCreated = $secondsSinceCreated !== null ? intdiv($secondsSinceCreated, 60) : null;
            $amountDiff = round($afterSnapshot['total_amount'] - $beforeSnapshot['total_amount'], 2);

            if (Schema::hasTable('transaction_edit_logs')) {
                TransactionEditLog::create([
                    'business_id'           => $businessId,
                    'branch_id'             => $branchId,
                    'transaction_id'        => $transaction->id,
                    'edited_by'             => Auth::id() ?? $transaction->created_by,
                    'editor_role'           => $editorRole,
                    'edit_reason'           => $editReason,
                    'minutes_since_created' => $minutesSinceCreated,
                    'seconds_since_created' => $secondsSinceCreated,
                    'before_total'          => $beforeSnapshot['total_amount'],
                    'after_total'           => $afterSnapshot['total_amount'],
                    'amount_diff'           => $amountDiff,
                    'before_payment_method' => $beforeSnapshot['payment_method'],
                    'after_payment_method'  => $afterSnapshot['payment_method'],
                    'before_payment_status' => $beforeSnapshot['payment_status'],
                    'after_payment_status'  => $afterSnapshot['payment_status'],
                    'before_customer_name'  => $beforeSnapshot['customer_name'],
                    'after_customer_name'   => $afterSnapshot['customer_name'],
                    'before_items'          => $beforeSnapshot['items'],
                    'after_items'           => $afterSnapshot['items'],
                    'changes_summary'       => $changesSummary,
                    'ip_address'            => $auditContext['ip_address'] ?? request()?->ip(),
                ]);
            }

            if (Schema::hasTable('user_activity_logs') && (Auth::id() ?? $transaction->created_by)) {
                $summaryTexts = array_slice(array_column($changesSummary, 'text'), 0, 3);
                UserActivityLog::create([
                    'business_id' => $businessId,
                    'branch_id'   => $branchId,
                    'user_id'     => Auth::id() ?? $transaction->created_by,
                    'action'      => 'edit_transaction',
                    'module'      => 'transaction',
                    'details'     => [
                        'transaction_id' => $transaction->id,
                        'receipt_number' => $transaction->receiptNumber(),
                        'editor_role'    => $editorRole,
                        'reason'         => $editReason,
                        'changes'        => $summaryTexts,
                    ],
                    'ip_address'  => $auditContext['ip_address'] ?? request()?->ip(),
                ]);
            }

            return $transaction;
        });
    }

    /**
     * Mengambil snapshot state transaksi (item produk, nominal, metode bayar, pelanggan) untuk audit log.
     */
    protected function captureTransactionSnapshot(Transaction $transaction): array
    {
        $items = [];
        foreach ($transaction->details as $detail) {
            $product = $detail->product;
            $items[] = [
                'product_id'   => (int) $detail->product_id,
                'product_name' => $product ? $product->name : 'Produk #' . $detail->product_id,
                'unit'         => ($product && !empty($product->unit)) ? $product->unit : 'pcs',
                'quantity'     => (float) $detail->quantity,
                'unit_price'   => (float) $detail->unit_price,
                'total_price'  => (float) $detail->total_price,
            ];
        }

        return [
            'total_amount'   => round((float) $transaction->total_amount, 2),
            'payment_method' => (string) ($transaction->payment_method ?: 'cash'),
            'payment_status' => (string) ($transaction->payment_status ?: 'paid'),
            'customer_id'    => $transaction->customer_id ? (int) $transaction->customer_id : null,
            'customer_name'  => $transaction->customer->name ?? 'Pelanggan Umum',
            'notes'          => (string) ($transaction->notes ?? ''),
            'items'          => $items,
        ];
    }

    /**
     * Menyusun ringkasan diff Before → After yang mudah dibaca (contoh: "Es Kristal: 20 kg → 10 kg").
     *
     * @return array<int, array{type: string, label: string, before: string, after: string, text: string}>
     */
    protected function buildEditChangesSummary(array $before, array $after): array
    {
        $changes = [];

        $beforeByProduct = $this->groupSnapshotItemsByProduct($before['items'] ?? []);
        $afterByProduct = $this->groupSnapshotItemsByProduct($after['items'] ?? []);

        $removedItems = [];
        $addedItems = [];

        foreach ($beforeByProduct as $pid => $oldItem) {
            if (isset($afterByProduct[$pid])) {
                $newItem = $afterByProduct[$pid];
                $unit = $newItem['unit'] ?: $oldItem['unit'];

                if (abs($oldItem['quantity'] - $newItem['quantity']) > 0.0001) {
                    $beforeQtyLabel = $this->formatQuantityWithUnit($oldItem['quantity'], $unit);
                    $afterQtyLabel = $this->formatQuantityWithUnit($newItem['quantity'], $unit);
                    $changes[] = [
                        'type'   => 'qty_changed',
                        'label'  => $newItem['product_name'],
                        'before' => $beforeQtyLabel,
                        'after'  => $afterQtyLabel,
                        'text'   => "{$newItem['product_name']}: {$beforeQtyLabel} → {$afterQtyLabel}",
                    ];
                }

                if (abs($oldItem['unit_price'] - $newItem['unit_price']) > 0.01) {
                    $beforePrice = $this->formatCurrency($oldItem['unit_price']);
                    $afterPrice = $this->formatCurrency($newItem['unit_price']);
                    $changes[] = [
                        'type'   => 'price_changed',
                        'label'  => "Harga {$newItem['product_name']}",
                        'before' => $beforePrice,
                        'after'  => $afterPrice,
                        'text'   => "Harga {$newItem['product_name']}: {$beforePrice} → {$afterPrice}",
                    ];
                }
            } else {
                $removedItems[] = $oldItem;
            }
        }

        foreach ($afterByProduct as $pid => $newItem) {
            if (!isset($beforeByProduct[$pid])) {
                $addedItems[] = $newItem;
            }
        }

        // Pasangkan item yang dihapus dan ditambahkan dalam 1 edit sebagai penggantian produk
        $pairCount = min(count($removedItems), count($addedItems));
        for ($i = 0; $i < $pairCount; $i++) {
            $oldItem = $removedItems[$i];
            $newItem = $addedItems[$i];
            $beforeLabel = $oldItem['product_name'] . ' (' . $this->formatQuantityWithUnit($oldItem['quantity'], $oldItem['unit']) . ')';
            $afterLabel = $newItem['product_name'] . ' (' . $this->formatQuantityWithUnit($newItem['quantity'], $newItem['unit']) . ')';
            $changes[] = [
                'type'   => 'item_replaced',
                'label'  => 'Ganti Produk',
                'before' => $beforeLabel,
                'after'  => $afterLabel,
                'text'   => "{$beforeLabel} → {$afterLabel}",
            ];
        }

        for ($i = $pairCount; $i < count($removedItems); $i++) {
            $oldItem = $removedItems[$i];
            $beforeQty = $this->formatQuantityWithUnit($oldItem['quantity'], $oldItem['unit']);
            $afterQty = $this->formatQuantityWithUnit(0, $oldItem['unit']);
            $changes[] = [
                'type'   => 'item_removed',
                'label'  => $oldItem['product_name'],
                'before' => $beforeQty,
                'after'  => $afterQty,
                'text'   => "Hapus {$oldItem['product_name']}: {$beforeQty} → {$afterQty}",
            ];
        }

        for ($i = $pairCount; $i < count($addedItems); $i++) {
            $newItem = $addedItems[$i];
            $beforeQty = $this->formatQuantityWithUnit(0, $newItem['unit']);
            $afterQty = $this->formatQuantityWithUnit($newItem['quantity'], $newItem['unit']);
            $changes[] = [
                'type'   => 'item_added',
                'label'  => $newItem['product_name'],
                'before' => $beforeQty,
                'after'  => $afterQty,
                'text'   => "Tambah {$newItem['product_name']}: {$beforeQty} → {$afterQty}",
            ];
        }

        if (abs($before['total_amount'] - $after['total_amount']) > 0.01) {
            $beforeTotal = $this->formatCurrency($before['total_amount']);
            $afterTotal = $this->formatCurrency($after['total_amount']);
            $changes[] = [
                'type'   => 'total_changed',
                'label'  => 'Total Nota',
                'before' => $beforeTotal,
                'after'  => $afterTotal,
                'text'   => "Total: {$beforeTotal} → {$afterTotal}",
            ];
        }

        if (strtolower($before['payment_method']) !== strtolower($after['payment_method'])) {
            $beforeMethod = $this->formatPaymentMethodLabel($before['payment_method']);
            $afterMethod = $this->formatPaymentMethodLabel($after['payment_method']);
            $changes[] = [
                'type'   => 'payment_changed',
                'label'  => 'Metode Bayar',
                'before' => $beforeMethod,
                'after'  => $afterMethod,
                'text'   => "Metode Bayar: {$beforeMethod} → {$afterMethod}",
            ];
        }

        if (strtolower($before['payment_status']) !== strtolower($after['payment_status'])) {
            $beforeStatus = $before['payment_status'] === 'paid' ? 'Lunas' : 'Kasbon';
            $afterStatus = $after['payment_status'] === 'paid' ? 'Lunas' : 'Kasbon';
            $changes[] = [
                'type'   => 'payment_status_changed',
                'label'  => 'Status Bayar',
                'before' => $beforeStatus,
                'after'  => $afterStatus,
                'text'   => "Status Bayar: {$beforeStatus} → {$afterStatus}",
            ];
        }

        if ($before['customer_id'] !== $after['customer_id']) {
            $changes[] = [
                'type'   => 'customer_changed',
                'label'  => 'Pelanggan',
                'before' => $before['customer_name'],
                'after'  => $after['customer_name'],
                'text'   => "Pelanggan: {$before['customer_name']} → {$after['customer_name']}",
            ];
        }

        if (trim((string) $before['notes']) !== trim((string) $after['notes'])) {
            $beforeNote = trim((string) $before['notes']) !== '' ? trim((string) $before['notes']) : '(Kosong)';
            $afterNote = trim((string) $after['notes']) !== '' ? trim((string) $after['notes']) : '(Kosong)';
            $changes[] = [
                'type'   => 'notes_changed',
                'label'  => 'Catatan',
                'before' => $beforeNote,
                'after'  => $afterNote,
                'text'   => "Catatan: {$beforeNote} → {$afterNote}",
            ];
        }

        if (empty($changes)) {
            $changes[] = [
                'type'   => 'no_value_change',
                'label'  => 'Simpan Ulang',
                'before' => 'Data sama',
                'after'  => 'Data sama',
                'text'   => 'Transaksi disimpan ulang tanpa perubahan nominal/item',
            ];
        }

        return $changes;
    }

    /**
     * Mengelompokkan item berdasarkan product_id untuk perbandingan diff yang akurat.
     */
    protected function groupSnapshotItemsByProduct(array $items): array
    {
        $grouped = [];
        foreach ($items as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            if (!isset($grouped[$pid])) {
                $grouped[$pid] = [
                    'product_id'   => $pid,
                    'product_name' => $item['product_name'] ?? ('Produk #' . $pid),
                    'unit'         => $item['unit'] ?? 'pcs',
                    'quantity'     => (float) ($item['quantity'] ?? 0),
                    'unit_price'   => (float) ($item['unit_price'] ?? 0),
                    'total_price'  => (float) ($item['total_price'] ?? 0),
                ];
            } else {
                $grouped[$pid]['quantity'] += (float) ($item['quantity'] ?? 0);
                $grouped[$pid]['total_price'] += (float) ($item['total_price'] ?? 0);
                if ($grouped[$pid]['quantity'] > 0) {
                    $grouped[$pid]['unit_price'] = round($grouped[$pid]['total_price'] / $grouped[$pid]['quantity'], 2);
                }
            }
        }

        return $grouped;
    }

    protected function formatQuantityWithUnit(float $qty, string $unit): string
    {
        $formattedQty = (abs($qty - round($qty)) < 0.0001)
            ? (string) (int) round($qty)
            : rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');

        return trim($formattedQty . ' ' . $unit);
    }

    protected function formatPaymentMethodLabel(string $slug): string
    {
        $lower = strtolower(trim($slug));
        if ($lower === 'debit') {
            return 'Transfer Bank';
        }

        return ucwords(str_replace(['-', '_'], ' ', $lower ?: 'cash'));
    }

    protected function formatCurrency(float $amount): string
    {
        return 'Rp ' . number_format($amount, 0, ',', '.');
    }
}