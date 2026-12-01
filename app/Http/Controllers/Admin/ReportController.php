<?php

namespace App\Http\Controllers\Admin;

use App\Exports\FinancialReportExport;
use App\Http\Controllers\Controller;
use App\Services\Admin\ReportService;
use App\Services\Admin\FinancialService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{
    protected ReportService $reportService;
    protected FinancialService $financialService;

    public function __construct(ReportService $reportService, FinancialService $financialService)
    {
        $this->reportService = $reportService;
        $this->financialService = $financialService;
    }

    public function index(): View
    {
        return view('admin.reports.index');
    }

    public function sales(Request $request): View
    {
        $reportData = $this->reportService->getSalesReport($request->all());
        return view('admin.reports.sales', compact('reportData'));
    }

    public function financial(Request $request): View
    {
        $reportData = $this->financialService->getFinancialReport($request->all());
        return view('admin.reports.financial', compact('reportData'));
    }

    public function inventory(Request $request): View
    {
        $reportData = $this->reportService->getInventoryReport($request->all());
        return view('admin.reports.inventory', compact('reportData'));
    }

    /**
     * Menangani ekspor Laporan Keuangan ke PDF (ringkasan eksekutif & mutasi non-penjualan).
     */
    public function exportFinancialPdf(Request $request)
    {
        @set_time_limit(120);

        $reportData = $this->financialService->getFinancialReportForExport($request->all(), false);

        $pdf = Pdf::loadView('admin.reports.financial_pdf', compact('reportData'))
            ->setPaper('a4', 'portrait')
            ->setOption([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled'      => false,
                'defaultFont'          => 'DejaVu Sans',
            ]);

        return $pdf->download($this->buildExportFilename($request, 'pdf'));
    }

    /**
     * Menangani ekspor Laporan Keuangan ke Excel (ringkasan terstruktur tanpa rincian baris mentah).
     */
    public function exportFinancialExcel(Request $request)
    {
        @set_time_limit(120);

        $reportData = $this->financialService->getFinancialReportForExport($request->all(), false);

        return Excel::download(
            new FinancialReportExport($reportData),
            $this->buildExportFilename($request, 'xlsx')
        );
    }

    private function buildExportFilename(Request $request, string $extension): string
    {
        $start = $request->input('start_date');
        $end = $request->input('end_date');

        if (!empty($start) && !empty($end)) {
            $startStr = Carbon::parse($start)->format('Y-m-d');
            $endStr = Carbon::parse($end)->format('Y-m-d');
            return "laporan-keuangan-{$startStr}-sd-{$endStr}.{$extension}";
        }

        return 'laporan-keuangan-' . now()->format('Y-m-d') . ".{$extension}";
    }
}
