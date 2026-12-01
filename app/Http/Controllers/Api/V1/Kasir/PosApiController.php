<?php

namespace App\Http\Controllers\Api\V1\Kasir;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Product;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Transaction;
use App\Models\CashFlow;
use App\Models\User;
use App\Models\Inventory;
use App\Models\StockMovement;
use App\Support\BranchContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class PosApiController extends Controller
{
    /**
     * 1. Mengambil data awal untuk aplikasi POS Android
     */
    public function getPosData(Request $request)
    {
        $user = $request->user();
        if (!$user || !$user->business_id) {
            return response()->json(['status' => 'error', 'message' => 'Autentikasi gagal atau business_id tidak valid.'], 401);
        }

        $businessId = $user->business_id;
        $branchId = app(BranchContext::class)->getBranchId() ?? $user->getActiveBranchId() ?? $user->branch_id;

        $productQuery = Product::where('is_active', true)->where('business_id', $businessId);
        if ($branchId) {
            $productQuery->whereHas('inventory', function ($query) use ($branchId) {
                $query->where('branch_id', $branchId)->where('current_stock', '>', 0);
            })->with([
                'category',
                'inventory' => fn($q) => $q->where('branch_id', $branchId),
                'variants'
            ]);
        } else {
            $productQuery->whereHas('inventory', function ($query) {
                $query->where('current_stock', '>', 0);
            })->with(['category', 'inventory', 'variants']);
        }
        $products = $productQuery->get();

        $customers = Customer::where('status', 'active')
            ->orderBy('name', 'asc')
            ->get();

        $paymentMethods = PaymentMethod::where('business_id', $businessId)
            ->where('is_active', true)
            ->orderBy('name', 'asc')
            ->get();

        $driverQuery = User::where('business_id', $businessId)
            ->where(function ($q) {
                $q->where('role', 'driver')
                  ->orWhereJsonContains('secondary_roles', 'driver');
            })
            ->where('is_active', true);

        if ($branchId) {
            $branchDrivers = (clone $driverQuery)->where(function ($q) use ($branchId) {
                $q->whereHas('branches', fn($b) => $b->where('branches.id', $branchId))
                  ->orWhere('branch_id', $branchId);
            })->select('id', 'name')->get();

            $drivers = $branchDrivers->isNotEmpty() ? $branchDrivers : $driverQuery->select('id', 'name')->get();
        } else {
            $drivers = $driverQuery->select('id', 'name')->get();
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'products' => $products,
                'customers' => $customers,
                'paymentMethods' => $paymentMethods,
                'drivers' => $drivers,
            ]
        ]);
    }

    /**
     * 2. Menyimpan order baru dari aplikasi Android (Langsung assign Driver)
     */
    public function storeOrder(Request $request)
    {
        $user = $request->user();
        if (!$user || !$user->business_id) {
            return response()->json(['status' => 'error', 'message' => 'Autentikasi gagal atau business_id tidak valid.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'customer_id' => 'nullable|exists:customers,id',
            'driver_id' => 'required|exists:users,id',
            'total_amount' => 'required|numeric|min:0',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:1',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.total_price' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        try {
            $businessId = $user->business_id;
            $branchId = app(BranchContext::class)->getBranchId() ?? $user->getActiveBranchId() ?? $user->branch_id;
            if (!$branchId) {
                return response()->json(['status' => 'error', 'message' => 'Cabang aktif tidak ditemukan untuk user ini.'], 422);
            }

            $transaction = DB::transaction(function () use ($request, $user, $businessId, $branchId) {
                $userId = $user->id;

                foreach ($request->items as $item) {
                    $inventory = Inventory::where('product_id', $item['product_id'])
                        ->where('branch_id', $branchId)
                        ->first();
                    $currentStock = $inventory ? (float) $inventory->current_stock : 0;
                    if ($currentStock < $item['quantity']) {
                        $product = Product::find($item['product_id']);
                        $pName = $product ? $product->name : 'Produk ID ' . $item['product_id'];
                        throw new \Exception("Stok untuk produk '{$pName}' tidak mencukupi di cabang ini.");
                    }
                }

                $transaction = Transaction::create([
                    'business_id'          => $businessId,
                    'branch_id'            => $branchId,
                    'type'                 => 'sale',
                    'customer_id'          => $request->customer_id,
                    'claimed_by_driver_id' => $request->driver_id,
                    'total_amount'         => $request->total_amount,
                    'payment_method'       => 'kasbon',
                    'payment_status'       => 'pending',
                    'order_status'         => 'delivering',
                    'status'               => 'completed',
                    'transaction_date'     => now(),
                    'notes'                => $request->notes,
                    'created_by'           => $userId,
                ]);

                foreach ($request->items as $item) {
                    $product = Product::find($item['product_id']);
                    $inventory = Inventory::firstOrCreate(
                        ['product_id' => $item['product_id'], 'branch_id' => $branchId, 'business_id' => $businessId],
                        ['current_stock' => 0, 'cost_price' => (float) ($product->cost_price ?? 0)]
                    );
                    $inventory = Inventory::where('id', $inventory->id)->lockForUpdate()->first();

                    if ($inventory->current_stock < $item['quantity']) {
                        throw new \Exception("Stok untuk produk '{$product->name}' tidak mencukupi di cabang ini.");
                    }

                    // Tentukan snapshot cost_price
                    $snapshotCost = 0.0;
                    if ($product && !$product->isService()) {
                        $branchHpp = (float) ($inventory->cost_price ?? 0);
                        if ($branchHpp > 0) {
                            $snapshotCost = $branchHpp;
                        } else {
                            $masterCost = (float) ($product->cost_price ?? 0);
                            if ($masterCost > 0) {
                                $snapshotCost = $masterCost;
                            } else {
                                $avg7DaysQuery = DB::table('transaction_details')
                                    ->join('transactions', 'transaction_details.transaction_id', '=', 'transactions.id')
                                    ->where('transactions.business_id', $businessId)
                                    ->where('transaction_details.product_id', $product->id)
                                    ->where('transaction_details.cost_price', '>', 0)
                                    ->where('transactions.transaction_date', '>=', now()->subDays(7));

                                app(BranchContext::class)->applyTo($avg7DaysQuery, 'transactions', 'branch_id');
                                $avg7Days = $avg7DaysQuery->avg('transaction_details.cost_price');

                                if ($avg7Days !== null && (float) $avg7Days > 0) {
                                    $snapshotCost = round((float) $avg7Days, 2);
                                } else {
                                    $snapshotCost = $masterCost;
                                    Log::warning("POS API Snapshot Fallback: Produk {$product->name} (ID: {$product->id}, Business: {$businessId}, Branch: {$branchId}) HPP <= 0 dan tidak ada riwayat snapshot positif 7 hari terakhir.");
                                }
                            }
                        }
                    }

                    $transaction->details()->create([
                        'product_id'  => $item['product_id'],
                        'quantity'    => $item['quantity'],
                        'cost_price'  => $snapshotCost,
                        'unit_price'  => $item['unit_price'],
                        'total_price' => $item['total_price'],
                    ]);

                    $inventory->decrement('current_stock', $item['quantity']);

                    // Catat mutasi stok keluar bertipe 'sale'
                    StockMovement::create([
                        'business_id'    => $businessId,
                        'branch_id'      => $branchId,
                        'product_id'     => $item['product_id'],
                        'type'           => 'sale',
                        'quantity'       => $item['quantity'],
                        'unit_cost'      => $snapshotCost,
                        'reference_type' => Transaction::class,
                        'reference_id'   => (string) $transaction->id,
                        'notes'          => "Penjualan POS API #" . $transaction->id,
                        'created_by'     => $userId,
                    ]);
                }

                return $transaction;
            });

            \App\Support\BranchCache::flush($businessId);

            return response()->json([
                'status' => 'success',
                'message' => 'Order berhasil dibuat dan driver telah ditugaskan.',
                'data' => $transaction
            ], 201);
        } catch (\Exception $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * 3. Menampilkan pesanan yang perlu dikirim (pending) atau sedang dikirim (delivering)
     */
    public function getDeliveryOrders(Request $request)
    {
        $user = $request->user();
        if (!$user || !$user->business_id) {
            return response()->json(['status' => 'error', 'message' => 'Autentikasi gagal.'], 401);
        }

        $businessId = $user->business_id;
        $branchId = app(BranchContext::class)->getBranchId() ?? $user->getActiveBranchId() ?? $user->branch_id;

        $ordersQuery = Transaction::with(['customer', 'driver'])
            ->where('business_id', $businessId)
            ->where('status', '!=', 'cancelled')
            ->whereNull('voided_at')
            ->whereIn('order_status', ['pending', 'delivering'])
            ->orderBy('created_at', 'desc');

        if ($branchId) {
            $ordersQuery->where('branch_id', $branchId);
        }

        $orders = $ordersQuery->get();

        return response()->json(['status' => 'success', 'data' => $orders]);
    }

    /**
     * 4. Menugaskan kurir ke beberapa order sekaligus (Bulk Assign)
     */
    public function assignDriver(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'transaction_ids' => 'required|array|min:1',
            'transaction_ids.*' => 'exists:transactions,id',
            'driver_id' => 'required|exists:users,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        Transaction::whereIn('id', $request->transaction_ids)
            ->update([
                'claimed_by_driver_id' => $request->driver_id,
                'order_status' => 'delivering'
            ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Kurir berhasil ditugaskan. Barang siap diantar!'
        ]);
    }

    /**
     * 5. Konfirmasi pembayaran saat kurir pulang (Bulk Payment)
     */
    public function confirmPayment(Request $request)
    {
        $user = $request->user();
        if (!$user || !$user->business_id) {
            return response()->json(['status' => 'error', 'message' => 'Autentikasi gagal.'], 401);
        }

        $validator = Validator::make($request->all(), [
            'transaction_ids' => 'required|array|min:1',
            'transaction_ids.*' => 'exists:transactions,id',
            'payment_method' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 'error', 'errors' => $validator->errors()], 422);
        }

        try {
            DB::beginTransaction();

            $transactions = Transaction::whereIn('id', $request->transaction_ids)
                ->lockForUpdate()
                ->get();
            $userId = $user->id;
            $incomeCat = \App\Models\ExpenseCategory::where('business_id', $user->business_id)
                ->where('type', 'income')
                ->first();
            $categoryId = $incomeCat ? $incomeCat->id : 1;

            foreach ($transactions as $transaction) {
                $isKasbon = strtolower($request->payment_method) === 'kasbon';
                $wasAlreadyPaid = ($transaction->payment_status === 'paid');
                $methodSlug = \Illuminate\Support\Str::slug($request->payment_method);
                $isCash = ($methodSlug === 'cash');

                $transaction->update([
                    'payment_method' => $methodSlug,
                    'payment_status' => $isKasbon ? 'pending' : 'paid',
                    'order_status' => 'delivered'
                ]);

                if (!$isKasbon && !$wasAlreadyPaid) {
                    $payable = (float) $transaction->effective_payable_amount;
                    $alreadyHasIncome = CashFlow::withoutGlobalScope('branch')
                        ->where('business_id', $transaction->business_id)
                        ->where('type', 'income')
                        ->where(function ($q) use ($transaction) {
                            $q->where('reference_id', (string) $transaction->id)
                              ->orWhere('reference_id', 'TX-' . $transaction->id);
                        })
                        ->where(function ($q) {
                            $q->whereNull('flow_type')
                              ->orWhere('flow_type', '!=', 'customer_deposit');
                        })
                        ->exists();

                    if ($payable > 0 && !$alreadyHasIncome) {
                        CashFlow::create([
                            'business_id'    => $transaction->business_id,
                            'branch_id'      => $transaction->branch_id,
                            'type'           => 'income',
                            'flow_type'      => 'debt_settlement',
                            'reference_type' => 'transaction',
                            'category_id'    => $categoryId,
                            'payment_method' => $methodSlug,
                            'funding_source' => $isCash ? 'drawer' : 'owner',
                            'affects_drawer' => $isCash ? 1 : 0,
                            'amount'         => $payable,
                            'description'    => 'Pembayaran pesanan diantar #' . str_pad($transaction->id, 6, '0', STR_PAD_LEFT),
                            'date'           => now(),
                            'reference_id'   => $transaction->id,
                            'created_by'     => $userId,
                        ]);
                    }

                    if ($transaction->customer_id) {
                        $transaction->customer()->increment('total_purchases', $transaction->total_amount);
                    }
                }
            }

            DB::commit();

            \App\Support\BranchCache::flush($user->business_id);

            return response()->json([
                'status' => 'success',
                'message' => count($transactions) . ' Transaksi berhasil diselesaikan.'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 500);
        }
    }
}