<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Support\BranchCache;

class ExpenseSyncController extends Controller
{
    public function storeFromAttendance(Request $request)
    {
        // TODO-FASE-5: Enhance salary sync with branch mapping from attendance payload
        return app(\App\Support\BranchContext::class)->runUnscoped(function () use ($request) {
            return $this->storeFromAttendanceInternal($request);
        });
    }

    public function revokeFromAttendance(Request $request)
    {
        return app(\App\Support\BranchContext::class)->runUnscoped(function () use ($request) {
            return $this->revokeFromAttendanceInternal($request);
        });
    }

    protected function storeFromAttendanceInternal(Request $request)
    {
        // Ambil kunci dari CONFIG
        $serverKey = config('services.sync.secret');

        // 1. Validasi Keamanan
        if ($request->header('X-Sync-Secret') !== $serverKey) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        // 2. Validasi Data
        $request->validate([
            'user_id'        => 'required|integer',  // ID Driver / Karyawan
            'amount'         => 'required|numeric|min:0',
            'description'    => 'required|string|max:1000',
            'date'           => 'required|date',
            'reference_id'   => 'required|string|max:100',
            'payment_method' => 'nullable|string|max:50',
            'reference_type' => 'nullable|string|max:50',
            'branch_id'      => 'nullable|integer',
            'created_by'     => 'nullable|integer',
        ]);

        try {
            // 3. Ambil user pengirim untuk menentukan business_id dinamis
            $user = User::find($request->user_id);
            if (!$user || !$user->business_id) {
                return response()->json([
                    'message' => "User ID {$request->user_id} tidak ditemukan atau belum terafiliasi dengan unit bisnis."
                ], 422);
            }

            $businessId = (int) $user->business_id;

            // Tentukan branch_id dari payload (jika valid milik bisnis ini), staf, atau fallback ke cabang pusat
            $branchId = null;
            if ($request->filled('branch_id')) {
                $candidateBranchId = (int) $request->branch_id;
                $branchValid = \App\Models\Branch::where('id', $candidateBranchId)
                    ->where('business_id', $businessId)
                    ->exists();
                if ($branchValid) {
                    $branchId = $candidateBranchId;
                }
            }

            if (!$branchId) {
                $branchId = $user->branch_id
                    ?? $user->branches()->first()?->id
                    ?? \App\Models\Branch::where('business_id', $businessId)->where('is_main', true)->value('id');
            }

            // 4. Cari Kategori Gaji dinamis berdasarkan business_id (buat jika belum ada)
            $category = ExpenseCategory::where('business_id', $businessId)
                ->where('name', 'LIKE', '%Gaji%')
                ->first();

            if (!$category) {
                $categoryData = [
                    'business_id' => $businessId,
                    'name'        => 'Gaji Karyawan',
                    'type'        => 'Operasional',
                    'is_active'   => true,
                    'created_by'  => (int) $request->input('created_by', $request->user_id),
                ];

                if (Schema::hasColumn('expense_categories', 'category_type')) {
                    $categoryData['category_type'] = 'Operasional';
                }
                if (Schema::hasColumn('expense_categories', 'is_cogs')) {
                    $categoryData['is_cogs'] = false;
                }

                $category = ExpenseCategory::create($categoryData);
                Log::info("ℹ️ Kategori 'Gaji Karyawan' otomatis dibuat untuk Business ID {$businessId}");
            }

            $categoryId = $category->id;
            $rawRef = trim((string) $request->reference_id);
            $referenceId = (str_starts_with($rawRef, 'PAY-') || str_starts_with($rawRef, 'ATT-'))
                ? $rawRef
                : 'ATT-' . $rawRef;

            $rawMethod = Str::slug((string) $request->input('payment_method', 'transfer-bank'));
            $paymentMethod = match ($rawMethod) {
                'cash', 'tunai'             => 'cash',
                'dana'                      => 'dana',
                'transfer', 'transfer-bank' => 'transfer-bank',
                default                     => $rawMethod !== '' ? $rawMethod : 'transfer-bank',
            };

            // 5. Cegah Duplikasi berdasarkan reference_id (Idempotent)
            $existing = DB::table('cash_flow')
                ->where('reference_id', $referenceId)
                ->where('business_id', $businessId)
                ->first();

            if ($existing) {
                Log::info("ℹ️ Data sudah ada: {$referenceId}");
                return response()->json([
                    'message'      => 'Data already synced',
                    'id'           => $existing->id,
                    'reference_id' => $referenceId,
                ], 200);
            }

            // 6. Siapkan Payload Insert
            // Kebijakan Operasional: Gaji karyawan dibayarkan menggunakan dana eksternal / rekening bos setiap tgl 15 dan 30,
            // sehingga tetap tercatat sebagai beban operasional di laporan keuangan, namun TIDAK MEMOTONG uang fisik kas di laci kasir real-time.
            $insertData = [
                'business_id'    => $businessId,
                'branch_id'      => $branchId,
                'type'           => 'expense',
                'flow_type'      => 'salary_external',
                'category_id'    => $categoryId,
                'amount'         => $request->amount,
                'description'    => $request->description,
                'date'           => $request->date,
                'reference_id'   => $referenceId,
                'reference_type' => $request->input('reference_type', 'attendance_salary'),
                'payment_method' => $paymentMethod,
                'funding_source' => 'external',
                'affects_drawer' => 0,
                'created_by'     => (int) $request->input('created_by', $request->user_id),
                'created_at'     => now(),
                'updated_at'     => now(),
            ];

            // Tulis is_cogs jika kolom sudah ada di database
            if (Schema::hasColumn('cash_flow', 'is_cogs')) {
                $insertData['is_cogs'] = (bool) $category->is_cogs;
            }

            $id = DB::table('cash_flow')->insertGetId($insertData);
            BranchCache::flush($businessId);

            Log::info("✅ Sukses Insert Gaji ke Buku Digital | ID: {$id} | User: {$request->user_id} | Business: {$businessId} | Branch: {$branchId} | Method: {$paymentMethod} | Amount: {$request->amount} | Ref: {$referenceId}");

            return response()->json([
                'message'        => 'Sukses sync gaji',
                'id'             => $id,
                'reference_id'   => $referenceId,
                'payment_method' => $paymentMethod,
                'user_id'        => $request->user_id,
                'business_id'    => $businessId,
                'branch_id'      => $branchId,
                'amount'         => $request->amount,
            ], 200);

        } catch (\Exception $e) {
            Log::error("🔥 Error saat insert Buku Digital: " . $e->getMessage());
            Log::error("Stack trace: " . $e->getTraceAsString());
            return response()->json(['message' => 'Error: ' . $e->getMessage()], 500);
        }
    }

    protected function revokeFromAttendanceInternal(Request $request)
    {
        $serverKey = config('services.sync.secret');
        if ($request->header('X-Sync-Secret') !== $serverKey) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        $request->validate([
            'reference_id' => 'required|string|max:100',
            'cash_flow_id' => 'nullable|integer',
            'user_id'      => 'nullable|integer',
        ]);

        $rawRef = trim((string) $request->reference_id);
        $referenceId = (str_starts_with($rawRef, 'PAY-') || str_starts_with($rawRef, 'ATT-'))
            ? $rawRef
            : 'ATT-' . $rawRef;

        try {
            $query = DB::table('cash_flow')
                ->where('type', 'expense')
                ->where('flow_type', 'salary_external')
                ->where('reference_id', $referenceId);

            if ($request->filled('user_id')) {
                $user = User::find((int) $request->user_id);
                if ($user && $user->business_id) {
                    $query->where('business_id', (int) $user->business_id);
                }
            }

            $businessIds = (clone $query)->pluck('business_id')->filter()->unique()->values();
            $deleted = $query->delete();

            foreach ($businessIds as $bizId) {
                BranchCache::flush((int) $bizId);
            }

            Log::info("↩️ Revoke Gaji Buku Digital | Ref: {$referenceId} | Deleted: {$deleted}");

            return response()->json([
                'success'      => true,
                'deleted'      => $deleted,
                'reference_id' => $referenceId,
            ], 200);
        } catch (\Exception $e) {
            Log::error("🔥 Error saat revoke Buku Digital: " . $e->getMessage());
            return response()->json(['message' => 'Error: ' . $e->getMessage()], 500);
        }
    }
}