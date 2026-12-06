<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DriverTripConfirmation;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AcsTripConfirmationSyncController extends Controller
{
    /**
     * Endpoint Sinkronisasi Konfirmasi Keberangkatan & Terpal Driver dari ACS (attendance-management).
     * Route: POST /api/v1/sync/acs/trip-confirmation
     */
    public function store(Request $request): JsonResponse
    {
        if (!$this->verifyAuthorization($request)) {
            Log::warning('ACS Sync Trip Confirmation: Akses ditolak dari IP: ' . $request->ip());
            return response()->json([
                'status'  => 'error',
                'message' => 'Unauthorized: Invalid or missing X-Sync-Secret / X-ACS-Key header.',
            ], 401);
        }

        $validated = $request->validate([
            'business_id'           => 'nullable|integer',
            'branch_id'             => 'nullable|integer',
            'driver_id'             => 'nullable|integer',
            'delivery_trip_code'    => 'required|string|max:64',
            'trip_date'             => 'required|date_format:Y-m-d',
            'pos_created_at'        => 'nullable|date',
            'confirmed_at'          => 'required|date',
            'prep_duration_minutes' => 'required|integer|min:0',
            'sla_status'            => 'required|string|in:on_time,late',
            'is_tarpaulin_required' => 'required|boolean',
            'tarpaulin_checked'     => 'required|boolean',
            'photo_url'             => 'nullable|string|max:500',
            'order_count'           => 'nullable|integer|min:1',
            'total_balls'           => 'nullable|integer|min:0',
            'notes'                 => 'nullable|string|max:500',
        ]);

        try {
            $record = DriverTripConfirmation::updateOrCreate(
                ['delivery_trip_code' => $validated['delivery_trip_code']],
                [
                    'business_id'           => $validated['business_id'] ?? null,
                    'branch_id'             => $validated['branch_id'] ?? null,
                    'driver_id'             => $validated['driver_id'] ?? null,
                    'trip_date'             => $validated['trip_date'],
                    'pos_created_at'        => !empty($validated['pos_created_at'])
                        ? Carbon::parse($validated['pos_created_at'])->setTimezone('Asia/Jakarta')
                        : null,
                    'confirmed_at'          => Carbon::parse($validated['confirmed_at'])->setTimezone('Asia/Jakarta'),
                    'prep_duration_minutes' => (int) $validated['prep_duration_minutes'],
                    'sla_status'            => $validated['sla_status'],
                    'is_tarpaulin_required' => (bool) $validated['is_tarpaulin_required'],
                    'tarpaulin_checked'     => (bool) $validated['tarpaulin_checked'],
                    'photo_url'             => $validated['photo_url'] ?? null,
                    'order_count'           => (int) ($validated['order_count'] ?? 1),
                    'total_balls'           => (int) ($validated['total_balls'] ?? 0),
                    'notes'                 => $validated['notes'] ?? null,
                ]
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Konfirmasi keberangkatan trip driver berhasil disinkronkan.',
                'data'    => $record,
            ], 200);
        } catch (\Throwable $e) {
            Log::error('ACS Sync Error saat simpan trip confirmation: ' . $e->getMessage(), [
                'trip_code' => $validated['delivery_trip_code'],
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Gagal menyimpan sinkronisasi konfirmasi trip: ' . $e->getMessage(),
            ], 500);
        }
    }

    protected function verifyAuthorization(Request $request): bool
    {
        $serverKey = config('services.sync.secret') ?: env('ACS_SYNC_SECRET_KEY') ?: env('SYNC_SECRET_KEY');

        if (empty($serverKey)) {
            Log::emergency('ACS Sync: SYNC_SECRET_KEY / ACS_SYNC_SECRET_KEY belum dikonfigurasi di environment server!');
            return false;
        }

        $incomingSecret = $request->header('X-Sync-Secret')
            ?: $request->header('X-ACS-Key')
            ?: $request->bearerToken();

        return !empty($incomingSecret) && hash_equals((string) $serverKey, (string) $incomingSecret);
    }
}
