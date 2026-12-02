<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\FinancialService;
use App\Models\CapitalTracking;
use App\Models\CashFlow;
use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use App\Exports\ExpensesExport;
use Maatwebsite\Excel\Facades\Excel;
use Barryvdh\DomPDF\Facade\Pdf;

class FinancialController extends Controller
{
    use AuthorizesRequests;

    protected FinancialService $financialService;

    public function __construct(FinancialService $financialService)
    {
        $this->financialService = $financialService;
    }

    // Menampilkan halaman utama Finansial
    public function index(): View
    {
        $financialSummary = $this->financialService->getFinancialSummary();
        
        // Tambahan untuk dropdown tahun dinamis
        $currentYear = now()->year;
        $startYear = 2020; // Tahun awal bisnis atau bisa disesuaikan
        $years = range($currentYear + 1, $startYear); // Dari tahun depan sampai tahun awal
        
        // Daftar bulan
        $months = [
            '01' => 'Januari',
            '02' => 'Februari', 
            '03' => 'Maret',
            '04' => 'April',
            '05' => 'Mei',
            '06' => 'Juni',
            '07' => 'Juli',
            '08' => 'Agustus',
            '09' => 'September',
            '10' => 'Oktober',
            '11' => 'November',
            '12' => 'Desember'
        ];
        
        return view('admin.financial.index', compact('financialSummary', 'years', 'months'));
    }

    // Menampilkan halaman Laporan Pengeluaran (Daftar) dengan filter
    public function expenses(Request $request): View
    {
        // Query dasar untuk pengeluaran, pastikan relasi di-load dengan `with()`
        $query = CashFlow::where('type', 'expense')->with('category', 'createdBy');
        
        // Terapkan filter tanggal jika ada input dari user
        if ($request->filled('start_date')) {
            $query->whereDate('date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('date', '<=', $request->end_date);
        }
        if ($request->filled('flow_type')) {
            $query->where('flow_type', $request->flow_type);
        }
        if ($request->filled('funding_source')) {
            $query->where('funding_source', $request->funding_source);
        }
        
        // Ambil data dengan paginasi
        $expenses = $query->latest('date')->latest('id')->paginate(10)->withQueryString();
        $categories = ExpenseCategory::all();
        
        return view('admin.financial.expenses', compact('expenses', 'categories'));
    }

    // Menampilkan halaman form untuk mencatat pengeluaran baru
    public function createExpense(): View
    {
        // 1. Ambil kategori pengeluaran
        $categories = ExpenseCategory::where('business_id', Auth::user()->business_id)
                                     ->orderBy('name')
                                     ->get();
        
        // 2. [BARU] Ambil metode pembayaran dari Service (Database)
        $paymentMethods = $this->financialService->getPaymentMethods();
        
        // 3. Kirim kedua data tersebut ke View
        return view('admin.financial.create_expense', compact('categories', 'paymentMethods'));
    }

    // Menyimpan data pengeluaran baru
    public function storeExpense(Request $request): RedirectResponse
    {
        $request->validate([
            'category_name'  => 'required|string|max:191',
            'amount'         => 'required|numeric|min:1',
            'description'    => 'required|string|max:500',
            'date'           => 'required|date',
            
            // [BARU] Validasi Payment Method: Wajib diisi & harus ada di kolom 'slug' tabel payment_methods
            'payment_method' => 'required|exists:payment_methods,slug',
            'funding_source' => 'nullable|string|in:drawer,owner,external',
            'receipt_image'  => 'nullable|file|mimes:jpeg,png,jpg,webp,pdf|max:10240',
        ]);
        
        $payload = $request->all();
        if ($request->hasFile('receipt_image')) {
            $payload['receipt_image'] = \App\Services\ProofUploadService::uploadReceipt($request->file('receipt_image'));
        }

        $this->financialService->createExpense($payload);
        return redirect()->route('admin.financial.expenses')->with('success', 'Data pengeluaran berhasil disimpan.');
    }

    // Menyimpan kategori pengeluaran baru dari modal
    public function storeExpenseCategory(Request $request): RedirectResponse
    {
        $request->validate([
            'name'          => 'required|string|max:191',
            'type'          => 'nullable|string',
            'category_type' => 'nullable|string|in:HPP,Operasional,Piutang Karyawan,Non-usaha',
        ]);
        
        $this->financialService->createExpenseCategory($request->all());
        return back()->with('success', 'Kategori pengeluaran baru berhasil ditambahkan.');
    }

    /**
     * Menangani ekspor data pengeluaran ke Excel.
     */
    public function exportExcel(Request $request)
    {
        $query = CashFlow::where('type', 'expense')->with('category', 'createdBy');
        
        // Terapkan filter yang sama dari request
        if ($request->filled('start_date')) {
            $query->whereDate('date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('date', '<=', $request->end_date);
        }
        
        // Ambil semua data yang cocok (tanpa paginasi)
        $expenses = $query->latest('date')->get();
        
        $fileName = 'laporan-pengeluaran-' . now()->format('d-m-Y') . '.xlsx';
        return Excel::download(new ExpensesExport($expenses), $fileName);
    }

    /**
     * Menangani ekspor data pengeluaran ke PDF.
     */
    public function exportPdf(Request $request)
    {
        $query = CashFlow::where('type', 'expense')->with('category', 'createdBy');
        
        // Terapkan filter yang sama dari request
        if ($request->filled('start_date')) {
            $query->whereDate('date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('date', '<=', $request->end_date);
        }
        
        // Ambil semua data yang cocok (tanpa paginasi)
        $expenses = $query->latest('date')->get();
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $totalExpense = (float) $expenses->sum('amount');
        
        // Load view PDF dengan data
        $pdf = Pdf::loadView('admin.financial.expenses_pdf', compact('expenses', 'startDate', 'endDate', 'totalExpense'));
        
        $fileName = 'laporan-pengeluaran-' . now()->format('d-m-Y') . '.pdf';
        return $pdf->download($fileName);
    }
    
    public function cashFlow(Request $request): View
    {
        $query = CashFlow::where('business_id', Auth::user()->business_id)
            ->with(['category', 'createdBy']);

        if ($request->filled('start_date')) {
            $query->whereDate('date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('date', '<=', $request->end_date);
        }
        if ($request->filled('flow_type')) {
            $query->where('flow_type', $request->flow_type);
        }
        if ($request->filled('funding_source')) {
            $query->where('funding_source', $request->funding_source);
        }

        $cashFlows = $query->latest('date')->latest('id')->paginate(20)->withQueryString();
        return view('admin.financial.cash-flow', compact('cashFlows'));
    }

    public function roiAnalysis(): View
    {
        $roiData = $this->financialService->getRoiAnalysis();
        return view('admin.financial.roi-analysis', compact('roiData'));
    }

    /**
     * Menampilkan halaman untuk mengatur modal.
     */
    public function capital(): View
    {
        $capital = CapitalTracking::where('business_id', Auth::user()->business_id)->first();
        return view('admin.financial.capital', compact('capital'));
    }

    /**
     * Menyimpan data modal.
     */
    public function storeCapital(Request $request): RedirectResponse
    {
        $request->validate(['initial_capital' => 'required|numeric|min:0']);
        $this->financialService->storeOrUpdateCapital($request->all());
        return redirect()->route('admin.financial.index')->with('success', 'Modal berhasil disimpan.');
    }

    /**
     * Memproses permintaan tutup buku bulanan.
     */
    public function processMonthlyClosing(Request $request): RedirectResponse
    {
        // Validasi untuk menerima bulan dan tahun terpisah atau period langsung
        $request->validate([
            'period' => 'required_without_all:month,year|date_format:Y-m',
            'month' => 'required_without:period|string|size:2',
            'year' => 'required_without:period|integer|min:2020|max:' . (now()->year + 1),
        ]);
        
        try {
            // Jika ada month dan year terpisah, gabungkan menjadi period
            if ($request->has('month') && $request->has('year')) {
                $period = $request->input('year') . '-' . $request->input('month');
            } else {
                $period = $request->input('period');
            }

            $date = \Carbon\Carbon::createFromFormat('Y-m', $period);
            $month = $date->month;
            $year = $date->year;
            $businessId = Auth::user()->business_id;
            $branchContext = app(\App\Support\BranchContext::class);

            if (!$branchContext->isConsolidated()) {
                $branchId = $branchContext->requireBranchId();
                $this->financialService->computeBranchClosing($businessId, $branchId, $month, $year, Auth::id(), null, false);
                return redirect()->route('admin.financial.branch-closings')->with('success', 'Tutup buku cabang berhasil diproses.');
            }
            
            $this->financialService->processMonthlyClosing($period, $businessId, Auth::id());
            return redirect()->route('admin.fund-allocation.index')->with('success', 'Proses tutup buku konsolidasi berhasil. Laba bersih siap dialokasikan.');
        } catch (\Exception $e) {
            return back()->with('error', 'Gagal memproses tutup buku: ' . $e->getMessage());
        }
    }

    /**
     * Memproses permintaan tutup buku (alias untuk processMonthlyClosing).
     * Method ini ditambahkan untuk kompatibilitas dengan route yang sudah ada.
     */
    public function processClosing(Request $request): RedirectResponse
    {
        // Validasi input - bisa berupa period (Y-m), month+year terpisah, atau tanggal lengkap
        $request->validate([
            'period' => 'sometimes|required|date_format:Y-m',
            'month' => 'sometimes|required|string|size:2',
            'year' => 'sometimes|required|integer|min:2020|max:' . (now()->year + 1),
            'closing_date' => 'sometimes|required|date',
        ]);
        
        try {
            // Jika ada parameter month dan year terpisah
            if ($request->has('month') && $request->has('year')) {
                $period = $request->input('year') . '-' . $request->input('month');
            } elseif ($request->has('period')) {
                $period = $request->input('period');
            } elseif ($request->has('closing_date')) {
                $closingDate = \Carbon\Carbon::parse($request->input('closing_date'));
                $period = $closingDate->format('Y-m');
            } else {
                $period = now()->format('Y-m');
            }

            $date = \Carbon\Carbon::createFromFormat('Y-m', $period);
            $month = $date->month;
            $year = $date->year;
            $businessId = Auth::user()->business_id;
            $branchContext = app(\App\Support\BranchContext::class);
            $mode = $branchContext->getMode();

            \Illuminate\Support\Facades\Log::info("ProcessClosing initiated", [
                'mode'        => $mode,
                'period'      => $period,
                'business_id' => $businessId,
                'user_id'     => Auth::id(),
                'branch_id'   => $branchContext->getBranchId(),
            ]);

            if (!$branchContext->isConsolidated()) {
                $branchId = $branchContext->requireBranchId();
                $result = $this->financialService->computeBranchClosing($businessId, $branchId, $month, $year, Auth::id(), null, false);
                \Illuminate\Support\Facades\Log::info("ProcessClosing completed (Branch)", [
                    'branch_id' => $branchId,
                    'result'    => is_array($result) ? $result : ['id' => $result->id ?? null, 'net_profit' => $result->net_profit ?? null],
                ]);
                return redirect()->route('admin.financial.branch-closings')->with('success', 'Tutup buku cabang berhasil diproses.');
            }

            $result = $this->financialService->processMonthlyClosing($period, $businessId, Auth::id());
            \Illuminate\Support\Facades\Log::info("ProcessClosing completed (Consolidated)", [
                'result' => is_array($result) ? $result : ['id' => $result->id ?? null, 'net_profit' => $result->net_profit ?? null],
            ]);

            return redirect()->route('admin.fund-allocation.index')->with('success', 'Tutup buku konsolidasi berhasil diproses.');
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("ProcessClosing failed: " . $e->getMessage(), [
                'period' => $period ?? null,
                'error'  => $e->getMessage(),
            ]);
            return back()->with('error', 'Gagal memproses tutup buku: ' . $e->getMessage());
        }
    }

    /**
     * Menampilkan riwayat rekonsiliasi tutup buku bulanan per cabang.
     */
    public function branchClosings(Request $request): View
    {
        $businessId = Auth::user()->business_id;
        $context = app(\App\Support\BranchContext::class);

        $query = \App\Models\BranchMonthlyClosing::where('business_id', $businessId)
            ->with(['branch', 'closedBy']);

        if ($context->isBranch() && $context->getBranchId() !== null) {
            $query->where('branch_id', $context->getBranchId());
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('year')) {
            $query->where('period_year', $request->year);
        }
        if ($request->filled('month')) {
            $query->where('period_month', $request->month);
        }

        $closings = $query->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderBy('branch_id')
            ->paginate(15);

        $branches = \App\Models\Branch::where('business_id', $businessId)
            ->where('is_active', true)
            ->orderByDesc('is_main')
            ->orderBy('name')
            ->get();

        $availablePeriods = $this->financialService->getAvailablePeriodsForClosing();

        return view('admin.financial.branch_closings', compact('closings', 'branches', 'availablePeriods'));
    }

    /**
     * Membuka kembali periode tutup buku bulanan cabang (Reopen -> Draft).
     */
    public function reopenBranchClosing(Request $request, int $closing): RedirectResponse
    {
        $request->validate([
            'reason' => 'required|string|min:5|max:500',
        ]);

        try {
            $this->financialService->reopenBranchClosing($closing, $request->reason, Auth::id());
            \App\Support\BranchCache::flush(Auth::user()->business_id);

            return redirect()->route('admin.financial.branch-closings')
                ->with('success', 'Periode tutup buku cabang berhasil dibuka kembali (Draft).');
        } catch (\Exception $e) {
            return redirect()->route('admin.financial.branch-closings')
                ->with('error', 'Gagal membuka kembali tutup buku: ' . $e->getMessage());
        }
    }

    /**
     * Monitoring dan Rekap Riwayat Tutup Shift Kasir (Cashier Shift Closings).
     */
    public function shiftClosings(Request $request): View
    {
        $businessId = Auth::user()->business_id;
        $context = app(\App\Support\BranchContext::class);

        $query = \App\Models\CashierShiftClosing::where('business_id', $businessId)
            ->with(['branch', 'user', 'closedBy']);

        if ($context->isBranch() && $context->getBranchId() !== null) {
            $query->where('branch_id', $context->getBranchId());
        } elseif ($request->filled('branch_id')) {
            $query->where('branch_id', $request->branch_id);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('start_date')) {
            $query->whereDate('date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('date', '<=', $request->end_date);
        }

        if ($request->filled('variance_status')) {
            if ($request->variance_status === 'balanced') {
                $query->where('variance', 0);
            } elseif ($request->variance_status === 'over') {
                $query->where('variance', '>', 0);
            } elseif ($request->variance_status === 'short') {
                $query->where('variance', '<', 0);
            }
        }

        // Hitung 4 KPI Summary Cards terfilter secara matang di Controller SSOT
        $cloneTotal = clone $query;
        $totalClosings = $cloneTotal->count();
        $totalHandover = (float) $cloneTotal->sum('cash_handover_amount');

        $cloneShort = clone $query;
        $totalShort = (float) $cloneShort->where('variance', '<', 0)->sum('variance');

        $cloneOver = clone $query;
        $totalOver = (float) $cloneOver->where('variance', '>', 0)->sum('variance');

        $kpi = [
            'total_closings' => $totalClosings,
            'total_handover' => $totalHandover,
            'total_short'    => abs($totalShort),
            'total_over'     => $totalOver,
        ];

        $closings = $query->latest('date')->latest('closed_at')->paginate(15)->withQueryString();

        $branches = \App\Models\Branch::where('business_id', $businessId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $cashiers = \App\Models\User::where('business_id', $businessId)
            ->where(function ($q) {
                $q->where('role', 'kasir')->orWhereJsonContains('secondary_roles', 'kasir');
            })
            ->orderBy('name')
            ->get();

        // Tab Aktif & Audit Log Edit Transaksi (Before → After)
        $activeTab = $request->input('tab') === 'edit-logs' ? 'edit-logs' : 'shift';

        $editEditors = \App\Models\User::where('business_id', $businessId)
            ->where(function ($q) {
                $q->whereIn('role', ['kasir', 'admin'])
                  ->orWhereJsonContains('secondary_roles', 'kasir')
                  ->orWhereJsonContains('secondary_roles', 'admin');
            })
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        $editKpi = [
            'total_edits'     => 0,
            'kasir_edits'     => 0,
            'admin_edits'     => 0,
            'net_amount_diff' => 0.0,
        ];

        if (Schema::hasTable('transaction_edit_logs')) {
            $editQuery = \App\Models\TransactionEditLog::where('business_id', $businessId)
                ->with(['transaction', 'editor', 'branch']);

            if ($context->isBranch() && $context->getBranchId() !== null) {
                $editQuery->where('branch_id', $context->getBranchId());
            } elseif ($request->filled('edit_branch_id')) {
                $editQuery->where('branch_id', $request->edit_branch_id);
            }

            if ($request->filled('edit_user_id')) {
                $editQuery->where('edited_by', $request->edit_user_id);
            }

            if ($request->filled('editor_role') && in_array($request->editor_role, ['kasir', 'admin'], true)) {
                $editQuery->where('editor_role', $request->editor_role);
            }

            if ($request->filled('edit_start_date')) {
                $editQuery->whereDate('created_at', '>=', $request->edit_start_date);
            }
            if ($request->filled('edit_end_date')) {
                $editQuery->whereDate('created_at', '<=', $request->edit_end_date);
            }

            if ($request->filled('edit_search')) {
                $rawSearch = trim((string) $request->edit_search);
                $numericSearch = ltrim($rawSearch, '#');
                $editQuery->where(function ($q) use ($rawSearch, $numericSearch) {
                    if (ctype_digit($numericSearch) && $numericSearch !== '') {
                        $q->where('transaction_id', (int) $numericSearch);
                    }
                    $q->orWhere('edit_reason', 'LIKE', '%' . $rawSearch . '%')
                      ->orWhere('before_customer_name', 'LIKE', '%' . $rawSearch . '%')
                      ->orWhere('after_customer_name', 'LIKE', '%' . $rawSearch . '%');
                });
            }

            $editKpi['total_edits'] = (clone $editQuery)->count();
            $editKpi['kasir_edits'] = (clone $editQuery)->where('editor_role', 'kasir')->count();
            $editKpi['admin_edits'] = (clone $editQuery)->where('editor_role', 'admin')->count();
            $editKpi['net_amount_diff'] = (float) (clone $editQuery)->sum('amount_diff');

            $editLogs = $editQuery->latest('created_at')
                ->latest('id')
                ->paginate(15, ['*'], 'edit_logs_page')
                ->withQueryString();
            $editLogsCount = $editKpi['total_edits'];
        } else {
            $editLogs = new \Illuminate\Pagination\LengthAwarePaginator([], 0, 15, 1, [
                'path'     => $request->url(),
                'pageName' => 'edit_logs_page',
            ]);
            $editLogsCount = 0;
        }

        return view('admin.financial.shift_closings', compact(
            'closings',
            'kpi',
            'branches',
            'cashiers',
            'activeTab',
            'editLogs',
            'editKpi',
            'editEditors',
            'editLogsCount'
        ));
    }

    /**
     * Menampilkan form untuk mengedit data pengeluaran.
     */
    public function editExpense(CashFlow $expense): View
    {
        $this->authorize('update', $expense);
        
        // Ambil semua kategori pengeluaran untuk dropdown
        $categories = ExpenseCategory::where('business_id', Auth::user()->business_id)
                                     ->orderBy('name')
                                     ->get();
        
        // [BARU] Ambil metode pembayaran dari Service (Database)
        $paymentMethods = $this->financialService->getPaymentMethods();
        
        return view('admin.financial.edit_expense', compact('expense', 'categories', 'paymentMethods'));
    }

    /**
     * Memproses pembaruan data pengeluaran.
     */
    public function updateExpense(Request $request, CashFlow $expense): RedirectResponse
    {
        $this->authorize('update', $expense);
        
        $request->validate([
            'category_name'  => 'required|string|max:191',
            'amount'         => 'required|numeric|min:1',
            'description'    => 'required|string|max:500',
            'date'           => 'required|date',
            
            // [BARU] Validasi Payment Method: Wajib diisi & harus ada di kolom 'slug' tabel payment_methods
            'payment_method' => 'required|exists:payment_methods,slug',
            'funding_source' => 'nullable|string|in:drawer,owner,external',
        ]);

        $this->financialService->updateExpense($expense, $request->all());

        return redirect()->route('admin.financial.expenses')->with('success', 'Data pengeluaran berhasil diperbarui.');
    }

    /**
     * Menghapus data pengeluaran.
     */
    public function destroyExpense(CashFlow $expense): RedirectResponse
    {
        $this->authorize('delete', $expense);
        
        $this->financialService->deleteExpense($expense);
        
        return redirect()->route('admin.financial.expenses')->with('success', 'Data pengeluaran berhasil dihapus.');
    }

    /**
     * Menampilkan halaman untuk proses tutup buku dengan form.
     */
    public function showClosingForm(): View
    {
        $availablePeriods = $this->financialService->getAvailablePeriodsForClosing();
        return view('admin.financial.closing-form', compact('availablePeriods'));
    }

    /**
     * Mendapatkan data summary untuk periode tertentu (AJAX).
     */
    public function getClosingSummary(Request $request)
    {
        $request->validate(['period' => 'required|date_format:Y-m']);
        
        try {
            $summary = $this->financialService->getClosingSummaryForPeriod($request->input('period'));
            return response()->json([
                'success' => true,
                'data' => $summary
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 400);
        }
    }
}