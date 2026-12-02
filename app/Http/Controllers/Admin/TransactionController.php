<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Transaction;
use App\Models\CashFlow;
use App\Services\Admin\TransactionService as AdminTransactionService;
use App\Services\Kasir\TransactionService as KasirTransactionService;
use App\Http\Requests\Kasir\StoreTransactionRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;

class TransactionController extends Controller
{
    use AuthorizesRequests;

    protected AdminTransactionService $transactionService;

    public function __construct(AdminTransactionService $transactionService)
    {
        $this->transactionService = $transactionService;
    }

    public function index(Request $request): View
    {
        $transactions = $this->transactionService->getAllTransactionsWithPagination($request->all());
        return view('admin.transactions.index', compact('transactions'));
    }

    public function show(Transaction $transaction): View
    {
        $relations = ['customer', 'createdBy', 'voidedBy', 'details.product'];
        if (Schema::hasTable('transaction_edit_logs')) {
            $relations[] = 'editLogs.editor';
            $relations[] = 'editLogs.branch';
        }
        $transaction->load($relations);
        return view('admin.transactions.show', compact('transaction'));
    }

    public function edit(Transaction $transaction): View|RedirectResponse
    {
        if ($transaction->status === 'cancelled' || !empty($transaction->voided_at)) {
            return redirect()->route('admin.transactions.show', $transaction->id)
                ->with('error', "Transaksi #{$transaction->id} sudah dibatalkan (Void) dan tidak dapat diedit.");
        }
        $data = app(KasirTransactionService::class)->getEditTransactionData($transaction);
        return view('admin.transactions.edit', $data);
    }

    public function update(StoreTransactionRequest $request, Transaction $transaction): RedirectResponse
    {
        if ($transaction->status === 'cancelled' || !empty($transaction->voided_at)) {
            return redirect()->route('admin.transactions.show', $transaction->id)
                ->with('error', "Transaksi #{$transaction->id} sudah dibatalkan (Void) dan tidak dapat diperbarui.");
        }
        try {
            $validated = $request->validated();
            $reason = trim((string) ($request->input('edit_reason') ?: 'Diperbarui oleh Admin'));

            app(KasirTransactionService::class)->updateTransaction($transaction, $validated, [
                'editor_role'          => 'admin',
                'edit_reason'          => $reason,
                'ip_address'           => $request->ip(),
                'enforce_kasir_window' => false,
            ]);
            \App\Support\BranchCache::flush($transaction->business_id);
            return redirect()
                ->route('admin.transactions.show', $transaction->id)
                ->with('success', 'Transaksi berhasil diperbarui oleh Admin dan tercatat di log audit.');
        } catch (\Exception $e) {
            return back()->with('error', 'Gagal memperbarui transaksi: ' . $e->getMessage())->withInput();
        }
    }

    /**
     * [BARU] Memvalidasi pelunasan kasbon dari role Admin dengan opsi alokasi kas fisik (Laci Kasir vs Owner).
     */
    public function markAsPaid(Request $request, Transaction $transaction): RedirectResponse
    {
        if ($transaction->status === 'cancelled' || !empty($transaction->voided_at)) {
            return back()->with('error', "Transaksi #{$transaction->id} sudah dibatalkan (Void) dan tidak dapat dilunasi.");
        }
        $isCash = strtolower($request->payment_method ?? '') === 'cash';

        $request->validate([
            'payment_method'       => 'required|string',
            'settlement_date_mode' => 'nullable|string|in:today,nota_date',
            'settlement_notes'     => 'nullable|string|max:255',
            'cash_destination'     => 'nullable|string|in:drawer,owner',
            'payment_proof'        => ($isCash ? 'nullable' : 'required') . '|file|mimes:jpeg,png,jpg,webp|max:10240',
        ], [
            'payment_proof.required' => 'Bukti pembayaran / transfer WhatsApp wajib diunggah untuk metode pelunasan non-tunai (' . strtoupper($request->payment_method ?? '') . ').',
        ]);

        try {
            $cashDestination = $request->cash_destination ?? 'drawer';
            $businessId = (int) Auth::user()->business_id;

            $errorMessage = DB::transaction(function () use ($request, $transaction, $isCash, $cashDestination, $businessId) {
                $lockedTx = Transaction::withoutGlobalScope('branch')
                    ->where('business_id', $businessId)
                    ->where('id', $transaction->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($lockedTx->status === 'cancelled' || !empty($lockedTx->voided_at)) {
                    return "Transaksi #{$lockedTx->id} sudah dibatalkan (Void) dan tidak dapat dilunasi.";
                }

                if ($lockedTx->payment_status === 'paid') {
                    return "Transaksi #{$lockedTx->id} sudah dilunasi sebelumnya.";
                }

                // Tentukan tanggal buku pencatatan cash flow:
                // Jika Cash, selalu masuk kas hari ini (koreksi lupa update dikunci)
                $settlementDate = (!$isCash && $request->settlement_date_mode === 'nota_date')
                    ? Carbon::parse($lockedTx->transaction_date)->startOfDay()
                    : now();

                \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
                    (int) $lockedTx->business_id,
                    $lockedTx->branch_id ? (int) $lockedTx->branch_id : null,
                    $settlementDate
                );

                $proofPath = null;
                if ($request->hasFile('payment_proof')) {
                    $proofPath = \App\Services\ProofUploadService::uploadPaymentProof($request->file('payment_proof'));
                }

                $txUpdate = [
                    'payment_status'            => 'paid',
                    'initial_payment_method'    => $lockedTx->initial_payment_method ?: ($lockedTx->payment_method ?: 'kasbon'),
                    'settlement_payment_method' => $request->payment_method,
                    'settled_at'                => now(),
                    'payment_method'            => $request->payment_method,
                ];
                if ($proofPath) {
                    $txUpdate['payment_proof'] = $proofPath;
                }
                if ($request->filled('settlement_notes')) {
                    $txUpdate['notes'] = ($lockedTx->notes ? $lockedTx->notes . ' | ' : '') . '[Pelunasan: ' . $request->settlement_notes . ']';
                }
                $lockedTx->update($txUpdate);

                $desc = 'Pelunasan Transaksi Kasbon #' . str_pad($lockedTx->id, 6, '0', STR_PAD_LEFT);
                if ($request->filled('settlement_notes')) {
                    $desc .= ' (' . $request->settlement_notes . ')';
                }
                if ($request->settlement_date_mode === 'nota_date') {
                    $desc .= ' [Koreksi Nota Tgl ' . Carbon::parse($lockedTx->transaction_date)->format('d/m/Y') . ']';
                }

                // Aturan alokasi kas fisik untuk Admin:
                // Jika drawer: masuk ke laci kasir pembuat nota (created_by = $lockedTx->created_by, affects_drawer = 1)
                // Jika owner / non-cash: dipegang Admin/Owner (created_by = Auth::id(), affects_drawer = 0)
                $affectsDrawer = ($isCash && $cashDestination === 'drawer') ? 1 : 0;
                $creatorId = ($isCash && $cashDestination === 'drawer' && $lockedTx->created_by)
                    ? $lockedTx->created_by
                    : Auth::id();

                $incomeCat = \App\Models\ExpenseCategory::where('business_id', $lockedTx->business_id)
                    ->where('type', 'income')
                    ->first();
                $categoryId = $incomeCat ? $incomeCat->id : 1;

                $payable = (float) $lockedTx->effective_payable_amount;
                $alreadyHasIncome = CashFlow::withoutGlobalScope('branch')
                    ->where('business_id', $lockedTx->business_id)
                    ->where('type', 'income')
                    ->where(function ($q) use ($lockedTx) {
                        $q->where('reference_id', (string) $lockedTx->id)
                          ->orWhere('reference_id', 'TX-' . $lockedTx->id);
                    })
                    ->where(function ($q) {
                        $q->whereNull('flow_type')
                          ->orWhere('flow_type', '!=', 'customer_deposit');
                    })
                    ->exists();

                if ($payable > 0 && !$alreadyHasIncome) {
                    CashFlow::create([
                        'business_id'    => $lockedTx->business_id,
                        'branch_id'      => $lockedTx->branch_id,
                        'type'           => 'income',
                        'flow_type'      => 'debt_settlement',
                        'reference_type' => 'transaction',
                        'category_id'    => $categoryId,
                        'payment_method' => $request->payment_method,
                        'funding_source' => $affectsDrawer ? 'drawer' : 'owner',
                        'affects_drawer' => $affectsDrawer,
                        'amount'         => $payable,
                        'description'    => $desc,
                        'date'           => $settlementDate,
                        'reference_id'   => $lockedTx->id,
                        'created_by'     => $creatorId,
                    ]);
                }

                if ($lockedTx->customer_id) {
                    \App\Models\Customer::where('id', $lockedTx->customer_id)
                        ->increment('total_purchases', $lockedTx->total_amount);
                }

                return null;
            });

            if ($errorMessage !== null) {
                return back()->with('error', $errorMessage);
            }

            \App\Support\BranchCache::flush($businessId);

            return back()->with('success', "Transaksi #{$transaction->id} berhasil dilunasi oleh Admin.");
        } catch (\Exception $e) {
            return back()->with('error', 'Gagal memvalidasi pelunasan: ' . $e->getMessage());
        }
    }

    /**
     * [BARU] Memproses penghapusan transaksi beserta rollback stok dan kas.
     */
    public function destroy(Transaction $transaction): RedirectResponse
    {
        if ($transaction->status === 'cancelled' || !empty($transaction->voided_at)) {
            return back()->with('error', "Transaksi #{$transaction->id} sudah dibatalkan (Void) sebelumnya.");
        }

        try {
            // Ambil ID dan tanggal untuk pesan sukses sebelum data hilang
            $txId = $transaction->id;
            $bizId = $transaction->business_id;

            $reason = request('void_reason') ?? request('reason') ?? 'Dibatalkan oleh Admin';
            $this->transactionService->deleteTransaction($transaction, $reason);
            \App\Support\BranchCache::flush($bizId);

            return back()->with('success', "Transaksi #{$txId} berhasil dibatalkan (Void). Stok dikembalikan dan jurnal contra-entry telah dicatat.");
        } catch (\Exception $e) {
            return back()->with('error', 'Gagal menghapus transaksi: ' . $e->getMessage());
        }
    }
}
