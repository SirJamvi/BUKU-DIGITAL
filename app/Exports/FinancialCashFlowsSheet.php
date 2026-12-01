<?php

namespace App\Exports;

use App\Support\CashFlowPresentation;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class FinancialCashFlowsSheet implements FromCollection, WithHeadings, WithMapping, WithTitle, WithStyles, ShouldAutoSize, WithColumnFormatting
{
    public function __construct(
        protected array $reportData
    ) {
    }

    public function title(): string
    {
        return 'Rincian Arus Kas';
    }

    public function collection(): Collection
    {
        $flows = $this->reportData['cash_flows'] ?? collect();

        return $flows instanceof Collection ? $flows : collect($flows);
    }

    public function headings(): array
    {
        return [
            'Tanggal',
            'Tipe',
            'Jenis Arus',
            'Kategori',
            'Metode Pembayaran',
            'Sumber Dana',
            'Deskripsi',
            'Pemasukan (Rp)',
            'Pengeluaran (Rp)',
            'Dicatat Oleh',
        ];
    }

    public function map($flow): array
    {
        $isIncome = $flow->type === 'income';
        $amount = round((float) ($flow->amount ?? 0), 2);

        return [
            Carbon::parse($flow->date)->format('Y-m-d'),
            $isIncome ? 'Pemasukan' : 'Pengeluaran',
            CashFlowPresentation::flowTypeLabel($flow),
            $flow->category->name ?? 'Tanpa Kategori',
            strtoupper(str_replace('-', ' ', (string) ($flow->payment_method ?: 'cash'))),
            CashFlowPresentation::fundingSourceLabel($flow),
            $flow->description ?? '-',
            $isIncome ? $amount : 0,
            !$isIncome ? $amount : 0,
            $flow->createdBy->name ?? 'Sistem',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'H' => '#,##0',
            'I' => '#,##0',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            ],
        ];
    }
}
