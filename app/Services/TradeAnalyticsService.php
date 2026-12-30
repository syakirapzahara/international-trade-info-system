<?php

namespace App\Services;

use App\Models\DataSource;
use App\Models\TradeVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class TradeAnalyticsService
{
    public function getDashboardData(?string $sourceCode = null, ?int $year = null, ?string $hsCode = null): array
    {
        $source = $sourceCode
            ? DataSource::where('code', $sourceCode)->first()
            : DataSource::getDefault();

        $effectiveSourceCode = $source?->code ?? 'trade_map';
        $cacheVer = TradeService::cacheVersion();
        $cacheKey = sprintf(
            'trade_dashboard:v%d:src_%s:yr_%s:hs_%s',
            $cacheVer,
            $effectiveSourceCode,
            $year ?? 'all',
            $hsCode ?? 'all'
        );

        return Cache::remember($cacheKey, now()->addMinutes(10), function () use ($source, $effectiveSourceCode, $year, $hsCode, $cacheVer) {
            $sourceId = $source?->id;

            // Base published query (SINGLE source + latest verified published version -> no double counting)
            $baseQuery = function () use ($sourceId, $year) {
                return DB::table('trade_series as ts')
                    ->join('trade_versions as tv', 'tv.id', '=', 'ts.current_published_version_id')
                    ->join('countries as r', 'r.id', '=', 'ts.reporter_country_id')
                    ->join('countries as p', 'p.id', '=', 'ts.partner_country_id')
                    ->join('products as pr', 'pr.id', '=', 'ts.product_id')
                    ->where('tv.is_published', true)
                    ->where('tv.status', TradeVersion::STATUS_APPROVED)
                    ->when($sourceId, fn ($q) => $q->where('ts.data_source_id', $sourceId))
                    ->when($year, fn ($q) => $q->where('ts.year', $year));
            };

            // (a) Export, Import, Trade Balance
            $totalsRow = $baseQuery()
                ->selectRaw("
                    COALESCE(SUM(CASE WHEN ts.trade_type = 'export' THEN tv.value_usd ELSE 0 END), 0) as total_export,
                    COALESCE(SUM(CASE WHEN ts.trade_type = 'import' THEN tv.value_usd ELSE 0 END), 0) as total_import,
                    COUNT(tv.id) as published_count
                ")
                ->first();

            $totalExport = (float) ($totalsRow->total_export ?? 0);
            $totalImport = (float) ($totalsRow->total_import ?? 0);
            $tradeBalance = $totalExport - $totalImport;

            // (b) Top 5 Partner Countries by total trade value
            $topPartners = $baseQuery()
                ->select(
                    'p.name as partner',
                    DB::raw("COALESCE(SUM(CASE WHEN ts.trade_type = 'export' THEN tv.value_usd ELSE 0 END), 0) as export_usd"),
                    DB::raw("COALESCE(SUM(CASE WHEN ts.trade_type = 'import' THEN tv.value_usd ELSE 0 END), 0) as import_usd"),
                    DB::raw('COALESCE(SUM(tv.value_usd), 0) as total_trade_usd')
                )
                ->groupBy('p.name')
                ->orderByDesc('total_trade_usd')
                ->limit(5)
                ->get()
                ->map(fn ($row) => [
                    'partner' => $row->partner,
                    'export_usd' => (float) $row->export_usd,
                    'import_usd' => (float) $row->import_usd,
                    'balance_usd' => (float) $row->export_usd - (float) $row->import_usd,
                    'total_trade_usd' => (float) $row->total_trade_usd,
                ])
                ->values()
                ->all();

            // (c) Trade Trend by Product and Year (top 5 products or selected HS code)
            $trendProductIds = DB::table('trade_series as ts')
                ->join('trade_versions as tv', 'tv.id', '=', 'ts.current_published_version_id')
                ->join('products as pr', 'pr.id', '=', 'ts.product_id')
                ->where('tv.is_published', true)
                ->where('tv.status', TradeVersion::STATUS_APPROVED)
                ->when($sourceId, fn ($q) => $q->where('ts.data_source_id', $sourceId))
                ->when($hsCode, fn ($q) => $q->where('pr.hs_code', $hsCode))
                ->select('pr.id', DB::raw('SUM(tv.value_usd) as vol'))
                ->groupBy('pr.id')
                ->orderByDesc('vol')
                ->limit(5)
                ->pluck('pr.id')
                ->all();

            $trendRows = DB::table('trade_series as ts')
                ->join('trade_versions as tv', 'tv.id', '=', 'ts.current_published_version_id')
                ->join('products as pr', 'pr.id', '=', 'ts.product_id')
                ->where('tv.is_published', true)
                ->where('tv.status', TradeVersion::STATUS_APPROVED)
                ->when($sourceId, fn ($q) => $q->where('ts.data_source_id', $sourceId))
                ->when(! empty($trendProductIds), fn ($q) => $q->whereIn('pr.id', $trendProductIds))
                ->select(
                    'ts.year',
                    'pr.hs_code',
                    'pr.name as product_name',
                    DB::raw('SUM(tv.value_usd) as total_usd')
                )
                ->groupBy('ts.year', 'pr.hs_code', 'pr.name')
                ->orderBy('ts.year')
                ->get();

            $trendYears = $trendRows->pluck('year')->unique()->sort()->values()->all();
            $trendSeries = [];
            foreach ($trendRows->groupBy('hs_code') as $code => $items) {
                $byYear = $items->keyBy('year');
                $label = $code . ' - ' . mb_substr($items->first()->product_name, 0, 28);
                $trendSeries[] = [
                    'hs_code' => $code,
                    'label' => $label,
                    'values' => array_map(fn ($y) => (float) ($byYear[$y]->total_usd ?? 0), $trendYears),
                ];
            }

            // (d) Cross-source comparison (published records existing in >= 2 sources)
            $crossSourceRaw = DB::table('trade_series as ts')
                ->join('trade_versions as tv', 'tv.id', '=', 'ts.current_published_version_id')
                ->join('countries as r', 'r.id', '=', 'ts.reporter_country_id')
                ->join('countries as p', 'p.id', '=', 'ts.partner_country_id')
                ->join('products as pr', 'pr.id', '=', 'ts.product_id')
                ->join('data_sources as ds', 'ds.id', '=', 'ts.data_source_id')
                ->where('tv.is_published', true)
                ->where('tv.status', TradeVersion::STATUS_APPROVED)
                ->select(
                    'r.name as reporter',
                    'p.name as partner',
                    'pr.hs_code',
                    'pr.name as product_name',
                    'ts.year',
                    'ts.trade_type',
                    'ds.name as source_name',
                    'tv.value_usd'
                )
                ->get();

            $sourceComparisons = $crossSourceRaw
                ->groupBy(fn ($item) => "{$item->reporter}|{$item->partner}|{$item->hs_code}|{$item->year}|{$item->trade_type}")
                ->filter(fn ($group) => $group->pluck('source_name')->unique()->count() >= 2)
                ->map(function ($group) {
                    $first = $group->first();
                    $values = $group->mapWithKeys(fn ($g) => [$g->source_name => (float) $g->value_usd])->all();
                    $min = min($values);
                    $max = max($values);
                    return [
                        'label' => "{$first->partner} ({$first->hs_code}, {$first->year} " . ucfirst($first->trade_type) . ')',
                        'reporter' => $first->reporter,
                        'partner' => $first->partner,
                        'hs_code' => $first->hs_code,
                        'year' => (int) $first->year,
                        'trade_type' => $first->trade_type,
                        'sources' => $values,
                        'diff_usd' => $max - $min,
                        'diff_pct' => $min > 0 ? round((($max - $min) / $min) * 100, 2) : 0,
                    ];
                })
                ->sortByDesc('diff_usd')
                ->values()
                ->take(10)
                ->all();

            // (e) Verification status counts across all trade_versions
            $statusCountsRaw = DB::table('trade_versions')
                ->select('status', DB::raw('COUNT(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status')
                ->all();

            $verificationStats = [
                'approved' => (int) ($statusCountsRaw[TradeVersion::STATUS_APPROVED] ?? 0),
                'pending_verification' => (int) ($statusCountsRaw[TradeVersion::STATUS_PENDING] ?? 0),
                'rejected' => (int) ($statusCountsRaw[TradeVersion::STATUS_REJECTED] ?? 0),
                'duplicate_flagged' => (int) ($statusCountsRaw[TradeVersion::STATUS_DUPLICATE] ?? 0),
            ];

            return [
                'cache_version' => $cacheVer,
                'source' => [
                    'code' => $effectiveSourceCode,
                    'name' => $source?->name ?? 'Trade Map',
                ],
                'kpi' => [
                    'total_export_usd' => $totalExport,
                    'total_import_usd' => $totalImport,
                    'trade_balance_usd' => $tradeBalance,
                    'balance_status' => $tradeBalance > 0 ? 'Surplus' : ($tradeBalance < 0 ? 'Defisit' : 'Seimbang'),
                    'published_records' => (int) ($totalsRow->published_count ?? 0),
                ],
                'top_partners' => $topPartners,
                'product_trends' => [
                    'years' => $trendYears,
                    'series' => $trendSeries,
                ],
                'source_comparisons' => $sourceComparisons,
                'verification_stats' => $verificationStats,
            ];
        });
    }

    /**
     * Top N products by export growth between two years (default 2023 -> 2024).
     */
    public function getTopExportGrowthProducts(int $fromYear = 2023, int $toYear = 2024, ?string $sourceCode = 'trade_map', int $limit = 3): array
    {
        $source = $sourceCode ? DataSource::where('code', $sourceCode)->first() : DataSource::getDefault();

        $rows = DB::table('trade_series as ts')
            ->join('trade_versions as tv', 'tv.id', '=', 'ts.current_published_version_id')
            ->join('countries as r', 'r.id', '=', 'ts.reporter_country_id')
            ->join('products as pr', 'pr.id', '=', 'ts.product_id')
            ->where('r.normalized_name', 'indonesia')
            ->where('ts.trade_type', 'export')
            ->whereIn('ts.year', [$fromYear, $toYear])
            ->where('tv.is_published', true)
            ->where('tv.status', TradeVersion::STATUS_APPROVED)
            ->when($source, fn ($q) => $q->where('ts.data_source_id', $source->id))
            ->select(
                'pr.hs_code',
                'pr.name as product_name',
                DB::raw("COALESCE(SUM(CASE WHEN ts.year = {$fromYear} THEN tv.value_usd ELSE 0 END), 0) as val_from"),
                DB::raw("COALESCE(SUM(CASE WHEN ts.year = {$toYear} THEN tv.value_usd ELSE 0 END), 0) as val_to")
            )
            ->groupBy('pr.hs_code', 'pr.name')
            ->get();

        return $rows
            ->filter(fn ($r) => (float) $r->val_from > 0)
            ->map(function ($r) use ($fromYear, $toYear) {
                $vFrom = (float) $r->val_from;
                $vTo = (float) $r->val_to;
                $diff = $vTo - $vFrom;
                $pct = round(($diff / $vFrom) * 100, 2);
                return [
                    'hs_code' => $r->hs_code,
                    'product_name' => $r->product_name,
                    "export_{$fromYear}_usd" => $vFrom,
                    "export_{$toYear}_usd" => $vTo,
                    'growth_usd' => $diff,
                    'growth_pct' => $pct,
                ];
            })
            ->sortByDesc('growth_pct')
            ->take($limit)
            ->values()
            ->all();
    }
}
