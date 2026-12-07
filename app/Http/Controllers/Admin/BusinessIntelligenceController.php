<?php
// 1. BusinessIntelligenceController.php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\BusinessIntelligenceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BusinessIntelligenceController extends Controller
{
    protected BusinessIntelligenceService $biService;

    public function __construct(BusinessIntelligenceService $biService)
    {
        $this->biService = $biService;
        // Middleware sudah didaftarkan di route file
    }

    public function index(Request $request): View
    {
        $period = $request->input('period', '30d');
        $today = Carbon::today();

        if ($period === '7d') {
            $startDateObj = $today->copy()->subDays(6);
            $endDateObj = $today->copy();
        } elseif ($period === 'this_month') {
            $startDateObj = $today->copy()->startOfMonth();
            $endDateObj = $today->copy();
        } elseif ($period === 'custom' || ($request->filled('start_date') && $request->filled('end_date'))) {
            $period = 'custom';
            $startDateObj = Carbon::parse((string) $request->input('start_date', $today->copy()->subDays(29)->toDateString()));
            $endDateObj = Carbon::parse((string) $request->input('end_date', $today->toDateString()));
            if ($startDateObj->gt($endDateObj)) {
                [$startDateObj, $endDateObj] = [$endDateObj, $startDateObj];
            }
        } else {
            $period = '30d';
            $startDateObj = $today->copy()->subDays(29);
            $endDateObj = $today->copy();
        }

        $insights = $this->biService->getBusinessInsights($startDateObj, $endDateObj);
        $startDate = $startDateObj->toDateString();
        $endDate = $endDateObj->toDateString();

        return view('admin.bi.index', compact('insights', 'period', 'startDate', 'endDate'));
    }
}