<?php

namespace App\Console\Commands;

use App\Mail\CustomerChurnReportMail;
use App\Models\Business;
use App\Models\User;
use App\Services\Admin\CustomerChurnService;
use App\Support\BranchContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendCustomerChurnReport extends Command
{
    protected $signature = 'reports:customer-churn
                            {--business_id= : ID bisnis tertentu (opsional)}
                            {--dry-run : Hanya tampilkan ringkasan di terminal tanpa mengirim email}';

    protected $description = 'Menganalisis pelanggan yang jarang bertransaksi/mulai berhenti dengan Gemini AI dan mengirim laporan ke email Admin/Owner.';

    public function __construct(protected CustomerChurnService $churnService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $businessIdOption = $this->option('business_id');
        $isDryRun = (bool) $this->option('dry-run');

        return app(BranchContext::class)->runUnscoped(function () use ($businessIdOption, $isDryRun) {
            $businesses = Business::withoutGlobalScopes()
                ->when($businessIdOption, fn ($q) => $q->where('id', (int) $businessIdOption))
                ->get();

            if ($businesses->isEmpty()) {
                $this->warn('Tidak ada bisnis yang ditemukan.');

                return self::SUCCESS;
            }

            foreach ($businesses as $business) {
                $analysis = $this->churnService->analyzeBusinessChurn((int) $business->id);
                $atRiskCount = $analysis['summary']['total_at_risk'] ?? 0;

                if ($atRiskCount === 0) {
                    $this->info("[{$business->name}] Tidak ada pelanggan berisiko churn. Email tidak dikirim.");
                    continue;
                }

                $aiInsights = $this->churnService->generateAiInsights($analysis, $business->name);

                $admins = User::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->where('is_active', true)
                    ->whereNotNull('email')
                    ->where('email', '!=', '')
                    ->withRole('admin')
                    ->get();

                if ($admins->isEmpty()) {
                    $this->warn("[{$business->name}] {$atRiskCount} pelanggan berisiko ditemukan, tetapi tidak ada Admin aktif dengan email valid.");
                    continue;
                }

                if ($isDryRun) {
                    $this->info("[DRY-RUN][{$business->name}] {$atRiskCount} pelanggan berisiko (Mulai Berhenti: {$analysis['summary']['mulai_berhenti_count']}, Jarang: {$analysis['summary']['jarang_transaksi_count']}). Sumber AI: {$aiInsights['source']}.");
                    continue;
                }

                foreach ($admins as $admin) {
                    Mail::to($admin->email)->send(new CustomerChurnReportMail($business->name, $analysis, $aiInsights));
                    $this->info("[{$business->name}] Laporan dikirim ke: {$admin->email}");
                }
            }

            return self::SUCCESS;
        });
    }
}
