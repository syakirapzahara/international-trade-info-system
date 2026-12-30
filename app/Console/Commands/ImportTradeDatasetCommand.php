<?php

namespace App\Console\Commands;

use App\Models\Country;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\TradeSeries;
use App\Models\TradeVersion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

class ImportTradeDatasetCommand extends Command
{
    protected $signature = 'trade:import-dataset
        {--path=Dataset : Relative or absolute path to Dataset folder containing export/ and import/}
        {--limit-files=0 : Max number of XLS files per direction (0 = all files)}
        {--source=trade_map : Data source code}';

    protected $description = 'Import real Trade Map .xls files from Dataset/export and Dataset/import into PostgreSQL';

    public function handle(): int
    {
        $basePath = $this->option('path');
        if (! str_starts_with($basePath, DIRECTORY_SEPARATOR) && ! preg_match('/^[A-Za-z]:/', $basePath)) {
            $basePath = base_path($basePath);
        }

        if (! is_dir($basePath)) {
            $this->error("Dataset directory not found: {$basePath}");
            return self::FAILURE;
        }

        $source = DataSource::where('code', $this->option('source'))->first();
        $operator = User::where('role', User::ROLE_OPERATOR)->first();
        $verifikator = User::where('role', User::ROLE_VERIFIKATOR)->first();

        if (! $source || ! $operator || ! $verifikator) {
            $this->error('Please run php artisan db:seed first to create base users and data sources.');
            return self::FAILURE;
        }

        $indonesia = Country::findOrCreateByName('Indonesia', 'IDN');
        $limitFiles = (int) $this->option('limit-files');

        $directions = [
            'export' => $basePath . DIRECTORY_SEPARATOR . 'export',
            'import' => $basePath . DIRECTORY_SEPARATOR . 'import',
        ];

        $totalImported = 0;
        $totalFiles = 0;
        $productCache = Product::pluck('id', 'hs_code')->toArray();

        foreach ($directions as $tradeType => $dir) {
            if (! is_dir($dir)) {
                continue;
            }

            $files = glob($dir . DIRECTORY_SEPARATOR . '*.xls') ?: [];
            sort($files);

            if ($limitFiles > 0) {
                $files = array_slice($files, 0, $limitFiles);
            }

            $this->info("Importing {$tradeType} files (" . count($files) . " files)...");

            foreach ($files as $file) {
                $basename = pathinfo($file, PATHINFO_FILENAME);
                $partnerRaw = preg_replace('/(_?(export|import|impor|ekspor)(_clean)?)$/i', '', $basename);
                $partnerRaw = trim(str_replace(['__', '_'], ' ', $partnerRaw));

                if ($partnerRaw === '' || strtolower($partnerRaw) === 'indonesia') {
                    continue;
                }

                $partner = Country::findOrCreateByName($partnerRaw);
                if ($partner->id === $indonesia->id) {
                    continue;
                }

                try {
                    $spreadsheet = IOFactory::load($file);
                    $sheet = $spreadsheet->getActiveSheet();
                    $rows = $sheet->toArray(null, true, false, false);
                } catch (\Throwable $e) {
                    $this->warn("Skipped {$basename}: " . $e->getMessage());
                    continue;
                }

                // Locate header row containing HsCode and Value in YYYY
                $headerIdx = null;
                $yearCols = [];
                $hsCol = 0;
                $labelCol = 1;

                foreach ($rows as $idx => $row) {
                    foreach ($row as $colIdx => $cell) {
                        $val = trim((string) $cell);
                        if (strcasecmp($val, 'HsCode') === 0 || strcasecmp($val, 'Code') === 0) {
                            $headerIdx = $idx;
                            $hsCol = $colIdx;
                            $labelCol = $colIdx + 1;
                        }
                        if (preg_match('/Value\s+in\s+(20\d{2})/i', $val, $m)) {
                            $yearCols[$colIdx] = (int) $m[1];
                        }
                    }
                    if ($headerIdx !== null && ! empty($yearCols)) {
                        break;
                    }
                }

                if ($headerIdx === null || empty($yearCols)) {
                    $spreadsheet->disconnectWorksheets();
                    unset($spreadsheet);
                    continue;
                }

                $batchSeriesRows = [];
                $now = now()->toDateTimeString();

                for ($i = $headerIdx + 1; $i < count($rows); $i++) {
                    $row = $rows[$i];
                    $rawHs = trim(ltrim((string) ($row[$hsCol] ?? ''), "'"));
                    if ($rawHs === '' || ! preg_match('/^\d{2,10}$/', $rawHs)) {
                        continue;
                    }

                    $label = trim((string) ($row[$labelCol] ?? ''));
                    if (! isset($productCache[$rawHs])) {
                        $prod = Product::findOrCreateByHsCode($rawHs, $label ?: ('HS ' . $rawHs));
                        $productCache[$rawHs] = $prod->id;
                    }
                    $productId = $productCache[$rawHs];

                    foreach ($yearCols as $colIdx => $year) {
                        $rawVal = $row[$colIdx] ?? null;
                        if ($rawVal === null || $rawVal === '') {
                            continue;
                        }
                        $numVal = is_numeric($rawVal) ? (float) $rawVal : (float) preg_replace('/[^0-9.\-]/', '', (string) $rawVal);
                        if ($numVal <= 0) {
                            continue;
                        }

                        $batchSeriesRows[] = [
                            'reporter_country_id' => $indonesia->id,
                            'partner_country_id' => $partner->id,
                            'product_id' => $productId,
                            'year' => $year,
                            'trade_type' => $tradeType,
                            'data_source_id' => $source->id,
                            'value_usd' => round($numVal, 2),
                        ];
                    }
                }

                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);

                if (empty($batchSeriesRows)) {
                    continue;
                }

                DB::transaction(function () use ($batchSeriesRows, $operator, $verifikator, $now, &$totalImported) {
                    foreach (array_chunk($batchSeriesRows, 500) as $chunk) {
                        $seriesInsert = array_map(fn ($r) => [
                            'reporter_country_id' => $r['reporter_country_id'],
                            'partner_country_id' => $r['partner_country_id'],
                            'product_id' => $r['product_id'],
                            'year' => $r['year'],
                            'trade_type' => $r['trade_type'],
                            'data_source_id' => $r['data_source_id'],
                            'lock_version' => 1,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ], $chunk);

                        DB::table('trade_series')->upsert(
                            $seriesInsert,
                            ['reporter_country_id', 'partner_country_id', 'product_id', 'year', 'trade_type', 'data_source_id'],
                            ['updated_at']
                        );

                        // Map back series IDs for this partner/type/source
                        $partnerId = $chunk[0]['partner_country_id'];
                        $reporterId = $chunk[0]['reporter_country_id'];
                        $tradeType = $chunk[0]['trade_type'];
                        $sourceId = $chunk[0]['data_source_id'];

                        $existingSeries = DB::table('trade_series')
                            ->where('reporter_country_id', $reporterId)
                            ->where('partner_country_id', $partnerId)
                            ->where('trade_type', $tradeType)
                            ->where('data_source_id', $sourceId)
                            ->whereNull('current_published_version_id')
                            ->get(['id', 'product_id', 'year']);

                        $idMap = [];
                        foreach ($existingSeries as $s) {
                            $idMap[$s->product_id . ':' . $s->year] = $s->id;
                        }

                        $versionInsert = [];
                        $seriesIdsToPublish = [];
                        foreach ($chunk as $r) {
                            $key = $r['product_id'] . ':' . $r['year'];
                            if (! isset($idMap[$key])) {
                                continue;
                            }
                            $sid = $idMap[$key];
                            $seriesIdsToPublish[] = $sid;
                            $versionInsert[] = [
                                'trade_series_id' => $sid,
                                'version_number' => 1,
                                'value_usd' => $r['value_usd'],
                                'change_type' => TradeVersion::CHANGE_INITIAL,
                                'status' => TradeVersion::STATUS_APPROVED,
                                'is_published' => true,
                                'notes' => 'Imported from Trade Map Dataset',
                                'submitted_by' => $operator->id,
                                'verified_by' => $verifikator->id,
                                'verified_at' => $now,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                            unset($idMap[$key]);
                        }

                        if (! empty($versionInsert)) {
                            DB::table('trade_versions')->upsert(
                                $versionInsert,
                                ['trade_series_id', 'version_number'],
                                ['updated_at']
                            );

                            // Link current_published_version_id in one set-based UPDATE
                            DB::statement('
                                UPDATE trade_series ts
                                SET current_published_version_id = tv.id
                                FROM trade_versions tv
                                WHERE tv.trade_series_id = ts.id
                                  AND tv.is_published = TRUE
                                  AND ts.current_published_version_id IS NULL
                                  AND ts.id = ANY(?)
                            ', ['{' . implode(',', array_unique($seriesIdsToPublish)) . '}']);

                            $totalImported += count($versionInsert);
                        }
                    }
                });

                $totalFiles++;
                if ($totalFiles % 25 === 0) {
                    $this->line("  Processed {$totalFiles} files, {$totalImported} trade records imported...");
                }
            }
        }

        $this->info("Done! Processed {$totalFiles} files, imported {$totalImported} new published trade records.");
        return self::SUCCESS;
    }
}
