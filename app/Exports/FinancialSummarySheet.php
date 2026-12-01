<?php

namespace App\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class FinancialSummarySheet implements FromArray, WithTitle, WithStyles, ShouldAutoSize, WithColumnFormatting
{
    /** @var array<int, int> */
    protected array $sectionTitleRows = [];

    /** @var array<int, array{row:int, cols:string}> */
    protected array $tableHeaderRows = [];

    /** @var array<int, array{row:int, cols:string}> */
    protected array $highlightTotalRows = [];

    /** @var array<int, array{start:int, end:int, cols:string}> */
    protected array $borderedRanges = [];

    public function __construct(
        protected array $reportData
    ) {
    }

    public function title(): string
    {
        return 'Ringkasan Keuangan';
    }

    public function array(): array
    {
        $rows = [];
        $this->sectionTitleRows = [];
        $this->tableHeaderRows = [];
        $this->highlightTotalRows = [];
        $this->borderedRanges = [];

        $startDate = $this->reportData['filters']['start_date'] ?? null;
        $endDate = $this->reportData['filters']['end_date'] ?? null;
        if ($startDate && $endDate) {
            $periodLabel = Carbon::parse($startDate)->isoFormat('D MMM YYYY') . ' s/d ' . Carbon::parse($endDate)->isoFormat('D MMM YYYY');
        } elseif ($startDate) {
            $periodLabel = 'Mulai ' . Carbon::parse($startDate)->isoFormat('D MMM YYYY');
        } elseif ($endDate) {
            $periodLabel = 'Sampai ' . Carbon::parse($endDate)->isoFormat('D MMM YYYY');
        } else {
            $periodLabel = 'Semua Waktu';
        }

        $generatedAt = !empty($this->reportData['generated_at'])
            ? Carbon::parse($this->reportData['generated_at'])->isoFormat('D MMM YYYY HH:mm')
            : now()->isoFormat('D MMM YYYY HH:mm');

        // Header Metadata
        $rows[] = ['LAPORAN KEUANGAN', $this->reportData['business_name'] ?? 'Buku Digital'];
        $rows[] = ['Cakupan Cabang', $this->reportData['branch_label'] ?? 'Semua Cabang (Konsolidasi)'];
        $rows[] = ['Periode', $periodLabel];
        $rows[] = ['Dicetak Oleh', ($this->reportData['generated_by'] ?? 'Admin') . ' (' . $generatedAt . ')'];
        $rows[] = ['Total Mutasi Kas Periode', (int) ($this->reportData['cash_flows_count'] ?? 0)];
        $rows[] = [''];

        // Section 1: Ringkasan Laba Rugi
        $rows[] = ['1. RINGKASAN PROFITABILITAS (LABA RUGI)'];
        $this->sectionTitleRows[] = count($rows);

        $pnlStart = count($rows) + 1;
        $rows[] = ['Komponen', 'Nominal (Rp)'];
        $this->tableHeaderRows[] = ['row' => count($rows), 'cols' => 'B'];
        $rows[] = ['Total Pemasukan / Omset Penjualan', round((float) ($this->reportData['total_income'] ?? 0), 2)];
        $rows[] = ['Total HPP (COGS)', round((float) ($this->reportData['total_cogs'] ?? 0), 2)];
        $rows[] = ['Laba Kotor', round((float) ($this->reportData['total_gross_profit'] ?? 0), 2)];
        $rows[] = ['Beban Operasional', round((float) ($this->reportData['total_expense'] ?? 0), 2)];
        $rows[] = ['Laba Bersih Operasional Cabang', round((float) ($this->reportData['net_profit'] ?? 0), 2)];
        $this->highlightTotalRows[] = ['row' => count($rows), 'cols' => 'B'];

        if (($this->reportData['owner_expenses_total'] ?? 0) > 0) {
            $rows[] = ['Beban Owner / Holding', round((float) ($this->reportData['owner_expenses_total'] ?? 0), 2)];
            $rows[] = ['Laba Bersih Setelah Beban Holding', round((float) ($this->reportData['holding_net_profit'] ?? 0), 2)];
            $this->highlightTotalRows[] = ['row' => count($rows), 'cols' => 'B'];
        }
        $this->borderedRanges[] = ['start' => $pnlStart, 'end' => count($rows), 'cols' => 'B'];
        $rows[] = [''];

        // Section 2: Uang Es Bersih per Metode Pembayaran
        $recon = $this->reportData['reconciliation'] ?? null;
        $rows[] = ['2. UANG ES BERSIH PER METODE PEMBAYARAN (PERIODE INI)'];
        $this->sectionTitleRows[] = count($rows);

        $balStart = count($rows) + 1;
        $rows[] = ['Metode Pembayaran', 'Uang Masuk (Rp)', 'Pengeluaran Riil (Rp)', 'Saldo Bersih Periode (Rp)', 'Keterangan Posisi Kas'];
        $this->tableHeaderRows[] = ['row' => count($rows), 'cols' => 'E'];

        foreach (($this->reportData['balances'] ?? []) as $bal) {
            $note = '';
            if (($bal['slug'] ?? '') === 'cash' && isset($bal['drawer_balance'], $bal['owner_held_balance'])) {
                $note = 'Laci Kasir: Rp ' . number_format((float) $bal['drawer_balance'], 0, ',', '.')
                    . ' | Disimpan Owner: Rp ' . number_format((float) $bal['owner_held_balance'], 0, ',', '.');
            }
            $rows[] = [
                $bal['name'],
                round((float) ($bal['income'] ?? 0), 2),
                round((float) ($bal['expense'] ?? 0), 2),
                round((float) ($bal['balance'] ?? 0), 2),
                $note,
            ];
        }

        if ($recon) {
            $rows[] = [
                'Total Gabungan Uang Es (Cash + Dana + Bank)',
                '',
                '',
                round((float) ($recon['total_payment_balances'] ?? 0), 2),
                '',
            ];
            $this->highlightTotalRows[] = ['row' => count($rows), 'cols' => 'E'];
        }
        $this->borderedRanges[] = ['start' => $balStart, 'end' => count($rows), 'cols' => 'E'];
        $rows[] = [''];

        // Section 3: Rekonsiliasi Laba Bersih vs Uang Es
        if ($recon) {
            $rows[] = ['3. REKONSILIASI LABA BERSIH OPERASIONAL VS TOTAL UANG ES'];
            $this->sectionTitleRows[] = count($rows);

            $recStart = count($rows) + 1;
            $rows[] = ['Komponen Rekonsiliasi', 'Dampak Kas (Rp)'];
            $this->tableHeaderRows[] = ['row' => count($rows), 'cols' => 'B'];
            $rows[] = ['Laba Bersih Operasional Cabang', round((float) ($recon['net_profit'] ?? 0), 2)];

            if (($recon['uncollected_period_sales'] ?? 0) >= 1) {
                $rows[] = ['(-) Nota Kasbon / Pengiriman Periode Ini Belum Cair', -round((float) $recon['uncollected_period_sales'], 2)];
            }
            if (($recon['overcollected_period_sales'] ?? 0) >= 1) {
                $rows[] = ['(+) Kelebihan / Duplikasi Pencatatan Kas Masuk Nota Periode Ini', round((float) $recon['overcollected_period_sales'], 2)];
            }
            if (($recon['deposit_used_on_sales'] ?? 0) >= 1) {
                $rows[] = ['(-) Penjualan Menggunakan Saldo Deposit Pelanggan', -round((float) $recon['deposit_used_on_sales'], 2)];
            }
            if (($recon['prior_or_cross_branch_settlement'] ?? 0) >= 1) {
                $rows[] = ['(+) Pelunasan Kasbon dari Nota Periode Sebelumnya / Lintas Cabang', round((float) $recon['prior_or_cross_branch_settlement'], 2)];
            }
            if (abs($recon['customer_deposit_net'] ?? 0) >= 1) {
                $label = ($recon['customer_deposit_net'] ?? 0) >= 0
                    ? '(+) Penerimaan Bersih Deposit Pelanggan'
                    : '(-) Pengembalian Bersih Deposit Pelanggan';
                $rows[] = [$label, round((float) $recon['customer_deposit_net'], 2)];
            }
            if (abs($recon['net_inventory_cash_impact'] ?? 0) >= 1) {
                if (($recon['accrual_cogs_added_back'] ?? 0) >= 1) {
                    $rows[] = ['(+) HPP Barang Terjual (Stok Gudang Non-Kas)', round((float) $recon['accrual_cogs_added_back'], 2)];
                }
                if (($recon['stock_purchase_cash_out'] ?? 0) >= 1) {
                    $rows[] = ['(-) Pengeluaran Kas untuk Belanja / Refill Stok (HPP)', -round((float) $recon['stock_purchase_cash_out'], 2)];
                }
            }
            if (abs($recon['non_operating_expense_out'] ?? 0) >= 1) {
                $rows[] = ['(-) Pengeluaran Non-Operasional (Kasbon Karyawan / Non-Usaha)', -abs(round((float) $recon['non_operating_expense_out'], 2))];
            }
            if (abs($recon['net_void_and_other_adjustment'] ?? 0) >= 1) {
                $label = ($recon['net_void_and_other_adjustment'] ?? 0) >= 0
                    ? '(+) Penerimaan Kas Lainnya / Penyesuaian Void'
                    : '(-) Refund / Pembatalan Nota Lintas Periode';
                $rows[] = [$label, round((float) $recon['net_void_and_other_adjustment'], 2)];
            }

            $rows[] = ['(=) Total Uang Es Bersih Periode Ini', round((float) ($recon['reconciled_cash_total'] ?? 0), 2)];
            $this->highlightTotalRows[] = ['row' => count($rows), 'cols' => 'B'];

            if (abs($recon['unexplained_gap'] ?? 0) >= 1) {
                $rows[] = ['Selisih Rekonsiliasi Tak Terjelaskan', round((float) $recon['unexplained_gap'], 2)];
            }
            $this->borderedRanges[] = ['start' => $recStart, 'end' => count($rows), 'cols' => 'B'];
            $rows[] = [''];
        }

        // Section 4: Rekap per Kategori & Jenis Arus
        $rows[] = ['4. REKAPITULASI ARUS KAS PER KATEGORI & JENIS ARUS'];
        $this->sectionTitleRows[] = count($rows);

        $catStart = count($rows) + 1;
        $rows[] = ['Tipe', 'Jenis Arus', 'Kategori', 'Klasifikasi', 'Jumlah Mutasi', 'Total Nominal (Rp)'];
        $this->tableHeaderRows[] = ['row' => count($rows), 'cols' => 'F'];
        foreach (($this->reportData['category_summary'] ?? []) as $catRow) {
            $rows[] = [
                $catRow['type'] === 'income' ? 'Pemasukan' : 'Pengeluaran',
                $catRow['flow_label'],
                $catRow['category_name'],
                $catRow['category_type'],
                (int) $catRow['count'],
                round((float) $catRow['total'], 2),
            ];
        }
        $this->borderedRanges[] = ['start' => $catStart, 'end' => max($catStart, count($rows)), 'cols' => 'F'];
        $rows[] = [''];

        // Section 5: Rekap Harian / Bulanan
        $groupedBy = ($this->reportData['daily_summary_grouped_by'] ?? 'day') === 'month' ? 'BULANAN' : 'HARIAN';
        $rows[] = ["5. REKAPITULASI ARUS KAS {$groupedBy}"];
        $this->sectionTitleRows[] = count($rows);

        $dailyStart = count($rows) + 1;
        $rows[] = [
            $groupedBy === 'BULANAN' ? 'Bulan' : 'Tanggal',
            'Jumlah Mutasi',
            'Kas Masuk (Rp)',
            'Pengeluaran Riil (Rp)',
            'Setoran Shift (Rp)',
            'Arus Bersih (Rp)',
        ];
        $this->tableHeaderRows[] = ['row' => count($rows), 'cols' => 'F'];

        $dailyCollection = collect($this->reportData['daily_summary'] ?? []);
        foreach ($dailyCollection as $day) {
            $rows[] = [
                $day['label'],
                (int) $day['count'],
                round((float) $day['income'], 2),
                round((float) $day['real_expense'], 2),
                round((float) $day['handover'], 2),
                round((float) $day['net'], 2),
            ];
        }
        if ($dailyCollection->isNotEmpty()) {
            $rows[] = [
                'TOTAL PERIODE',
                (int) $dailyCollection->sum('count'),
                round((float) $dailyCollection->sum('income'), 2),
                round((float) $dailyCollection->sum('real_expense'), 2),
                round((float) $dailyCollection->sum('handover'), 2),
                round((float) $dailyCollection->sum('net'), 2),
            ];
            $this->highlightTotalRows[] = ['row' => count($rows), 'cols' => 'F'];
        }
        $this->borderedRanges[] = ['start' => $dailyStart, 'end' => max($dailyStart, count($rows)), 'cols' => 'F'];

        return $rows;
    }

    public function columnFormats(): array
    {
        return [
            'B' => '#,##0',
            'C' => '#,##0',
            'D' => '#,##0',
            'E' => '#,##0',
            'F' => '#,##0',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        foreach ($this->sectionTitleRows as $rowIdx) {
            $sheet->getStyle("A{$rowIdx}:F{$rowIdx}")->applyFromArray([
                'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => '0F172A']],
            ]);
        }

        foreach ($this->tableHeaderRows as $hdr) {
            $sheet->getStyle("A{$hdr['row']}:{$hdr['cols']}{$hdr['row']}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            ]);
        }

        foreach ($this->highlightTotalRows as $tot) {
            $sheet->getStyle("A{$tot['row']}:{$tot['cols']}{$tot['row']}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => '0F172A']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EFF6FF']],
            ]);
        }

        foreach ($this->borderedRanges as $range) {
            $sheet->getStyle("A{$range['start']}:{$range['cols']}{$range['end']}")->applyFromArray([
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color'       => ['rgb' => 'CBD5E1'],
                    ],
                ],
            ]);
        }

        return [
            1 => ['font' => ['bold' => true, 'size' => 13, 'color' => ['rgb' => '1E293B']]],
        ];
    }
}
