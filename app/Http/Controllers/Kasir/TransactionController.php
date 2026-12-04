<?php

namespace App\Http\Controllers\Kasir;

use App\Http\Controllers\Controller;
use App\Http\Requests\Kasir\BulkMarkAsPaidRequest;
use App\Http\Requests\Kasir\CompleteDeliveryTripRequest;
use App\Http\Requests\Kasir\StoreTransactionRequest;
use App\Http\Requests\Kasir\UpdateTransactionRequest;
use App\Models\CashFlow;
use App\Models\Transaction;
use App\Services\Kasir\TransactionService;
use App\Services\Accounting\CustomerDepositService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Carbon\Carbon;

class TransactionController extends Controller
{
    use AuthorizesRequests;

    /**
     * @var TransactionService
     */
    protected $transactionService;

    public function __construct(TransactionService $transactionService)
    {
        $this->transactionService = $transactionService;
    }

    /**
     * Menampilkan daftar transaksi.
     */
    public function index(): View
    {
        $kasirId = Auth::id();
        $transactions = $this->transactionService->getTransactionsByKasir($kasirId);

        return view('kasir.transactions.index', compact('transactions'));
    }

    /**
     * Menampilkan detail transaksi (struk).
     */
    public function show(Transaction $transaction): View
    {
        // Keamanan sudah ditangani oleh Global Scope
        $transactionDetails = $this->transactionService->getTransactionDetails($transaction);
        return view('kasir.pos.receipt', $transactionDetails);
    }

    /**
     * [BARU] Memproses pelunasan transaksi yang sebelumnya kasbon.
     */
    public function markAsPaid(\Illuminate\Http\Request $request, Transaction $transaction): RedirectResponse
    {
        // ==========================================================
        // PERBAIKAN #403: Ganti Policy authorize() dengan cek manual
        // Policy 'update' untuk Transaction belum diatur untuk role Kasir,
        // sehingga selalu ditolak (403). Kita cek langsung business_id-nya.
        // ==========================================================
        if ($transaction->business_id !== Auth::user()->business_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi ini.');
        }

        $activeBranchId = app(\App\Support\BranchContext::class)->requireBranchId();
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
            $user = Auth::user();
            $isAdmin = (method_exists($user, 'isAdmin') && $user->isAdmin()) || in_array($user->role ?? '', ['admin', 'owner']);
            $cashDestination = $request->cash_destination ?? 'drawer';
            $businessId = (int) $user->business_id;

            $alreadyHandledError = DB::transaction(function () use ($request, $transaction, $activeBranchId, $isCash, $user, $isAdmin, $cashDestination, $businessId) {
                $lockedTx = Transaction::withoutGlobalScope('branch')
                    ->with('branch')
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
                // Jika Cash, selalu masuk kas hari ini (koreksi lupa update dikunci untuk uang tunai fisik)
                $settlementDate = (!$isCash && $request->settlement_date_mode === 'nota_date')
                    ? \Carbon\Carbon::parse($lockedTx->transaction_date)->startOfDay()
                    : now();

                // Kunci periode pembukuan bulanan
                \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
                    (int) $lockedTx->business_id,
                    $activeBranchId ? (int) $activeBranchId : null,
                    $settlementDate
                );

                $proofPath = null;
                if ($request->hasFile('payment_proof')) {
                    $proofPath = \App\Services\ProofUploadService::uploadPaymentProof($request->file('payment_proof'));
                }

                $originBranchName = $lockedTx->branch ? $lockedTx->branch->name : 'Cabang Asal';
                $isCrossBranch = ((int) $lockedTx->branch_id !== (int) $activeBranchId);

                $notesPrefix = '[Pelunasan di ' . ($user->branch->name ?? 'Cabang Kasir');
                if ($isCrossBranch) {
                    $notesPrefix .= ' (Nota Asal: ' . $originBranchName . ')';
                }
                if ($request->filled('settlement_notes')) {
                    $notesPrefix .= ' - ' . $request->settlement_notes;
                }
                $notesPrefix .= ']';

                // 1. Update status transaksi
                $txUpdate = [
                    'payment_status'            => 'paid',
                    'initial_payment_method'    => $lockedTx->initial_payment_method ?: ($lockedTx->payment_method ?: 'kasbon'),
                    'settlement_payment_method' => $request->payment_method,
                    'settled_at'                => now(),
                    'payment_method'            => $request->payment_method,
                    'notes'                     => ($lockedTx->notes ? $lockedTx->notes . ' | ' : '') . $notesPrefix,
                ];
                if ($proofPath) {
                    $txUpdate['payment_proof'] = $proofPath;
                }
                $lockedTx->update($txUpdate);

                // 2. Catat ke CashFlow (dengan alokasi tanggal pembukuan yang dipilih kasir)
                $desc = 'Pelunasan Transaksi Kasbon #' . str_pad($lockedTx->id, 6, '0', STR_PAD_LEFT);
                if ($isCrossBranch) {
                    $desc .= ' [Asal: ' . $originBranchName . ']';
                }
                if ($request->filled('settlement_notes')) {
                    $desc .= ' (' . $request->settlement_notes . ')';
                }
                if ($request->settlement_date_mode === 'nota_date') {
                    $desc .= ' [Koreksi Nota Tgl ' . \Carbon\Carbon::parse($lockedTx->transaction_date)->format('d/m/Y') . ']';
                }

                if ($isAdmin) {
                    $affectsDrawer = ($isCash && $cashDestination === 'drawer') ? 1 : 0;
                    $creatorId = ($isCash && $cashDestination === 'drawer' && $lockedTx->created_by)
                        ? $lockedTx->created_by
                        : Auth::id();
                } else {
                    $affectsDrawer = $isCash ? 1 : 0;
                    $creatorId = Auth::id();
                }

                $incomeCat = \App\Models\ExpenseCategory::where('business_id', $lockedTx->business_id)
                    ->where('type', 'income')
                    ->first();
                $categoryId = $incomeCat ? $incomeCat->id : 1;

                $payable = (float) $lockedTx->effective_payable_amount;

                if ($payable > 0 && !$this->hasNonDepositIncomeCashFlow((int) $lockedTx->business_id, (int) $lockedTx->id)) {
                    \App\Models\CashFlow::create([
                        'business_id'    => $lockedTx->business_id,
                        'branch_id'      => $activeBranchId, // Dicatat pada cabang kasir penerima dana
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

                // Tambahkan akumulasi belanja customer jika transaksi sebelumnya pending
                if ($lockedTx->customer_id) {
                    $customer = \App\Models\Customer::find($lockedTx->customer_id);
                    if ($customer) {
                        $customer->increment('total_purchases', $lockedTx->total_amount);
                    }
                }

                return null;
            });

            if ($alreadyHandledError !== null) {
                return back()->with('error', $alreadyHandledError);
            }

            \App\Support\BranchCache::flush($businessId);

            return back()->with('success', 'Transaksi berhasil divalidasi dan dicatat sebagai Lunas.');
        } catch (\Exception $e) {
            return back()->with('error', 'Gagal memvalidasi pelunasan: ' . $e->getMessage());
        }
    }

    /**
     * [BARU] Menampilkan form untuk mengedit transaksi (maksimal 6 menit sejak input pertama untuk Kasir).
     */
    public function edit(Transaction $transaction): View|RedirectResponse
    {
        $user = Auth::user();
        if ((int) $transaction->business_id !== (int) $user->business_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi ini.');
        }

        if (!$user->hasRole('admin')) {
            if ((int) $transaction->created_by !== (int) $user->id) {
                abort(403, 'Hanya kasir pembuat transaksi yang dapat mengedit nota ini.');
            }

            $blockReason = $transaction->getKasirEditBlockReason($user);
            if ($blockReason !== null) {
                return redirect()
                    ->route('kasir.transactions.index')
                    ->with('error', $blockReason);
            }
        }

        $this->authorize('update', $transaction);

        $data = $this->transactionService->getEditTransactionData($transaction);
        return view('kasir.transactions.edit', $data);
    }

    /**
     * [BARU] Memproses pembaruan transaksi (maksimal 6 menit sejak input pertama untuk Kasir + wajib alasan).
     */
    public function update(UpdateTransactionRequest $request, Transaction $transaction): RedirectResponse
    {
        $user = Auth::user();
        if ((int) $transaction->business_id !== (int) $user->business_id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi ini.');
        }

        if (!$user->hasRole('admin')) {
            if ((int) $transaction->created_by !== (int) $user->id) {
                abort(403, 'Hanya kasir pembuat transaksi yang dapat mengedit nota ini.');
            }

            $blockReason = $transaction->getKasirEditBlockReason($user);
            if ($blockReason !== null) {
                return redirect()
                    ->route('kasir.transactions.index')
                    ->with('error', $blockReason);
            }
        }

        $this->authorize('update', $transaction);

        try {
            $validated = $request->validated();
            $updated = $this->transactionService->updateTransaction($transaction, $validated, [
                'editor_role'          => $user->hasRole('admin') ? 'admin' : 'kasir',
                'edit_reason'          => trim((string) $validated['edit_reason']),
                'ip_address'           => $request->ip(),
                'enforce_kasir_window' => !$user->hasRole('admin'),
            ]);
            \App\Support\BranchCache::flush($updated->business_id);

            $targetRoute = $updated->payment_status === 'pending'
                ? route('kasir.pos.receiptUnpaid', $updated->id)
                : route('kasir.transactions.show', $updated->id);

            return redirect($targetRoute)
                ->with('success', 'Transaksi berhasil diperbarui dan tercatat di log audit.');
        } catch (\Exception $e) {
            return back()->with('error', 'Gagal memperbarui transaksi: ' . $e->getMessage())->withInput();
        }
    }

    /**
     * [BARU] Memproses pelunasan banyak transaksi (Bulk Payment) sekaligus.
     * Mendukung:
     * 1. Pelunasan penuh via Saldo Deposit pelanggan (ketat: saldo >= total nota terpilih)
     * 2. Pelunasan via Cash / Transfer Bank / DANA beserta kelebihan bayar masuk Deposit Pelanggan
     */
    public function bulkMarkAsPaid(BulkMarkAsPaidRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $paymentMethod = \Illuminate\Support\Str::slug($validated['payment_method']);
        $isCash = $paymentMethod === 'cash';
        $isDepositPayment = $paymentMethod === 'deposit';
        $settlementDateMode = $validated['settlement_date_mode'] ?? 'today';
        $settlementNotes = isset($validated['settlement_notes']) ? trim((string) $validated['settlement_notes']) : null;
        $depositOverpayment = $isDepositPayment ? 0.0 : round((float) ($validated['deposit_amount'] ?? 0), 2);

        $activeBranchId = app(\App\Support\BranchContext::class)->requireBranchId();
        $businessId = (int) Auth::user()->business_id;
        $transactionIds = array_values(array_unique(array_map('intval', $validated['transaction_ids'])));

        try {
            DB::beginTransaction();

            // Kunci baris transaksi di dalam DB transaction untuk mencegah klik ganda / race condition pelunasan massal
            $transactions = Transaction::withoutGlobalScope('branch')
                ->with(['branch', 'customer'])
                ->whereIn('id', $transactionIds)
                ->where('business_id', $businessId)
                ->where('status', '!=', 'cancelled')
                ->whereNull('voided_at')
                ->where('payment_status', 'pending')
                ->orderBy('transaction_date', 'asc')
                ->orderBy('id', 'asc')
                ->lockForUpdate()
                ->get();

            if ($transactions->count() !== count($transactionIds)) {
                DB::rollBack();

                return back()->with('error', 'Satu atau lebih transaksi sudah dilunasi atau tidak valid. Silakan muat ulang halaman.');
            }

            // Validasi kepemilikan pelanggan terdaftar jika memakai deposit atau menitipkan kelebihan deposit
            $customerIds = $transactions->pluck('customer_id')->unique()->values();
            $singleCustomerId = ($customerIds->count() === 1 && !empty($customerIds->first()))
                ? (int) $customerIds->first()
                : null;

            if ($isDepositPayment && !$singleCustomerId) {
                DB::rollBack();

                return back()->with('error', 'Pelunasan menggunakan Saldo Deposit hanya berlaku untuk satu pelanggan terdaftar yang sama.');
            }

            if ($depositOverpayment > 0 && !$singleCustomerId) {
                DB::rollBack();

                return back()->with('error', 'Kelebihan bayar tidak dapat disimpan ke Saldo Deposit untuk Pelanggan Umum atau gabungan lintas pelanggan.');
            }

            // =================================================================
            // JALUR A: PELUNASAN MENGGUNAKAN SALDO DEPOSIT PELANGGAN (KETAT)
            // =================================================================
            if ($isDepositPayment) {
                $lockedCustomer = \App\Models\Customer::where('business_id', $businessId)
                    ->where('id', $singleCustomerId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $totalPayable = round((float) $transactions->sum(fn ($tx) => (float) $tx->effective_payable_amount), 2);
                $availableBalance = round((float) ($lockedCustomer->deposit_balance ?? 0.0), 2);

                if ($totalPayable > $availableBalance + 0.001) {
                    DB::rollBack();

                    return back()->with(
                        'error',
                        'Saldo deposit tidak mencukupi. Total ' . $transactions->count()
                        . ' nota terpilih (Rp ' . number_format($totalPayable, 0, ',', '.')
                        . ') melebihi saldo deposit (Rp ' . number_format($availableBalance, 0, ',', '.')
                        . '). Kurangi jumlah nota yang dicentang.'
                    );
                }

                \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
                    $businessId,
                    $activeBranchId ? (int) $activeBranchId : null,
                    now()
                );

                foreach ($transactions as $transaction) {
                    $payable = round((float) $transaction->effective_payable_amount, 2);

                    if ($payable > 0) {
                        $debitNote = 'Pelunasan Kasbon (Bulk) #' . str_pad($transaction->id, 6, '0', STR_PAD_LEFT);
                        if (!empty($settlementNotes)) {
                            $debitNote .= ' - ' . $settlementNotes;
                        }

                        $actualUsed = CustomerDepositService::useDeposit(
                            $businessId,
                            $activeBranchId,
                            $singleCustomerId,
                            $payable,
                            $transaction->id,
                            Auth::id(),
                            $debitNote
                        );

                        if ($actualUsed + 0.001 < $payable) {
                            throw new \RuntimeException(
                                'Saldo deposit tidak mencukupi saat memotong struk #' . str_pad($transaction->id, 6, '0', STR_PAD_LEFT) . '.'
                            );
                        }
                    }

                    $originBranchName = $transaction->branch ? $transaction->branch->name : 'Cabang Asal';
                    $isCrossBranch = ((int) $transaction->branch_id !== (int) $activeBranchId);

                    $notesPrefix = '[Pelunasan via Saldo Deposit di ' . (Auth::user()->branch->name ?? 'Cabang Kasir');
                    if ($isCrossBranch) {
                        $notesPrefix .= ' (Nota Asal: ' . $originBranchName . ')';
                    }
                    if (!empty($settlementNotes)) {
                        $notesPrefix .= ' - ' . $settlementNotes;
                    }
                    $notesPrefix .= ']';

                    $newDepositUsed = round((float) ($transaction->deposit_used ?? 0.0) + $payable, 2);

                    $transaction->update([
                        'deposit_used'              => $newDepositUsed,
                        'net_payable_amount'        => 0,
                        'payment_status'            => 'paid',
                        'initial_payment_method'    => $transaction->initial_payment_method ?: ($transaction->payment_method ?: 'kasbon'),
                        'settlement_payment_method' => 'deposit',
                        'settled_at'                => now(),
                        'payment_method'            => 'deposit',
                        'notes'                     => ($transaction->notes ? $transaction->notes . ' | ' : '') . $notesPrefix,
                    ]);

                    $lockedCustomer->increment('total_purchases', $transaction->total_amount);
                }

                $lockedCustomer->refresh();
                $remainingDeposit = (float) ($lockedCustomer->deposit_balance ?? 0.0);

                DB::commit();

                \App\Support\BranchCache::flush($businessId);

                return back()->with(
                    'success',
                    count($transactions) . ' Transaksi (Rp ' . number_format($totalPayable, 0, ',', '.')
                    . ') berhasil dilunasi menggunakan Saldo Deposit. Sisa saldo deposit: Rp '
                    . number_format($remainingDeposit, 0, ',', '.') . '.'
                );
            }

            // =================================================================
            // JALUR B: PELUNASAN CASH / TRANSFER BANK / DANA (+ OPSIONAL DEPOSIT)
            // =================================================================
            // 1 Bukti pembayaran yang diupload kasir diaplikasikan ke semua transaksi yang dicentang
            $proofPath = null;
            if ($request->hasFile('payment_proof')) {
                $proofPath = \App\Services\ProofUploadService::uploadPaymentProof($request->file('payment_proof'));
            }

            $incomeCat = \App\Models\ExpenseCategory::where('business_id', $businessId)
                ->where('type', 'income')
                ->first();
            $categoryId = $incomeCat ? $incomeCat->id : 1;

            $settledReceiptCodes = [];
            $latestSettlementDate = null;

            foreach ($transactions as $transaction) {
                // Tentukan tanggal buku pencatatan cash flow per transaksi:
                // Jika Cash, selalu masuk kas hari ini (koreksi lupa update dikunci)
                $settlementDate = (!$isCash && $settlementDateMode === 'nota_date')
                    ? Carbon::parse($transaction->transaction_date)->startOfDay()
                    : now();

                if ($latestSettlementDate === null || $settlementDate->greaterThan($latestSettlementDate)) {
                    $latestSettlementDate = $settlementDate;
                }

                // Kunci periode pembukuan bulanan
                \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
                    (int) $transaction->business_id,
                    $activeBranchId ? (int) $activeBranchId : null,
                    $settlementDate
                );

                $originBranchName = $transaction->branch ? $transaction->branch->name : 'Cabang Asal';
                $isCrossBranch = ((int) $transaction->branch_id !== (int) $activeBranchId);

                // Keterangan audit trail pelunasan
                $notesPrefix = '[Pelunasan di ' . (Auth::user()->branch->name ?? 'Cabang Kasir');
                if ($isCrossBranch) {
                    $notesPrefix .= ' (Nota Asal: ' . $originBranchName . ')';
                }
                if (!empty($settlementNotes)) {
                    $notesPrefix .= ' - ' . $settlementNotes;
                }
                $notesPrefix .= ']';

                // 1. Update status masing-masing transaksi beserta bukti pembayaran & catatan
                $txUpdate = [
                    'payment_status'            => 'paid',
                    'initial_payment_method'    => $transaction->initial_payment_method ?: ($transaction->payment_method ?: 'kasbon'),
                    'settlement_payment_method' => $paymentMethod,
                    'settled_at'                => now(),
                    'payment_method'            => $paymentMethod,
                    'notes'                     => ($transaction->notes ? $transaction->notes . ' | ' : '') . $notesPrefix,
                ];
                if ($proofPath) {
                    $txUpdate['payment_proof'] = $proofPath;
                }
                $transaction->update($txUpdate);

                // 2. Catat ke CashFlow untuk setiap transaksi agar laporan tercatat rapi
                // PENTING: Dicatat di branch_id kasir aktif yang menerima pembayaran ($activeBranchId)
                // sehingga uang fisik laci kasir (myNetCashToday) bertambah di kasir penerima!
                $receiptCode = '#' . str_pad($transaction->id, 6, '0', STR_PAD_LEFT);
                $settledReceiptCodes[] = $receiptCode;

                $desc = 'Pelunasan Kasbon (Bulk) ' . $receiptCode;
                if ($isCrossBranch) {
                    $desc .= ' [Asal: ' . $originBranchName . ']';
                }
                if (!empty($settlementNotes)) {
                    $desc .= ' (' . $settlementNotes . ')';
                }
                if (!$isCash && $settlementDateMode === 'nota_date') {
                    $desc .= ' [Koreksi Nota Tgl ' . Carbon::parse($transaction->transaction_date)->format('d/m/Y') . ']';
                }

                $payable = (float) $transaction->effective_payable_amount;

                if ($payable > 0 && !$this->hasNonDepositIncomeCashFlow((int) $transaction->business_id, (int) $transaction->id)) {
                    CashFlow::create([
                        'business_id'    => $transaction->business_id,
                        'branch_id'      => $activeBranchId, // Laci kasir penerima
                        'type'           => 'income',
                        'flow_type'      => 'debt_settlement',
                        'reference_type' => 'transaction',
                        'category_id'    => $categoryId,
                        'payment_method' => $paymentMethod,
                        'funding_source' => $isCash ? 'drawer' : 'owner',
                        'affects_drawer' => $isCash ? 1 : 0,
                        'amount'         => $payable,
                        'description'    => $desc,
                        'date'           => $settlementDate,
                        'reference_id'   => $transaction->id,
                        'created_by'     => Auth::id(),
                    ]);
                }

                // Tambahkan akumulasi belanja customer
                if ($transaction->customer_id) {
                    \App\Models\Customer::where('id', $transaction->customer_id)
                        ->increment('total_purchases', $transaction->total_amount);
                }
            }

            // 3. Simpan kelebihan bayar ke Saldo Deposit Pelanggan jika kasir mengisinya
            if ($depositOverpayment > 0 && $singleCustomerId) {
                $depositDate = (!$isCash && $settlementDateMode === 'nota_date' && $latestSettlementDate)
                    ? $latestSettlementDate
                    : now();
                $refTransactionId = $transactions->count() === 1 ? $transactions->first()->id : null;
                $depositNote = 'Deposit kelebihan bayar pelunasan kasbon (' . implode(', ', $settledReceiptCodes) . ')';
                if (!empty($settlementNotes)) {
                    $depositNote .= ' - ' . $settlementNotes;
                }

                CustomerDepositService::addDeposit(
                    $businessId,
                    $activeBranchId,
                    $singleCustomerId,
                    $depositOverpayment,
                    $paymentMethod,
                    $refTransactionId,
                    $depositNote,
                    Auth::id(),
                    $depositDate
                );
            }

            DB::commit();

            \App\Support\BranchCache::flush($businessId);

            if ($depositOverpayment > 0) {
                return back()->with(
                    'success',
                    count($transactions) . ' Transaksi berhasil dilunasi, dan kelebihan bayar sebesar Rp '
                    . number_format($depositOverpayment, 0, ',', '.')
                    . ' otomatis disimpan ke Saldo Deposit pelanggan.'
                );
            }

            return back()->with('success', count($transactions) . ' Transaksi berhasil dilunasi secara bersamaan.');
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Gagal memproses pelunasan massal: ' . $e->getMessage());
        }
    }

    /**
     * [BARU] Memproses penyelesaian pengiriman driver kolektif dengan real payment per transaksi,
     * pelunasan kasbon sebelumnya (FIFO), bukti transfer non-tunai, dan kelebihan bayar ke deposit.
     */
    public function completeDeliveryTrip(CompleteDeliveryTripRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $businessId = (int) Auth::user()->business_id;
        $tripCode = $validated['trip_code'];

        $uploadedProofPaths = [];

        try {
            DB::beginTransaction();

            $transactions = Transaction::with(['customer', 'branch'])
                ->where('business_id', $businessId)
                ->where('delivery_trip_code', $tripCode)
                ->where('status', '!=', 'cancelled')
                ->whereNull('voided_at')
                ->lockForUpdate()
                ->get();

            if ($transactions->isEmpty()) {
                DB::rollBack();

                return back()->with('error', 'Tidak ditemukan transaksi valid untuk nomor pengiriman ini.');
            }

            $allAlreadyDelivered = $transactions->every(function ($tx) {
                return $tx->order_status === 'delivered' || $tx->delivery_status === 'delivered';
            });

            if ($allAlreadyDelivered) {
                DB::rollBack();

                return back()->with('error', "Pengiriman {$tripCode} sudah diselesaikan sebelumnya.");
            }

            $activeBranchId = app(\App\Support\BranchContext::class)->getBranchId()
                ?: (int) $transactions->first()->branch_id;
            $activeBranchName = Auth::user()->branch->name ?? 'Cabang Kasir';

            $incomeCat = \App\Models\ExpenseCategory::where('business_id', $businessId)
                ->where('type', 'income')
                ->first();
            $categoryId = $incomeCat ? $incomeCat->id : 1;

            $paidCount = 0;
            $kasbonCount = 0;
            $oldKasbonSettledCount = 0;
            $oldKasbonSettledAmount = 0.0;
            $newDepositTotal = 0.0;
            $alreadySettledOldIds = [];

            foreach ($transactions as $transaction) {
                $orderNote = $validated['notes'][$transaction->id] ?? null;

                // 1. Cek jika transaksi sudah lunas 100% dari deposit saat checkout POS
                if ($transaction->payment_status === 'paid' && $transaction->effective_payable_amount <= 0) {
                    $upd = [
                        'order_status'    => 'delivered',
                        'delivery_status' => 'delivered',
                        'delivered_at'    => now(),
                    ];
                    if (!empty($orderNote)) {
                        $upd['notes'] = ($transaction->notes ? $transaction->notes . ' | ' : '') . $orderNote;
                    }
                    $transaction->update($upd);
                    $paidCount++;

                    // Cek jika kasir menginput titipan deposit tambahan via driver
                    $depositAmount = isset($validated['deposits'][$transaction->id])
                        ? round((float) $validated['deposits'][$transaction->id], 2)
                        : 0.0;
                    if ($depositAmount > 0 && $transaction->customer_id) {
                        CustomerDepositService::addDeposit(
                            $businessId,
                            $activeBranchId,
                            $transaction->customer_id,
                            $depositAmount,
                            'cash',
                            $transaction->id,
                            "Deposit kelebihan bayar pengiriman {$tripCode} #{$transaction->id}",
                            Auth::id()
                        );
                        $newDepositTotal = round($newDepositTotal + $depositAmount, 2);
                    }
                    continue;
                }

                $chosenMethod = $validated['payments'][$transaction->id] ?? 'kasbon';
                $isExplicitKasbon = strtolower($chosenMethod) === 'kasbon';
                $methodSlug = $isExplicitKasbon ? 'kasbon' : \Illuminate\Support\Str::slug($chosenMethod);
                $isCashChosen = $methodSlug === 'cash';
                $dateMode = $validated['settlement_date_modes'][$transaction->id] ?? 'today';

                $isOrderSettled = !$isExplicitKasbon
                    && ((string) ($validated['order_settled'][$transaction->id] ?? '1') === '1');

                $rawOldIds = $isExplicitKasbon
                    ? []
                    : (array) ($validated['settled_kasbons'][$transaction->id] ?? []);
                $requestedOldIds = array_values(array_diff(
                    array_unique(array_filter(array_map('intval', $rawOldIds))),
                    $alreadySettledOldIds
                ));

                $depositAmount = (!$isExplicitKasbon && isset($validated['deposits'][$transaction->id]))
                    ? round((float) $validated['deposits'][$transaction->id], 2)
                    : 0.0;

                $isSplitActive = !$isExplicitKasbon
                    && ((string) ($validated['split_enabled'][$transaction->id] ?? '0') === '1');
                $splitMethodSlug = $isSplitActive
                    ? \Illuminate\Support\Str::slug((string) ($validated['split_methods'][$transaction->id] ?? ''))
                    : '';
                $splitAmountRaw = $isSplitActive
                    ? round((float) ($validated['split_amounts'][$transaction->id] ?? 0), 2)
                    : 0.0;
                $useSplit = $isSplitActive && $splitAmountRaw > 0 && $splitMethodSlug !== '';

                if ($useSplit && !$transaction->customer_id) {
                    throw new \RuntimeException('Bayar campur (split payment) hanya berlaku untuk pelanggan terdaftar.');
                }

                // Upload bukti pembayaran non-tunai (1 file untuk order ini + kasbon lama + kelebihan deposit pada kartu ini)
                $proofPath = null;
                if (!$isExplicitKasbon && !$isCashChosen && $request->hasFile("payment_proofs.{$transaction->id}")) {
                    $proofPath = \App\Services\ProofUploadService::uploadPaymentProof(
                        $request->file("payment_proofs.{$transaction->id}")
                    );
                    $uploadedProofPaths[] = $proofPath;
                }

                $splitProofPath = null;
                if ($useSplit && $splitMethodSlug !== 'cash' && $request->hasFile("payment_proofs_split.{$transaction->id}")) {
                    $splitProofPath = \App\Services\ProofUploadService::uploadPaymentProof(
                        $request->file("payment_proofs_split.{$transaction->id}")
                    );
                    $uploadedProofPaths[] = $splitProofPath;
                }

                // Lock & validasi nota kasbon sebelumnya jika ada
                $oldKasbons = collect();
                if (!empty($requestedOldIds)) {
                    if (!$transaction->customer_id) {
                        throw new \RuntimeException('Pelunasan kasbon sebelumnya hanya berlaku untuk pelanggan terdaftar.');
                    }

                    $oldKasbons = Transaction::withoutGlobalScope('branch')
                        ->with(['branch', 'customer'])
                        ->whereIn('id', $requestedOldIds)
                        ->where('business_id', $businessId)
                        ->where('customer_id', $transaction->customer_id)
                        ->where('id', '!=', $transaction->id)
                        ->where('status', '!=', 'cancelled')
                        ->whereNull('voided_at')
                        ->where('payment_status', 'pending')
                        ->where(function ($q) {
                            $q->whereNull('order_status')
                              ->orWhere('order_status', '!=', 'delivering');
                        })
                        ->where(function ($q) {
                            $q->whereNull('delivery_status')
                              ->orWhere('delivery_status', '!=', 'delivering');
                        })
                        ->lockForUpdate()
                        ->orderBy('transaction_date', 'asc')
                        ->orderBy('id', 'asc')
                        ->get();

                    if ($oldKasbons->count() !== count($requestedOldIds)) {
                        throw new \RuntimeException(
                            'Satu atau lebih nota kasbon sebelumnya sudah dilunasi atau berubah status. Silakan muat ulang halaman agar perhitungan kas tetap akurat.'
                        );
                    }
                }

                $oldKasbonTotal = round((float) $oldKasbons->sum(fn ($kb) => (float) $kb->effective_payable_amount), 2);
                $currentOrderPayable = $isOrderSettled ? round((float) $transaction->effective_payable_amount, 2) : 0.0;
                $totalAllocated = round($oldKasbonTotal + $currentOrderPayable + $depositAmount, 2);

                if ($useSplit && $splitAmountRaw > $totalAllocated + 0.001) {
                    throw new \RuntimeException(
                        'Nominal metode pembayaran ke-2 (Rp ' . number_format($splitAmountRaw, 0, ',', '.')
                        . ') melebihi total uang diterima (Rp ' . number_format($totalAllocated, 0, ',', '.') . ').'
                    );
                }

                $rem1 = $useSplit ? max(0.0, round($totalAllocated - $splitAmountRaw, 2)) : $totalAllocated;
                $rem2 = $useSplit ? $splitAmountRaw : 0.0;

                // 2A. Pelunasan Nota Kasbon Sebelumnya (FIFO / Dipilih Kasir)
                foreach ($oldKasbons as $oldKb) {
                    $kbPayable = round((float) $oldKb->effective_payable_amount, 2);
                    $from1 = round(min($kbPayable, $rem1), 2);
                    $rem1 = max(0.0, round($rem1 - $from1, 2));
                    $from2 = round($kbPayable - $from1, 2);
                    $rem2 = max(0.0, round($rem2 - $from2, 2));

                    $originBranchName = $oldKb->branch ? $oldKb->branch->name : 'Cabang Asal';
                    $isCrossBranch = ((int) $oldKb->branch_id !== (int) $activeBranchId);

                    $kbNotePrefix = "[Pelunasan Sekalian Pengiriman {$tripCode} di {$activeBranchName}";
                    if ($isCrossBranch) {
                        $kbNotePrefix .= " (Nota Asal: {$originBranchName})";
                    }
                    if ($from1 > 0.001 && $from2 > 0.001) {
                        $kbNotePrefix .= ' - Split: ' . strtoupper($methodSlug) . ' Rp ' . number_format($from1, 0, ',', '.')
                            . ' + ' . strtoupper($splitMethodSlug) . ' Rp ' . number_format($from2, 0, ',', '.');
                    }
                    if (!empty($orderNote)) {
                        $kbNotePrefix .= " - {$orderNote}";
                    }
                    $kbNotePrefix .= ']';

                    $kbDesc = 'Pelunasan Kasbon (Sekalian Trip ' . $tripCode . ') #' . str_pad($oldKb->id, 6, '0', STR_PAD_LEFT)
                        . ' (' . ($oldKb->customer->name ?? 'Pelanggan') . ')';
                    if ($isCrossBranch) {
                        $kbDesc .= ' [Asal: ' . $originBranchName . ']';
                    }
                    if (!empty($orderNote)) {
                        $kbDesc .= ' - ' . $orderNote;
                    }

                    $this->settleDeliveryTransactionWithBuckets(
                        $oldKb,
                        $businessId,
                        $activeBranchId,
                        $categoryId,
                        $methodSlug,
                        $splitMethodSlug,
                        $from1,
                        $from2,
                        $dateMode,
                        $proofPath,
                        $splitProofPath,
                        $kbNotePrefix,
                        $kbDesc,
                        false
                    );

                    \App\Models\Customer::where('id', $oldKb->customer_id)
                        ->increment('total_purchases', $oldKb->total_amount);

                    $alreadySettledOldIds[] = $oldKb->id;
                    $oldKasbonSettledCount++;
                    $oldKasbonSettledAmount = round($oldKasbonSettledAmount + $kbPayable, 2);
                }

                // 2B. Update & Catat Order Pengiriman Saat Ini
                if ($isOrderSettled) {
                    $wasAlreadyPaid = ($transaction->payment_status === 'paid');
                    $paidCount++;

                    $payable = round((float) $transaction->effective_payable_amount, 2);
                    $from1 = round(min($payable, $rem1), 2);
                    $rem1 = max(0.0, round($rem1 - $from1, 2));
                    $from2 = round($payable - $from1, 2);
                    $rem2 = max(0.0, round($rem2 - $from2, 2));

                    $txNoteAppend = $orderNote ?: '';
                    if ($from1 > 0.001 && $from2 > 0.001) {
                        $splitTag = '[Split: ' . strtoupper($methodSlug) . ' Rp ' . number_format($from1, 0, ',', '.')
                            . ' + ' . strtoupper($splitMethodSlug) . ' Rp ' . number_format($from2, 0, ',', '.') . ']';
                        $txNoteAppend = trim($txNoteAppend !== '' ? $txNoteAppend . ' ' . $splitTag : $splitTag);
                    }

                    $desc = 'Pelunasan Pengiriman ' . $tripCode . ' #' . str_pad($transaction->id, 6, '0', STR_PAD_LEFT) . ' (' . ($transaction->customer->name ?? 'Pelanggan Umum') . ')';
                    if (!empty($orderNote)) {
                        $desc .= ' - ' . $orderNote;
                    }

                    $this->settleDeliveryTransactionWithBuckets(
                        $transaction,
                        $businessId,
                        $activeBranchId,
                        $categoryId,
                        $methodSlug,
                        $splitMethodSlug,
                        $from1,
                        $from2,
                        $dateMode,
                        $proofPath,
                        $splitProofPath,
                        $txNoteAppend,
                        $desc,
                        true
                    );

                    if (!$wasAlreadyPaid && $transaction->customer_id) {
                        \App\Models\Customer::where('id', $transaction->customer_id)
                            ->increment('total_purchases', $transaction->total_amount);
                    }
                } else {
                    $kasbonCount++;
                    $updateData = [
                        'payment_method'            => 'kasbon',
                        'initial_payment_method'    => $transaction->initial_payment_method ?: ($transaction->payment_method ?: 'kasbon'),
                        'settlement_payment_method' => null,
                        'settled_at'                => null,
                        'payment_status'            => 'pending',
                        'order_status'              => 'delivered',
                        'delivery_status'           => 'delivered',
                        'delivered_at'              => now(),
                    ];
                    if (!empty($orderNote)) {
                        $updateData['notes'] = ($transaction->notes ? $transaction->notes . ' | ' : '') . $orderNote;
                    }
                    $transaction->update($updateData);
                }

                // 2C. Input Deposit kelebihan bayar pengiriman jika ada sisa setelah pelunasan
                if ($depositAmount > 0 && $transaction->customer_id) {
                    $depFrom1 = round(min($depositAmount, $rem1), 2);
                    $rem1 = max(0.0, round($rem1 - $depFrom1, 2));
                    $depFrom2 = round($depositAmount - $depFrom1, 2);

                    if ($depFrom1 > 0.001) {
                        $depDate1 = ($methodSlug !== 'cash' && $dateMode === 'nota_date')
                            ? Carbon::parse($transaction->transaction_date)->startOfDay()
                            : now();

                        CustomerDepositService::addDeposit(
                            $businessId,
                            $activeBranchId,
                            $transaction->customer_id,
                            $depFrom1,
                            $methodSlug,
                            $transaction->id,
                            "Deposit kelebihan bayar pengiriman {$tripCode} #{$transaction->id}",
                            Auth::id(),
                            $depDate1
                        );
                    }

                    if ($depFrom2 > 0.001 && $splitMethodSlug !== '') {
                        $depDate2 = ($splitMethodSlug !== 'cash' && $dateMode === 'nota_date')
                            ? Carbon::parse($transaction->transaction_date)->startOfDay()
                            : now();

                        CustomerDepositService::addDeposit(
                            $businessId,
                            $activeBranchId,
                            $transaction->customer_id,
                            $depFrom2,
                            $splitMethodSlug,
                            $transaction->id,
                            "Deposit kelebihan bayar pengiriman {$tripCode} #{$transaction->id}",
                            Auth::id(),
                            $depDate2
                        );
                    }

                    $newDepositTotal = round($newDepositTotal + $depositAmount, 2);
                }
            }

            DB::commit();

            \App\Support\BranchCache::flush($businessId);

            $msg = "Pengiriman #{$tripCode} berhasil diselesaikan! ";
            if ($paidCount > 0) {
                $msg .= "{$paidCount} transaksi trip lunas. ";
            }
            if ($oldKasbonSettledCount > 0) {
                $msg .= "{$oldKasbonSettledCount} kasbon lama (Rp " . number_format($oldKasbonSettledAmount, 0, ',', '.') . ") ikut dilunasi. ";
            }
            if ($newDepositTotal > 0) {
                $msg .= "Kelebihan bayar +Rp " . number_format($newDepositTotal, 0, ',', '.') . " masuk Saldo Deposit. ";
            }
            if ($kasbonCount > 0) {
                $msg .= "{$kasbonCount} transaksi dicatat sebagai Kasbon/Piutang.";
            }

            return back()->with('success', trim($msg));
        } catch (\Exception $e) {
            DB::rollBack();
            foreach ($uploadedProofPaths as $p) {
                \App\Services\ProofUploadService::deleteProof($p);
            }
            return back()->with('error', 'Gagal menyelesaikan pengiriman driver: ' . $e->getMessage());
        }
    }

    /**
     * Endpoint mandiri untuk kasir mencatat deposit pelanggan di luar pengiriman driver.
     */
    public function storeCustomerDeposit(\Illuminate\Http\Request $request): RedirectResponse
    {
        $request->validate([
            'customer_id'    => 'required|integer|exists:customers,id',
            'amount'         => 'required|numeric|min:1',
            'payment_method' => 'required|string',
            'notes'          => 'nullable|string|max:255',
        ]);

        try {
            $businessId = Auth::user()->business_id;
            $branchId = app(\App\Support\BranchContext::class)->requireBranchId();

            CustomerDepositService::addDeposit(
                $businessId,
                $branchId,
                (int) $request->customer_id,
                (float) $request->amount,
                $request->payment_method,
                null,
                $request->notes,
                Auth::id()
            );

            \App\Support\BranchCache::flush($businessId);

            return back()->with('success', 'Deposit pelanggan sebesar Rp ' . number_format($request->amount, 0, ',', '.') . ' berhasil disimpan.');
        } catch (\Exception $e) {
            return back()->with('error', 'Gagal mencatat deposit pelanggan: ' . $e->getMessage());
        }
    }

    /**
     * Mengecek apakah transaksi sudah memiliki entri CashFlow income non-deposit
     * (lintas cabang) untuk menjamin idempotency pelunasan.
     */
    private function hasNonDepositIncomeCashFlow(int $businessId, int $transactionId): bool
    {
        return CashFlow::withoutGlobalScope('branch')
            ->where('business_id', $businessId)
            ->where('type', 'income')
            ->where(function ($q) use ($transactionId) {
                $q->where('reference_id', (string) $transactionId)
                  ->orWhere('reference_id', 'TX-' . $transactionId);
            })
            ->where(function ($q) {
                $q->whereNull('flow_type')
                  ->orWhere('flow_type', '!=', 'customer_deposit');
            })
            ->exists();
    }

    /**
     * Melunasi satu transaksi (kasbon lama atau order trip) dengan satu metode
     * atau split payment (2 metode berbeda) tanpa melanggar invarian CashFlow tunggal per transaksi.
     */
    private function settleDeliveryTransactionWithBuckets(
        Transaction $tx,
        int $businessId,
        ?int $activeBranchId,
        int $categoryId,
        string $method1,
        string $method2,
        float $from1,
        float $from2,
        string $dateMode,
        ?string $proofPath1,
        ?string $proofPath2,
        string $noteAppend,
        string $descBase,
        bool $markDelivered
    ): void {
        $wasAlreadyPaid = ($tx->payment_status === 'paid');
        $isSplitTx = ($from1 > 0.001 && $from2 > 0.001 && $method2 !== '');

        if (!$isSplitTx) {
            $effectiveMethod = ($from1 <= 0.001 && $method2 !== '') ? $method2 : $method1;
            $isCash = $effectiveMethod === 'cash';
            $settlementDate = (!$isCash && $dateMode === 'nota_date')
                ? Carbon::parse($tx->transaction_date)->startOfDay()
                : now();

            \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
                (int) $tx->business_id,
                $activeBranchId ? (int) $activeBranchId : null,
                $settlementDate
            );

            $updateData = [
                'payment_status'            => 'paid',
                'initial_payment_method'    => $tx->initial_payment_method ?: ($tx->payment_method ?: 'kasbon'),
                'settlement_payment_method' => $effectiveMethod,
                'settled_at'                => now(),
                'payment_method'            => $effectiveMethod,
            ];
            if ($markDelivered) {
                $updateData['order_status'] = 'delivered';
                $updateData['delivery_status'] = 'delivered';
                $updateData['delivered_at'] = now();
            }
            $chosenProof = ($effectiveMethod === $method2 && $proofPath2) ? $proofPath2 : ($proofPath1 ?: $proofPath2);
            if ($chosenProof) {
                $updateData['payment_proof'] = $chosenProof;
            }
            if ($noteAppend !== '') {
                $updateData['notes'] = ($tx->notes ? $tx->notes . ' | ' : '') . $noteAppend;
            }
            $tx->update($updateData);

            $payable = round((float) $tx->effective_payable_amount, 2);
            if (!$wasAlreadyPaid && $payable > 0 && !$this->hasNonDepositIncomeCashFlow((int) $tx->business_id, (int) $tx->id)) {
                $desc = $descBase;
                if (!$isCash && $dateMode === 'nota_date') {
                    $desc .= ' [Koreksi Nota Tgl ' . Carbon::parse($tx->transaction_date)->format('d/m/Y') . ']';
                }

                CashFlow::create([
                    'business_id'    => $tx->business_id,
                    'branch_id'      => $activeBranchId,
                    'type'           => 'income',
                    'flow_type'      => 'debt_settlement',
                    'reference_type' => 'transaction',
                    'category_id'    => $categoryId,
                    'payment_method' => $effectiveMethod,
                    'funding_source' => $isCash ? 'drawer' : 'owner',
                    'affects_drawer' => $isCash ? 1 : 0,
                    'amount'         => $payable,
                    'description'    => $desc,
                    'date'           => $settlementDate,
                    'reference_id'   => $tx->id,
                    'created_by'     => Auth::id(),
                ]);
            }

            return;
        }

        // Split payment pada 1 nota: porsi $from1 ($method1) dicatat via Deposit -> langsung dipakai melunasi sebagian nota,
        // lalu sisa $from2 ($method2) dicatat sebagai 1 baris CashFlow debt_settlement.
        $isCash1 = $method1 === 'cash';
        $isCash2 = $method2 === 'cash';
        $date1 = (!$isCash1 && $dateMode === 'nota_date')
            ? Carbon::parse($tx->transaction_date)->startOfDay()
            : now();
        $date2 = (!$isCash2 && $dateMode === 'nota_date')
            ? Carbon::parse($tx->transaction_date)->startOfDay()
            : now();

        \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
            (int) $tx->business_id,
            $activeBranchId ? (int) $activeBranchId : null,
            $date1
        );
        \App\Services\Accounting\AccountingPeriodGuard::ensurePeriodOpen(
            (int) $tx->business_id,
            $activeBranchId ? (int) $activeBranchId : null,
            $date2
        );

        $newDepositUsed = round((float) ($tx->deposit_used ?? 0.0), 2);
        $newNetPayable = round((float) $tx->effective_payable_amount, 2);

        if (!$wasAlreadyPaid && !$this->hasNonDepositIncomeCashFlow((int) $tx->business_id, (int) $tx->id)) {
            CustomerDepositService::addDeposit(
                $businessId,
                $activeBranchId,
                (int) $tx->customer_id,
                $from1,
                $method1,
                $tx->id,
                'Split payment (' . strtoupper($method1) . ') pelunasan #' . $tx->id,
                Auth::id(),
                $date1
            );

            $actualUsed = CustomerDepositService::useDeposit(
                $businessId,
                $activeBranchId,
                (int) $tx->customer_id,
                $from1,
                $tx->id,
                Auth::id(),
                'Pelunasan Split Payment (' . strtoupper($method1) . ') #' . str_pad($tx->id, 6, '0', STR_PAD_LEFT)
            );

            $newDepositUsed = round($newDepositUsed + $actualUsed, 2);
            $newNetPayable = max(0.0, round((float) $tx->total_amount - $newDepositUsed, 2));

            $desc = $descBase . ' [Split ' . strtoupper($method1) . ' + ' . strtoupper($method2) . ']';
            if (!$isCash2 && $dateMode === 'nota_date') {
                $desc .= ' [Koreksi Nota Tgl ' . Carbon::parse($tx->transaction_date)->format('d/m/Y') . ']';
            }

            if ($from2 > 0.001) {
                CashFlow::create([
                    'business_id'    => $tx->business_id,
                    'branch_id'      => $activeBranchId,
                    'type'           => 'income',
                    'flow_type'      => 'debt_settlement',
                    'reference_type' => 'transaction',
                    'category_id'    => $categoryId,
                    'payment_method' => $method2,
                    'funding_source' => $isCash2 ? 'drawer' : 'owner',
                    'affects_drawer' => $isCash2 ? 1 : 0,
                    'amount'         => $from2,
                    'description'    => $desc,
                    'date'           => $date2,
                    'reference_id'   => $tx->id,
                    'created_by'     => Auth::id(),
                ]);
            }
        }

        $updateData = [
            'deposit_used'              => $newDepositUsed,
            'net_payable_amount'        => $newNetPayable,
            'payment_status'            => 'paid',
            'initial_payment_method'    => $tx->initial_payment_method ?: ($tx->payment_method ?: 'kasbon'),
            'settlement_payment_method' => $method2,
            'settled_at'                => now(),
            'payment_method'            => $method2,
        ];
        if ($markDelivered) {
            $updateData['order_status'] = 'delivered';
            $updateData['delivery_status'] = 'delivered';
            $updateData['delivered_at'] = now();
        }
        $chosenProof = $proofPath2 ?: $proofPath1;
        if ($chosenProof) {
            $updateData['payment_proof'] = $chosenProof;
        }
        if ($noteAppend !== '') {
            $updateData['notes'] = ($tx->notes ? $tx->notes . ' | ' : '') . $noteAppend;
        }
        $tx->update($updateData);
    }
}
