<?php

namespace App\Console\Commands;

use App\Mail\DailyAnomalyAndonMail;
use App\Models\Business;
use App\Models\User;
use App\Services\Admin\DailyAnomalyAndonService;
use App\Support\BranchContext;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendDailyAnomalyAndon extends Command
{
    protected $signature = 'andon:daily-anomaly
                            {--business_id= : ID bisnis tertentu (opsional)}
                            {--date= : Tanggal YYYY-MM-DD (default hari ini Asia/Jakarta)}
                            {--dry-run : Hanya tampilkan ringkasan di terminal tanpa mengirim email}';

    protected $description = 'Kaizen Andon: Mengirim alarm dini email ke Admin apabila ditemukan anomali keuangan, shift kasir, bukti audit, edit nota, atau selisih opname.';

    public function __construct(protected DailyAnomalyAndonService $andonService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $businessIdOption = $this->option('business_id');
        $dateOption = $this->option('date');
        $isDryRun = (bool) $this->option('dry-run');

        $targetDate = $dateOption
            ? Carbon::parse((string) $dateOption, 'Asia/Jakarta')
            : Carbon::now('Asia/Jakarta');

        return app(BranchContext::class)->runUnscoped(function () use ($businessIdOption, $targetDate, $isDryRun) {
            $businesses = Business::withoutGlobalScopes()
                ->when($businessIdOption, fn ($q) => $q->where('id', (int) $businessIdOption))
                ->get();

            if ($businesses->isEmpty()) {
                $this->warn('Tidak ada bisnis yang ditemukan.');

                return self::SUCCESS;
            }

            foreach ($businesses as $business) {
                $report = $this->andonService->analyzeBusinessDate((int) $business->id, $targetDate);
                $summary = $report['summary'] ?? [];
                $totalAnomalies = (int) ($summary['total_anomalies'] ?? 0);

                if ($totalAnomalies === 0) {
                    $this->info("[{$business->name}] Hari bersih ({$report['date']}), tidak ada anomali. Email tidak dikirim.");
                    continue;
                }

                $admins = User::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->where('is_active', true)
                    ->whereNotNull('email')
                    ->where('email', '!=', '')
                    ->withRole('admin')
                    ->get();

                if ($admins->isEmpty()) {
                    $this->warn("[{$business->name}] {$totalAnomalies} anomali ditemukan pada {$report['date']}, tetapi tidak ada Admin aktif dengan email valid.");
                    continue;
                }

                if ($isDryRun) {
                    $this->info(
                        "[DRY-RUN][{$business->name}] {$totalAnomalies} anomali ({$report['date']}): "
                        . "ShiftSelisih={$summary['shift_variances_count']}, "
                        . "BelumTutupShift={$summary['missing_shift_closings_count']}, "
                        . "ExpenseMerah={$summary['high_risk_expenses_count']}, "
                        . "NonTunaiTanpaBukti={$summary['unproven_non_cash_count']}, "
                        . "NotaDiedit={$summary['edited_transactions_count']}, "
                        . "OpnameMismatch={$summary['opname_mismatches_count']}."
                    );
                    continue;
                }

                foreach ($admins as $admin) {
                    Mail::to($admin->email)->send(new DailyAnomalyAndonMail($business->name, $report));
                    $this->info("[{$business->name}] Peringatan Andon ({$totalAnomalies} anomali) dikirim ke: {$admin->email}");
                }
            }

            return self::SUCCESS;
        });
    }
}
