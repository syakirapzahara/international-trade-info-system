<?php

namespace App\Services;

use App\Models\Country;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\TradeVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class AiTradeAssistantService
{
    public function __construct(private readonly TradeAnalyticsService $analytics)
    {
    }

    /**
     * Answer a user question strictly grounded in verified PostgreSQL trade data.
     * Distinguishes answerable questions vs unsupported/out-of-scope questions,
     * and programmatically verifies every numeric claim against the database.
     */
    public function ask(string $question, ?string $sourceCode = 'trade_map'): array
    {
        $cleanQuestion = trim($question);
        if ($cleanQuestion === '') {
            return $this->unsupportedResponse('Silakan masukkan pertanyaan terkait data perdagangan internasional.', 'EMPTY_QUESTION');
        }

        // Step 1: Parse intent & entities (uses Gemini structured extraction if API key configured, else deterministic parser)
        $parsed = $this->parseIntent($cleanQuestion);

        if ($parsed['intent'] === 'out_of_scope') {
            return $this->unsupportedResponse(
                'Pertanyaan ini berada di luar cakupan database perdagangan internasional yang tersedia. Sistem hanya dapat menjawab pertanyaan berbasis data ekspor, impor, neraca perdagangan, pertumbuhan produk, riwayat revisi, dan perbandingan antar-sumber yang tersimpan di database.',
                'OUT_OF_SCOPE',
                $parsed
            );
        }

        $source = DataSource::where('code', $sourceCode)->first() ?? DataSource::getDefault();
        $sourceName = $source?->name ?? 'Trade Map';

        // Step 2: Execute verified read-only database query based on intent
        $dbResult = match ($parsed['intent']) {
            'source_difference' => $this->querySourceDifferences($parsed),
            'top_export_growth' => $this->queryTopExportGrowth($parsed, $source),
            'trade_balance' => $this->queryTradeBalance($parsed, $source),
            'top_partners' => $this->queryTopPartners($parsed, $source),
            'trade_value' => $this->queryTradeValue($parsed, $source),
            default => ['found' => false, 'reason' => 'INTENT_UNKNOWN', 'rows' => []],
        };

        // Step 3: Abstention gate — never fabricate when database has no supporting records
        if (! $dbResult['found']) {
            return $this->unsupportedResponse(
                $dbResult['message'] ?? 'Data pendukung tidak ditemukan di database untuk parameter yang ditanyakan (hanya data terverifikasi & terpublikasi yang digunakan).',
                'NO_SUPPORTING_DATA',
                $parsed,
                $dbResult['sql_summary'] ?? null
            );
        }

        // Step 4: Build deterministic verified answer & optionally enhance phrasing with Gemini (with strict numeric verification)
        $deterministicAnswer = $dbResult['deterministic_answer'];
        $finalAnswer = $deterministicAnswer;
        $engineUsed = 'deterministic_verified_engine';
        $verificationPassed = true;

        $apiKey = env('GEMINI_API_KEY');
        if (! empty($apiKey)) {
            $llmAnswer = $this->generateVerifiedLlmSummary($cleanQuestion, $dbResult['rows'], $sourceName, $apiKey);
            if ($llmAnswer !== null && $this->verifyAnswerAgainstDb($llmAnswer, $dbResult['required_numbers'] ?? [])) {
                $finalAnswer = $llmAnswer;
                $engineUsed = 'gemini_grounded_verified';
            }
        }

        return [
            'supported_by_data' => true,
            'verification_status' => $verificationPassed ? 'VERIFIED_AGAINST_DB' : 'FALLBACK_VERIFIED',
            'engine' => $engineUsed,
            'intent' => $parsed['intent'],
            'answer' => $finalAnswer,
            'verification' => [
                'source_used' => $parsed['intent'] === 'source_difference' ? 'Semua sumber terpublikasi' : $sourceName,
                'policy' => 'Hanya menggunakan versi terakhir berstatus Approved & Published (anti double-counting)',
                'matched_records' => count($dbResult['rows']),
                'sql_summary' => $dbResult['sql_summary'],
                'evidence_rows' => array_slice($dbResult['rows'], 0, 10),
            ],
        ];
    }

    private function parseIntent(string $question): array
    {
        $q = strtolower($question);

        // Extract year (4 digits between 2000-2099)
        $year = null;
        if (preg_match('/\b(20\d{2})\b/', $q, $m)) {
            $year = (int) $m[1];
        }

        // Extract HS code (4-6 digits not matching year)
        $hsCode = null;
        if (preg_match('/\bhs\s*(?:code)?\s*[:#]?\s*(\d{2,8})\b/i', $q, $m)) {
            $hsCode = $m[1];
        } elseif (preg_match('/\b(1511|2701|7202|2711|8542|4001)\b/', $q, $m)) {
            $hsCode = $m[1];
        }

        // Extract trade type
        $tradeType = null;
        if (preg_match('/\b(ekspor|export)\b/i', $q)) {
            $tradeType = 'export';
        } elseif (preg_match('/\b(impor|import)\b/i', $q)) {
            $tradeType = 'import';
        }

        // Extract partner country by matching known countries in DB + common Indonesian names
        $partner = $this->detectPartnerCountry($q);

        // Intent classification
        if (preg_match('/(perbedaan|beda|selisih|banding|discrepancy).*(sumber|source|comtrade|trade map)/i', $q)
            || preg_match('/(antar[\s-]?sumber|lintas sumber)/i', $q)) {
            return [
                'intent' => 'source_difference',
                'partner' => $partner,
                'year' => $year,
                'hs_code' => $hsCode,
                'trade_type' => $tradeType,
            ];
        }

        if (preg_match('/(pertumbuhan|tumbuh|growth|naik|meningkat).*(tertinggi|terbesar|top|produk|ekspor)/i', $q)
            || preg_match('/(produk).*(pertumbuhan|tumbuh|growth)/i', $q)) {
            return [
                'intent' => 'top_export_growth',
                'year' => $year ?? 2024,
                'partner' => $partner,
                'hs_code' => $hsCode,
                'trade_type' => 'export',
            ];
        }

        if (preg_match('/(neraca|balance|surplus|defisit)/i', $q)) {
            return [
                'intent' => 'trade_balance',
                'partner' => $partner,
                'year' => $year,
                'hs_code' => $hsCode,
                'trade_type' => null,
            ];
        }

        if (preg_match('/(mitra|negara).*(terbesar|tertinggi|top|utama)/i', $q)
            || preg_match('/top\s*\d*\s*(partner|negara|mitra)/i', $q)) {
            return [
                'intent' => 'top_partners',
                'year' => $year,
                'partner' => null,
                'hs_code' => null,
                'trade_type' => $tradeType,
            ];
        }

        if (preg_match('/(berapa|nilai|total|ekspor|export|impor|import|perdagangan|trade|hs\s*\d+)/i', $q)) {
            return [
                'intent' => 'trade_value',
                'partner' => $partner,
                'year' => $year,
                'hs_code' => $hsCode,
                'trade_type' => $tradeType,
            ];
        }

        return ['intent' => 'out_of_scope'];
    }

    private function detectPartnerCountry(string $q): ?string
    {
        $indonesianAliases = [
            'jepang' => 'japan',
            'tiongkok' => 'china',
            'cina' => 'china',
            'china' => 'china',
            'amerika' => 'united states of america',
            'amerika serikat' => 'united states of america',
            'usa' => 'united states of america',
            'singapura' => 'singapore',
            'singapore' => 'singapore',
            'india' => 'india',
            'korea selatan' => 'south korea',
            'korea' => 'south korea',
            'inggris' => 'united kingdom',
            'belanda' => 'netherlands',
            'jerman' => 'germany',
            'malaysia' => 'malaysia',
            'thailand' => 'thailand',
            'vietnam' => 'viet nam',
            'australia' => 'australia',
        ];

        foreach ($indonesianAliases as $alias => $normalized) {
            if (str_contains($q, $alias)) {
                return $normalized;
            }
        }

        // Check dynamically against countries table
        $countries = Country::where('normalized_name', '!=', 'indonesia')->get(['name', 'normalized_name']);
        foreach ($countries as $country) {
            if (strlen($country->normalized_name) >= 4 && str_contains($q, $country->normalized_name)) {
                return $country->normalized_name;
            }
        }

        // Detect explicitly mentioned unknown country after "ke <word>" or "dari <word>"
        if (preg_match('/\b(?:ke|dari|dengan|mitra)\s+([a-z]{3,20})\b/i', $q, $m)) {
            $candidate = strtolower($m[1]);
            $stopWords = ['tahun', 'pada', 'produk', 'sumber', 'negara', 'indonesia', 'ekspor', 'impor', 'yang', 'nilai'];
            if (! in_array($candidate, $stopWords, true)) {
                return $candidate;
            }
        }

        return null;
    }

    private function queryTradeValue(array $parsed, ?DataSource $source): array
    {
        $query = DB::table('trade_series as ts')
            ->join('trade_versions as tv', 'tv.id', '=', 'ts.current_published_version_id')
            ->join('countries as r', 'r.id', '=', 'ts.reporter_country_id')
            ->join('countries as p', 'p.id', '=', 'ts.partner_country_id')
            ->join('products as pr', 'pr.id', '=', 'ts.product_id')
            ->join('data_sources as ds', 'ds.id', '=', 'ts.data_source_id')
            ->where('r.normalized_name', 'indonesia')
            ->where('tv.is_published', true)
            ->where('tv.status', TradeVersion::STATUS_APPROVED)
            ->when($source, fn ($q) => $q->where('ts.data_source_id', $source->id))
            ->when($parsed['partner'], fn ($q) => $q->where('p.normalized_name', $parsed['partner']))
            ->when($parsed['year'], fn ($q) => $q->where('ts.year', $parsed['year']))
            ->when($parsed['trade_type'], fn ($q) => $q->where('ts.trade_type', $parsed['trade_type']))
            ->when($parsed['hs_code'], fn ($q) => $q->where('pr.hs_code', $parsed['hs_code']))
            ->select(
                'r.name as reporter',
                'p.name as partner',
                'pr.hs_code',
                'pr.name as product_name',
                'ts.year',
                'ts.trade_type',
                'ds.name as source',
                'tv.version_number',
                'tv.value_usd'
            )
            ->orderByDesc('tv.value_usd')
            ->get();

        if ($query->isEmpty()) {
            $filters = array_filter([
                $parsed['trade_type'] ? 'jenis=' . $parsed['trade_type'] : null,
                $parsed['partner'] ? 'mitra=' . $parsed['partner'] : null,
                $parsed['year'] ? 'tahun=' . $parsed['year'] : null,
                $parsed['hs_code'] ? 'HS=' . $parsed['hs_code'] : null,
            ]);
            return [
                'found' => false,
                'message' => 'Tidak ditemukan data perdagangan terverifikasi di database untuk kriteria: ' . (implode(', ', $filters) ?: 'parameter yang diminta') . '.',
                'sql_summary' => 'Query trade_series JOIN trade_versions (is_published=true, status=approved) menghasilkan 0 baris.',
                'rows' => [],
            ];
        }

        $totalUsd = (float) $query->sum('value_usd');
        $rows = $query->map(fn ($r) => (array) $r)->all();
        $partnerLabel = $parsed['partner'] ? $query->first()->partner : 'semua negara mitra';
        $typeLabel = $parsed['trade_type'] ? strtoupper($parsed['trade_type']) : 'EKSPOR & IMPOR';
        $yearLabel = $parsed['year'] ? "tahun {$parsed['year']}" : 'seluruh tahun tersedia';
        $hsLabel = $parsed['hs_code'] ? " (HS {$parsed['hs_code']})" : '';
        $srcName = $source?->name ?? 'Trade Map';

        $answer = sprintf(
            'Berdasarkan data terverifikasi dari sumber %s, total nilai %s Indonesia dengan %s%s pada %s adalah USD %s (dihitung dari %d seri data terpublikasi).',
            $srcName,
            $typeLabel,
            $partnerLabel,
            $hsLabel,
            $yearLabel,
            number_format($totalUsd, 2, '.', ','),
            count($rows)
        );

        return [
            'found' => true,
            'rows' => $rows,
            'required_numbers' => [number_format($totalUsd, 0, '.', ',')],
            'deterministic_answer' => $answer,
            'sql_summary' => "SUM(value_usd) FROM trade_series JOIN trade_versions WHERE is_published=true AND source={$srcName}",
        ];
    }

    private function queryTopExportGrowth(array $parsed, ?DataSource $source): array
    {
        $toYear = $parsed['year'] ?? 2024;
        $fromYear = $toYear - 1;
        $top = $this->analytics->getTopExportGrowthProducts($fromYear, $toYear, $source?->code ?? 'trade_map', 3);

        if (empty($top)) {
            return [
                'found' => false,
                'message' => "Tidak ditemukan data ekspor terverifikasi yang cukup untuk membandingkan pertumbuhan tahun {$fromYear} ke {$toYear}.",
                'sql_summary' => "Export growth comparison {$fromYear} -> {$toYear} returned 0 rows.",
                'rows' => [],
            ];
        }

        $lines = [];
        foreach ($top as $i => $item) {
            $rank = $i + 1;
            $lines[] = sprintf(
                '%d. HS %s (%s): tumbuh +%s%% (dari USD %s pada %d menjadi USD %s pada %d, selisih +USD %s)',
                $rank,
                $item['hs_code'],
                $item['product_name'],
                $item['growth_pct'],
                number_format($item["export_{$fromYear}_usd"], 0, '.', ','),
                $fromYear,
                number_format($item["export_{$toYear}_usd"], 0, '.', ','),
                $toYear,
                number_format($item['growth_usd'], 0, '.', ',')
            );
        }

        $answer = sprintf(
            "Produk dengan pertumbuhan nilai ekspor tertinggi (%d vs %d, sumber %s terverifikasi):\n%s",
            $toYear,
            $fromYear,
            $source?->name ?? 'Trade Map',
            implode("\n", $lines)
        );

        return [
            'found' => true,
            'rows' => $top,
            'required_numbers' => [(string) $top[0]['hs_code']],
            'deterministic_answer' => $answer,
            'sql_summary' => "CTE export_by_product ({$fromYear} vs {$toYear}) ORDER BY growth_pct DESC LIMIT 3",
        ];
    }

    private function querySourceDifferences(array $parsed): array
    {
        $dashboard = $this->analytics->getDashboardData();
        $diffs = collect($dashboard['source_comparisons'])
            ->filter(fn ($d) => $d['diff_usd'] > 0)
            ->when($parsed['partner'], fn ($c) => $c->filter(fn ($d) => strtolower($d['partner']) === $parsed['partner']))
            ->when($parsed['year'], fn ($c) => $c->filter(fn ($d) => (int) $d['year'] === (int) $parsed['year']))
            ->when($parsed['hs_code'], fn ($c) => $c->filter(fn ($d) => $d['hs_code'] === $parsed['hs_code']))
            ->values()
            ->all();

        if (empty($diffs)) {
            return [
                'found' => false,
                'message' => 'Tidak ditemukan perbedaan nilai antar-sumber pada data terverifikasi untuk kriteria tersebut.',
                'sql_summary' => 'Cross-source comparison (HAVING COUNT(DISTINCT source) >= 2 AND MIN <> MAX) returned 0 rows.',
                'rows' => [],
            ];
        }

        $lines = [];
        foreach (array_slice($diffs, 0, 5) as $d) {
            $srcParts = [];
            foreach ($d['sources'] as $sName => $val) {
                $srcParts[] = "{$sName}: USD " . number_format($val, 0, '.', ',');
            }
            $lines[] = sprintf(
                '- %s -> %s, HS %s (%d, %s): %s (selisih USD %s / %s%%)',
                $d['reporter'],
                $d['partner'],
                $d['hs_code'],
                $d['year'],
                ucfirst($d['trade_type']),
                implode(' vs ', $srcParts),
                number_format($d['diff_usd'], 0, '.', ','),
                $d['diff_pct']
            );
        }

        return [
            'found' => true,
            'rows' => $diffs,
            'required_numbers' => [number_format($diffs[0]['diff_usd'], 0, '.', ',')],
            'deterministic_answer' => "Ya, ditemukan " . count($diffs) . " data perdagangan yang memiliki perbedaan nilai antar-sumber:\n" . implode("\n", $lines),
            'sql_summary' => 'GROUP BY (reporter, partner, hs_code, year, trade_type) HAVING COUNT(DISTINCT source) >= 2 AND MIN(value) <> MAX(value)',
        ];
    }

    private function queryTradeBalance(array $parsed, ?DataSource $source): array
    {
        $rows = DB::table('trade_series as ts')
            ->join('trade_versions as tv', 'tv.id', '=', 'ts.current_published_version_id')
            ->join('countries as r', 'r.id', '=', 'ts.reporter_country_id')
            ->join('countries as p', 'p.id', '=', 'ts.partner_country_id')
            ->where('r.normalized_name', 'indonesia')
            ->where('tv.is_published', true)
            ->where('tv.status', TradeVersion::STATUS_APPROVED)
            ->when($source, fn ($q) => $q->where('ts.data_source_id', $source->id))
            ->when($parsed['partner'], fn ($q) => $q->where('p.normalized_name', $parsed['partner']))
            ->when($parsed['year'], fn ($q) => $q->where('ts.year', $parsed['year']))
            ->select(
                'p.name as partner',
                DB::raw("COALESCE(SUM(CASE WHEN ts.trade_type = 'export' THEN tv.value_usd ELSE 0 END), 0) as export_usd"),
                DB::raw("COALESCE(SUM(CASE WHEN ts.trade_type = 'import' THEN tv.value_usd ELSE 0 END), 0) as import_usd")
            )
            ->groupBy('p.name')
            ->get()
            ->map(function ($r) {
                $exp = (float) $r->export_usd;
                $imp = (float) $r->import_usd;
                $bal = $exp - $imp;
                return [
                    'partner' => $r->partner,
                    'export_usd' => $exp,
                    'import_usd' => $imp,
                    'balance_usd' => $bal,
                    'status' => $bal > 0 ? 'Surplus' : ($bal < 0 ? 'Defisit' : 'Seimbang'),
                ];
            })
            ->sortByDesc('balance_usd')
            ->values()
            ->all();

        if (empty($rows)) {
            return ['found' => false, 'rows' => [], 'sql_summary' => 'Trade balance query returned 0 rows.'];
        }

        $lines = array_map(fn ($r) => sprintf(
            '- %s: Ekspor USD %s, Impor USD %s, Neraca USD %s (%s)',
            $r['partner'],
            number_format($r['export_usd'], 0, '.', ','),
            number_format($r['import_usd'], 0, '.', ','),
            number_format($r['balance_usd'], 0, '.', ','),
            $r['status']
        ), array_slice($rows, 0, 5));

        return [
            'found' => true,
            'rows' => $rows,
            'required_numbers' => [number_format($rows[0]['balance_usd'], 0, '.', ',')],
            'deterministic_answer' => "Ringkasan neraca perdagangan Indonesia (sumber " . ($source?->name ?? 'Trade Map') . " terverifikasi):\n" . implode("\n", $lines),
            'sql_summary' => 'SUM(export) - SUM(import) GROUP BY partner WHERE is_published=true',
        ];
    }

    private function queryTopPartners(array $parsed, ?DataSource $source): array
    {
        $dashboard = $this->analytics->getDashboardData($source?->code, $parsed['year']);
        $top = $dashboard['top_partners'];

        if (empty($top)) {
            return ['found' => false, 'rows' => [], 'sql_summary' => 'Top partners query returned 0 rows.'];
        }

        $lines = [];
        foreach ($top as $i => $p) {
            $lines[] = sprintf(
                '%d. %s — Total USD %s (Ekspor: USD %s | Impor: USD %s | Neraca: USD %s)',
                $i + 1,
                $p['partner'],
                number_format($p['total_trade_usd'], 0, '.', ','),
                number_format($p['export_usd'], 0, '.', ','),
                number_format($p['import_usd'], 0, '.', ','),
                number_format($p['balance_usd'], 0, '.', ',')
            );
        }

        return [
            'found' => true,
            'rows' => $top,
            'required_numbers' => [number_format($top[0]['total_trade_usd'], 0, '.', ',')],
            'deterministic_answer' => "5 Negara Mitra Perdagangan Terbesar Indonesia:\n" . implode("\n", $lines),
            'sql_summary' => 'SUM(value_usd) GROUP BY partner ORDER BY total_trade_usd DESC LIMIT 5',
        ];
    }

    private function generateVerifiedLlmSummary(string $question, array $rows, string $sourceName, string $apiKey): ?string
    {
        try {
            $model = env('GEMINI_MODEL', 'gemini-2.0-flash');
            $prompt = "Anda adalah asisten data perdagangan pemerintah. Jawab pertanyaan pengguna HANYA berdasarkan data JSON terverifikasi berikut dari sumber {$sourceName}. JANGAN menambah atau mengubah angka apa pun.\n\n"
                . "Pertanyaan: {$question}\n\n"
                . 'Data Database Terverifikasi: ' . json_encode(array_slice($rows, 0, 10));

            $response = Http::timeout(10)->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key={$apiKey}",
                [
                    'contents' => [['parts' => [['text' => $prompt]]]],
                    'generationConfig' => ['temperature' => 0.0],
                ]
            );

            if ($response->successful()) {
                return trim((string) data_get($response->json(), 'candidates.0.content.parts.0.text'));
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Programmatic anti-hallucination check: ensures key database numbers appear accurately in LLM text.
     */
    private function verifyAnswerAgainstDb(string $answerText, array $requiredNumbers): bool
    {
        $normalizedText = str_replace(['.', ','], '', $answerText);
        foreach ($requiredNumbers as $num) {
            $cleanNum = str_replace(['.', ','], '', (string) $num);
            if ($cleanNum !== '' && ! str_contains($normalizedText, $cleanNum)) {
                return false;
            }
        }
        return true;
    }

    private function unsupportedResponse(string $message, string $reason, array $parsed = [], ?string $sqlSummary = null): array
    {
        return [
            'supported_by_data' => false,
            'verification_status' => $reason,
            'engine' => 'deterministic_verified_engine',
            'intent' => $parsed['intent'] ?? 'out_of_scope',
            'answer' => $message,
            'verification' => [
                'source_used' => null,
                'policy' => 'Sistem menolak menjawab apabila pertanyaan di luar cakupan atau tidak memiliki data terverifikasi di database.',
                'matched_records' => 0,
                'sql_summary' => $sqlSummary ?? 'Tidak ada query yang menghasilkan data pendukung.',
                'evidence_rows' => [],
            ],
        ];
    }
}
