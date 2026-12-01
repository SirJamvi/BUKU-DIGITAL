<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class FinancialReportExport implements WithMultipleSheets
{
    public function __construct(
        protected array $reportData
    ) {
    }

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        return [
            new FinancialSummarySheet($this->reportData),
            new FinancialCashFlowsSheet($this->reportData),
        ];
    }
}
