<?php

namespace App\Console\Commands;

use App\Models\CashierShiftClosing;
use App\Services\Kasir\CashierClosingService;
use App\Support\BranchCache;
use App\Support\BranchContext;
use Carbon\Carbon;
use Illuminate\Console\Command;

class RecalculateShiftClosingsCommand extends Command
{
    protected $signature = 'finance:recalculate-shift-closings
                            {--business-id= : Filter ID bisnis tertentu (opsional)}
                            {--branch-id= : Filter ID cabang tertentu (opsional)}
                            {--from= : Tanggal awal YYYY-MM-DD (opsional)}
                            {--to= : Tanggal akhir YYYY-MM-DD (opsional)}
                            {--acs-only : Hanya hitung ulang baris hasil Sync ACS (external_reference tidak kosong)}
                            {--dry-run : Simulasi tampilan perubahan tanpa menyimpan ke database}';

    protected $description = 'Menghitung ulang Modal Awal, Masuk Laci, Keluar Laci, Ekspektasi, dan Variance pada riwayat tutup shift kasir (terutama data Sync ACS yang sempat Rp 0).';

    public function __construct(protected CashierClosingService $closingService)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $businessId = $this->option('business-id');
        $branchId = $this->option('branch-id');
        $from = $this->option('from');
        $to = $this->option('to');
        $acsOnly = (bool) $this->option('acs-only');
        $isDryRun = (bool) $this->option('dry-run');

        return app(BranchContext::class)->runUnscoped(function () use (
            $businessId,
            $branchId,
            $from,
            $to,
            $acsOnly,
            $isDryRun
        ) {
            $query = CashierShiftClosing::withoutGlobalScopes()
                ->with([
                    'branch' => fn ($q) => $q->withoutGlobalScopes(),
                    'user' => fn ($q) => $q->withoutGlobalScopes(),
                ])
                ->orderBy('date', 'asc')
                ->orderBy('id', 'asc');

            if ($businessId) {
                $query->where('business_id', (int) $businessId);
            }
            if ($branchId) {
                $query->where('branch_id', (int) $branchId);
            }
            if ($from) {
                $query->whereDate('date', '>=', Carbon::parse((string) $from)->toDateString());
            }
            if ($to) {
                $query->whereDate('date', '<=', Carbon::parse((string) $to)->toDateString());
            }
            if ($acsOnly) {
                $query->whereNotNull('external_reference')->where('external_reference', '!=', '');
            }

            $closings = $query->get();

            if ($closings->isEmpty()) {
                $this->info('Tidak ada data tutup shift kasir yang sesuai filter.');

                return self::SUCCESS;
            }

            $this->info(($isDryRun ? '[DRY-RUN] ' : '') . "Memeriksa {$closings->count()} catatan tutup shift kasir...");

            $rows = [];
            $updatedCount = 0;
            $touchedBusinesses = [];

            foreach ($closings as $closing) {
                $dateStr = $closing->date ? Carbon::parse($closing->date)->toDateString() : now()->toDateString();
                $metrics = $this->closingService->calculateDrawerMetrics(
                    (int) $closing->business_id,
                    (int) $closing->branch_id,
                    (int) $closing->user_id,
                    $dateStr,
                    $closing->external_reference ?: null
                );

                $newHandover = $metrics['closing_handover'] > 0 || $metrics['mid_shift_handover'] > 0
                    ? round($metrics['mid_shift_handover'] + $metrics['closing_handover'], 2)
                    : (float) $closing->cash_handover_amount;

                $newVariance = round((float) $closing->actual_cash_counted - $metrics['expected_drawer_cash'], 2);

                $hasChanges = abs((float) $closing->opening_cash - $metrics['opening_cash']) >= 0.01
                    || abs((float) $closing->cash_sales - $metrics['cash_sales']) >= 0.01
                    || abs((float) $closing->cash_debt_collection - $metrics['cash_debt_collection']) >= 0.01
                    || abs((float) $closing->cash_expenses - $metrics['cash_expenses']) >= 0.01
                    || abs((float) $closing->cash_handover_amount - $newHandover) >= 0.01
                    || abs((float) $closing->cash_refunds - $metrics['cash_refunds']) >= 0.01
                    || abs((float) $closing->expected_drawer_cash - $metrics['expected_drawer_cash']) >= 0.01
                    || abs((float) $closing->variance - $newVariance) >= 0.01;

                $rows[] = [
                    '#' . $closing->id,
                    $dateStr,
                    $closing->branch?->name ?? ('Cabang #' . $closing->branch_id),
                    $closing->user?->name ?? ('User #' . $closing->user_id),
                    'Rp ' . number_format((float) $closing->expected_drawer_cash, 0, ',', '.')
                        . ' -> Rp ' . number_format($metrics['expected_drawer_cash'], 0, ',', '.'),
                    'Rp ' . number_format((float) $closing->variance, 0, ',', '.')
                        . ' -> Rp ' . number_format($newVariance, 0, ',', '.'),
                    $hasChanges ? ($isDryRun ? 'AKAN DIUBAH' : 'DIPERBARUI') : 'SAMA',
                ];

                if ($hasChanges && !$isDryRun) {
                    $closing->update([
                        'opening_cash'         => $metrics['opening_cash'],
                        'cash_sales'           => $metrics['cash_sales'],
                        'cash_debt_collection' => $metrics['cash_debt_collection'],
                        'cash_expenses'        => $metrics['cash_expenses'],
                        'cash_handover_amount' => $newHandover,
                        'cash_refunds'         => $metrics['cash_refunds'],
                        'expected_drawer_cash' => $metrics['expected_drawer_cash'],
                        'variance'             => $newVariance,
                    ]);
                    $updatedCount++;
                    $touchedBusinesses[(int) $closing->business_id] = true;
                } elseif ($hasChanges) {
                    $updatedCount++;
                }
            }

            $this->table(
                ['ID', 'Tanggal', 'Cabang', 'Kasir', 'Ekspektasi (Lama -> Baru)', 'Variance (Lama -> Baru)', 'Status'],
                $rows
            );

            if (!$isDryRun) {
                foreach (array_keys($touchedBusinesses) as $bizId) {
                    BranchCache::flush($bizId);
                }
                $this->info("Selesai: {$updatedCount} dari {$closings->count()} catatan berhasil diperbarui.");
            } else {
                $this->info("[DRY-RUN] {$updatedCount} dari {$closings->count()} catatan memiliki perubahan. Jalankan ulang tanpa --dry-run untuk menyimpan.");
            }

            return self::SUCCESS;
        });
    }
}
