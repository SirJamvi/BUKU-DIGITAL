<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\CustomerController; // Pastikan ini ada
use App\Http\Controllers\Admin\CustomerDepositController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\FinancialController;
use App\Http\Controllers\Admin\InventoryController;
use App\Http\Controllers\Admin\TransactionController;
use App\Http\Controllers\Admin\FundAllocationController;
use App\Http\Controllers\Admin\BusinessIntelligenceController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\Admin\ProofAuditController;

// Dashboard
Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
Route::get('/dashboard/branch-comparison', [DashboardController::class, 'branchComparisonJson'])->name('dashboard.branch-comparison');
Route::get('/dashboard/transaction-matrix', [DashboardController::class, 'transactionMatrixJson'])->name('dashboard.transaction-matrix');
Route::get('/dashboard/transaction-drilldown', [DashboardController::class, 'transactionDrilldownJson'])->name('dashboard.transaction-drilldown');
Route::get('/', [DashboardController::class, 'index'])->name('index');

// Master Data & Manajemen
Route::resource('categories', CategoryController::class)->except(['show']);
Route::resource('products', ProductController::class);

// Manajemen Cabang
Route::patch('branches/{branch}/toggle-active', [\App\Http\Controllers\Admin\BranchController::class, 'toggleActive'])
    ->name('branches.toggle-active');
Route::resource('branches', \App\Http\Controllers\Admin\BranchController::class)->except(['destroy']);

// --- Update Bagian User ---
// PENTING: Taruh rute kustom (toggle-status) SEBELUM Route::resource
Route::patch('users/{user}/toggle-status', [UserController::class, 'toggleStatus'])
    ->name('users.toggle-status');

Route::resource('users', UserController::class)->except(['show']);
// ---------------------------

Route::resource('suppliers', SupplierController::class)->except(['show']);
Route::resource('transactions', TransactionController::class)->except(['create', 'store', 'destroy']);
Route::put('transactions/{transaction}/mark-as-paid', [TransactionController::class, 'markAsPaid'])->name('transactions.markAsPaid');
Route::delete('transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');

// --- Update Bagian Customer ---
// PENTING: Taruh rute kustom (toggle-status) SEBELUM Route::resource
Route::patch('customers/{customer}/toggle-status', [CustomerController::class, 'toggleStatus'])
    ->name('customers.toggle-status');

Route::resource('customers', CustomerController::class)
    ->except(['create', 'store', 'destroy']);

// Deposit Pelanggan (Input Admin / Saldo Awal, Void Contra-Entry & Koreksi 1 Langkah)
Route::prefix('deposits')->name('deposits.')->group(function () {
    Route::get('/', [CustomerDepositController::class, 'index'])->name('index');
    Route::post('/', [CustomerDepositController::class, 'store'])->name('store');
    Route::post('/{depositLog}/reverse', [CustomerDepositController::class, 'reverse'])->name('reverse');
    Route::post('/{depositLog}/correct', [CustomerDepositController::class, 'correct'])->name('correct');
});
// ------------------------------

Route::resource('expense-categories', \App\Http\Controllers\Admin\ExpenseCategoryController::class)->only(['store']);

// Financial & Expenses - DIJADIKAN SATU
Route::prefix('financial')->name('financial.')->group(function () {
    Route::get('/capital', [FinancialController::class, 'capital'])->name('capital.index');
    Route::post('/capital', [FinancialController::class, 'storeCapital'])->name('capital.store');
    Route::post('/closing', [FinancialController::class, 'processClosing'])->name('closing.process');

    Route::get('/', [FinancialController::class, 'index'])->name('index');
    Route::get('/branch-closings', [FinancialController::class, 'branchClosings'])->name('branch-closings');
    Route::post('/branch-closings/{closing}/reopen', [FinancialController::class, 'reopenBranchClosing'])->name('branch-closings.reopen');
    Route::get('/shift-closings', [FinancialController::class, 'shiftClosings'])->name('shift-closings.index');
    Route::get('/cash-flow', [FinancialController::class, 'cashFlow'])->name('cash-flow');
    Route::get('/expenses', [FinancialController::class, 'expenses'])->name('expenses');
    Route::get('/roi-analysis', [FinancialController::class, 'roiAnalysis'])->name('roi-analysis');

    // Rute untuk menambah pengeluaran
    Route::get('/expenses/create', [FinancialController::class, 'createExpense'])->name('expenses.create');
    Route::post('/expenses', [FinancialController::class, 'storeExpense'])->name('expenses.store');

    // Rute untuk edit, update, dan delete pengeluaran
    Route::get('/expenses/{expense}/edit', [FinancialController::class, 'editExpense'])->name('expenses.edit');
    Route::put('/expenses/{expense}', [FinancialController::class, 'updateExpense'])->name('expenses.update');
    Route::delete('/expenses/{expense}', [FinancialController::class, 'destroyExpense'])->name('expenses.destroy');
    Route::get('expenses/export/excel', [FinancialController::class, 'exportExcel'])->name('expenses.export.excel');
    Route::get('expenses/export/pdf', [FinancialController::class, 'exportPdf'])->name('expenses.export.pdf');

    // Rute untuk mengelola kategori pengeluaran dari modal
    Route::post('/expense-categories', [FinancialController::class, 'storeExpenseCategory'])->name('expense_categories.store');

    // Rute baru untuk inisialisasi data finansial
    Route::post('/initialize-data', [FinancialController::class, 'initializeFinancialData'])->name('initialize-data');

    // Rute baru untuk proses tutup buku / sinkronisasi profit
    Route::post('/process-monthly-closing', [FinancialController::class, 'processMonthlyClosing'])->name('process-monthly-closing');
});

// Audit Bukti Transaksi & Pengeluaran Kasir
Route::prefix('proof-audit')->name('proof-audit.')->group(function () {
    Route::get('/', [ProofAuditController::class, 'index'])->name('index');
    Route::post('/verify-expense/{expense}', [ProofAuditController::class, 'verifyExpense'])->name('verify-expense');
    Route::post('/unverify-expense/{expense}', [ProofAuditController::class, 'unverifyExpense'])->name('unverify-expense');
    Route::post('/verify-payment/{transaction}', [ProofAuditController::class, 'verifyPayment'])->name('verify-payment');
    Route::post('/unverify-payment/{transaction}', [ProofAuditController::class, 'unverifyPayment'])->name('unverify-payment');
});

// Inventory
Route::prefix('inventory')->name('inventory.')->group(function () {
    Route::get('/', [InventoryController::class, 'index'])->name('index');
    Route::get('/add-stock', [InventoryController::class, 'addStock'])->name('add_stock');
    Route::post('/add-stock', [InventoryController::class, 'storeStock'])->name('store_stock');
    Route::get('/stock-movements', [InventoryController::class, 'stockMovements'])->name('stock-movements');
    Route::get('/stock-opname', [InventoryController::class, 'stockOpname'])->name('stock-opname');
    Route::post('/stock-opname', [InventoryController::class, 'processStockOpname'])->name('process-stock-opname');
});

// Reports
Route::prefix('reports')->name('reports.')->group(function () {
    Route::get('/', [ReportController::class, 'index'])->name('index');
    Route::get('/sales', [ReportController::class, 'sales'])->name('sales');
    Route::get('/financial', [ReportController::class, 'financial'])->name('financial');
    Route::get('/inventory', [ReportController::class, 'inventory'])->name('inventory');
    Route::get('/financial/export/pdf', [ReportController::class, 'exportFinancialPdf'])->name('financial.export.pdf');
    Route::get('/financial/export/excel', [ReportController::class, 'exportFinancialExcel'])->name('financial.export.excel');
});

// Settings
Route::prefix('settings')->name('settings.')->group(function () {
    Route::get('/', [SettingsController::class, 'index'])->name('index');
    Route::get('/profile', [SettingsController::class, 'profile'])->name('profile');
    Route::put('/profile', [SettingsController::class, 'updateProfile'])->name('profile.update');
    Route::get('/system', [SettingsController::class, 'system'])->name('system');
    Route::put('/system', [SettingsController::class, 'updateSystem'])->name('system.update');
});

// Business Intelligence
Route::get('/business-intelligence', [BusinessIntelligenceController::class, 'index'])->name('bi.index');

// Fund Allocation
Route::prefix('fund-allocation')->name('fund-allocation.')->group(function () {
    Route::get('/', [FundAllocationController::class, 'index'])->name('index');
    Route::get('/settings', [FundAllocationController::class, 'settings'])->name('settings');
    Route::put('/settings', [FundAllocationController::class, 'updateSettings'])->name('settings.update');
    Route::get('/history', [FundAllocationController::class, 'history'])->name('history');
    Route::post('/process', [FundAllocationController::class, 'processAllocation'])->name('process');
    Route::post('/settings/store', [FundAllocationController::class, 'storeSetting'])->name('settings.store');
    Route::delete('/settings/{setting}', [FundAllocationController::class, 'destroySetting'])->name('settings.destroy');
});