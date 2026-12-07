<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule; // <-- 1. TAMBAHKAN IMPORT INI
use App\Console\Commands\BackupDatabase;
use App\Console\Commands\CleanupSessions;
use App\Console\Commands\ProcessMonthlyClosing; // <-- 2. TAMBAHKAN IMPORT INI
use App\Console\Commands\SendCustomerChurnReport;
use App\Console\Commands\SendDailyAnomalyAndon;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// =======================================================
// 3. TAMBAHKAN PENJADWALAN OTOMATIS DI SINI
// =======================================================
// Menjalankan perintah 'app:process-monthly-closing'
// pada hari pertama setiap bulan, pukul 01:00 pagi.
Schedule::command(ProcessMonthlyClosing::class)->monthlyOn(1, '01:00');

// Mengirim laporan mingguan pelanggan jarang transaksi / mulai berhenti setiap Senin pukul 08:00.
Schedule::command(SendCustomerChurnReport::class)->weeklyOn(1, '08:00')->withoutOverlapping();

// Kaizen Andon: Deteksi dini anomali keuangan, shift kasir, bukti audit & opname setiap malam 22:00 WIB (hanya kirim jika ada temuan).
Schedule::command(SendDailyAnomalyAndon::class)->dailyAt('22:00')->timezone('Asia/Jakarta')->withoutOverlapping();

// 5S & Keamanan Data: Backup database harian pukul 02:00 WIB dan pembersihan sesi lama mingguan.
Schedule::command(BackupDatabase::class)->dailyAt('02:00')->timezone('Asia/Jakarta')->withoutOverlapping();
Schedule::command(CleanupSessions::class)->weeklyOn(0, '03:00')->timezone('Asia/Jakarta')->withoutOverlapping();