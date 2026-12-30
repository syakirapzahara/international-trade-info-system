<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\TradeSeries;
use App\Services\TradeAnalyticsService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(private readonly TradeAnalyticsService $analytics)
    {
    }

    public function index(Request $request): View
    {
        $sourceCode = $request->query('source', 'trade_map');
        $year = $request->filled('year') ? (int) $request->query('year') : null;
        $hsCode = $request->filled('hs_code') ? trim((string) $request->query('hs_code')) : null;

        $dashboard = $this->analytics->getDashboardData($sourceCode, $year, $hsCode);
        $topGrowth = $this->analytics->getTopExportGrowthProducts(2023, 2024, $sourceCode, 3);

        $sources = DataSource::where('is_active', true)->orderBy('priority')->get();
        $years = TradeSeries::select('year')->distinct()->orderByDesc('year')->pluck('year');

        $recentAudits = $request->user()->isViewer()
            ? collect()
            : AuditLog::with('user')->orderByDesc('created_at')->limit(8)->get();

        return view('dashboard.index', compact(
            'dashboard',
            'topGrowth',
            'sources',
            'years',
            'sourceCode',
            'year',
            'hsCode',
            'recentAudits'
        ));
    }
}
