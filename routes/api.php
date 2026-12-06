<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ExpenseSyncController;
use App\Http\Controllers\Api\V1\AcsCashDrawerSyncController;
use App\Http\Controllers\Api\V1\AcsTripConfirmationSyncController;
use App\Http\Controllers\Api\V1\WhatsappReportController;
use App\Http\Controllers\Api\V1\Kasir\PosApiController;
use App\Http\Controllers\Api\V1\Auth\LoginApiController; // [TAMBAHAN BARU]
use App\Http\Controllers\Api\V1\AiOrderWebhookController;

Route::prefix('v1')->group(function () {

    // ==============================================================
    // RUTE WEBHOOK FONNTE (AI ORDER RECEIVER)
    // ==============================================================
    Route::post('/webhook/fonnte', [AiOrderWebhookController::class, 'handle'])->name('webhook.fonnte');

    // Rute Publik / Shared Secret Sync (Tidak butuh Sanctum session, diamankan token)
    Route::post('/sync/salary', [ExpenseSyncController::class, 'storeFromAttendance']);
    Route::post('/sync/salary/revoke', [ExpenseSyncController::class, 'revokeFromAttendance']);
    Route::get('/sync/acs/drawer-summary', [AcsCashDrawerSyncController::class, 'getDrawerSummary'])->name('sync.acs.drawer_summary');
    Route::post('/sync/acs/shift-closing', [AcsCashDrawerSyncController::class, 'storeShiftClosing'])->name('sync.acs.shift_closing');
    Route::post('/sync/acs/trip-confirmation', [AcsTripConfirmationSyncController::class, 'store'])->name('sync.acs.trip_confirmation');
    Route::get('/whatsapp-report', [WhatsappReportController::class, 'generateDailyReport']);

    // [RUTE BARU UNTUK SHORTCUT PENGINGAT KASBON]
    Route::get('/whatsapp-kasbon-reminder', [WhatsappReportController::class, 'checkKasbonLimit']);

    // ==============================================================
    // RUTE AUTENTIKASI MOBILE
    // ==============================================================
    Route::post('/login', [LoginApiController::class, 'login']);
    Route::post('/login/google', [LoginApiController::class, 'googleLogin']);


    // ==============================================================
    // Rute Khusus Aplikasi Mobile Kasir (Android) - WAJIB LOGIN & BRANCH CONTEXT
    // ==============================================================
    Route::middleware(['auth:sanctum', 'branch.context'])->group(function () {

        // Rute Logout
        Route::post('/logout', [LoginApiController::class, 'logout']);

        Route::prefix('kasir')->name('api.kasir.')->group(function () {
            // Antrean Pesanan AI Mobile (Tervalidasi per cabang aktif)
            Route::get('/ai-orders', [AiOrderWebhookController::class, 'getValidatedOrders'])->name('ai_orders');
            Route::post('/ai-orders/{id}/processed', [AiOrderWebhookController::class, 'markAsProcessed'])->name('ai_orders.processed');
            Route::post('/ai-orders/{id}/cancel', [AiOrderWebhookController::class, 'cancelOrder'])->name('ai_orders.cancel');

            Route::get('/pos-data', [PosApiController::class, 'getPosData'])->name('pos_data');
            Route::post('/order', [PosApiController::class, 'storeOrder'])->name('store_order');
            Route::get('/orders/delivery', [PosApiController::class, 'getDeliveryOrders'])->name('delivery_orders');
            Route::post('/orders/assign-driver', [PosApiController::class, 'assignDriver'])->name('assign_driver');
            Route::post('/orders/confirm-payment', [PosApiController::class, 'confirmPayment'])->name('confirm_payment');
        });
    });
});
