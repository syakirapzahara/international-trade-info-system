<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\TradeSeries;
use App\Models\TradeVersion;
use App\Models\UploadBatch;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;

class TradeImportService
{
    public function __construct(private readonly TradeService $tradeService)
    {
    }

    /**
     * Parse and validate a CSV/XLS/XLSX file BEFORE saving to database.
     * Detects duplicate file uploads, in-file duplicates, DB duplicates, revisions, and incomplete rows.
     */
    public function validateFile(
        string $filePath,
        string $originalFilename,
        int $defaultSourceId,
        ?string $fallbackPartner = null,
        ?string $fallbackTradeType = null
    ): array {
        $fileHash = hash_file('sha256', $filePath);
        $existingBatch = UploadBatch::where('file_hash', $fileHash)->first();

        $defaultSource = DataSource::findOrFail($defaultSourceId);

        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $rawRows = $sheet->toArray(null, true, false, false);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        $normalizedRows = $this->extractRows($rawRows, $originalFilename, $defaultSource->name, $fallbackPartner, $fallbackTradeType);

        $summary = [
            'total' => 0,
            'new' => 0,
            'revision' => 0,
            'duplicate' => 0,
            'error' => 0,
        ];

        $seenInFile = [];
        $validatedRows = [];

        foreach ($normalizedRows as $idx => $item) {
            $summary['total']++;
            $rowNum = $item['_row'] ?? ($idx + 2);

            $errors = $this->validateRowFields($item);
            if (! empty($errors)) {
                $summary['error']++;
                $validatedRows[] = array_merge($item, [
                    'row_number' => $rowNum,
                    'classification' => 'error',
                    'message' => implode('; ', $errors),
                ]);
                continue;
            }

            [, $repNorm] = Country::normalize($item['reporter']);
            [, $partNorm] = Country::normalize($item['partner']);
            $hsCode = trim(ltrim((string) $item['hs_code'], "'"));
            $year = (int) $item['year'];
            $type = strtolower(trim($item['trade_type']));
            $sourceCode = Str::slug(trim($item['source']), '_');
            $valueUsd = round((float) $item['value_usd'], 2);

            $seriesKey = implode('|', [$repNorm, $partNorm, $hsCode, $year, $type, $sourceCode]);
            $exactKey = $seriesKey . '|' . number_format($valueUsd, 2, '.', '');

            // Check in-file exact duplicate
            if (isset($seenInFile[$exactKey])) {
                $summary['duplicate']++;
                $validatedRows[] = array_merge($item, [
                    'row_number' => $rowNum,
                    'classification' => 'duplicate',
                    'message' => 'Duplikat identik dengan baris #' . $seenInFile[$exactKey] . ' di dalam file yang sama',
                ]);
                continue;
            }
            $seenInFile[$exactKey] = $rowNum;

            // Check against database
            $dbCheck = $this->classifyAgainstDatabase($repNorm, $partNorm, $hsCode, $year, $type, $sourceCode, $valueUsd);
            $summary[$dbCheck['classification']]++;

            $validatedRows[] = array_merge($item, [
                'row_number' => $rowNum,
                'classification' => $dbCheck['classification'],
                'message' => $dbCheck['message'],
                'existing_value_usd' => $dbCheck['existing_value_usd'] ?? null,
            ]);
        }

        $token = (string) Str::uuid();
        $previewPayload = [
            'token' => $token,
            'filename' => $originalFilename,
            'file_hash' => $fileHash,
            'default_source_id' => $defaultSourceId,
            'is_duplicate_file' => $existingBatch !== null,
            'existing_batch' => $existingBatch ? [
                'id' => $existingBatch->id,
                'filename' => $existingBatch->filename,
                'created_at' => $existingBatch->created_at?->toDateTimeString(),
            ] : null,
            'summary' => $summary,
            'rows' => $validatedRows,
        ];

        Cache::put('trade_import_preview:' . $token, $previewPayload, now()->addMinutes(30));

        return $previewPayload;
    }

    /**
     * Commit a validated preview into pending_verification records.
     */
    public function commitPreview(string $token, User $operator, bool $allowDuplicateFile = false): UploadBatch
    {
        $preview = Cache::get('trade_import_preview:' . $token);
        if (! $preview) {
            throw new InvalidArgumentException('Sesi validasi file sudah kedaluwarsa. Silakan unggah ulang file.');
        }

        if ($preview['is_duplicate_file'] && ! $allowDuplicateFile) {
            throw new InvalidArgumentException(
                'File identik sudah pernah diunggah sebelumnya (Batch #' . $preview['existing_batch']['id'] . '). Pengunggahan ulang diblokir untuk mencegah duplikasi data.'
            );
        }

        // Re-check file hash right before commit to prevent double-submit race condition
        if (! $allowDuplicateFile && UploadBatch::where('file_hash', $preview['file_hash'])->exists()) {
            throw new InvalidArgumentException('File identik sudah diproses. Pengunggahan ganda dicegah.');
        }

        $batch = UploadBatch::create([
            'uploaded_by' => $operator->id,
            'data_source_id' => $preview['default_source_id'],
            'filename' => $preview['filename'],
            'file_hash' => $preview['file_hash'],
            'total_rows' => $preview['summary']['total'],
            'status' => 'processing',
        ]);

        $inserted = 0;
        $revisions = 0;
        $duplicates = 0;
        $errors = 0;

        foreach ($preview['rows'] as $row) {
            if ($row['classification'] === 'error') {
                $errors++;
                continue;
            }

            if ($row['classification'] === 'duplicate') {
                $duplicates++;
                // Optionally log duplicate attempt without publishing
                try {
                    $this->tradeService->submitRecord($row, $operator, null, $batch->id, true);
                } catch (\Throwable) {
                    // ignore
                }
                continue;
            }

            try {
                $res = $this->tradeService->submitRecord($row, $operator, null, $batch->id, true);
                if ($res['outcome'] === 'created') {
                    $inserted++;
                } elseif ($res['outcome'] === 'revision') {
                    $revisions++;
                } elseif ($res['outcome'] === 'duplicate') {
                    $duplicates++;
                }
            } catch (\Throwable) {
                $errors++;
            }
        }

        $batch->update([
            'inserted_rows' => $inserted,
            'revision_rows' => $revisions,
            'duplicate_rows' => $duplicates,
            'error_rows' => $errors,
            'status' => 'completed',
            'validation_summary' => [
                'preview_summary' => $preview['summary'],
                'committed' => compact('inserted', 'revisions', 'duplicates', 'errors'),
            ],
        ]);

        AuditLog::record(
            'upload.completed',
            'UploadBatch',
            $batch->id,
            null,
            [
                'filename' => $batch->filename,
                'file_hash' => $batch->file_hash,
                'inserted' => $inserted,
                'revisions' => $revisions,
                'duplicates' => $duplicates,
                'errors' => $errors,
            ],
            $operator->id
        );

        Cache::forget('trade_import_preview:' . $token);

        return $batch->fresh();
    }

    private function extractRows(
        array $rawRows,
        string $filename,
        string $defaultSourceName,
        ?string $fallbackPartner,
        ?string $fallbackTradeType
    ): array {
        if (empty($rawRows)) {
            return [];
        }

        // Detect Trade Map wide format ("HsCode" + "Value in YYYY")
        foreach ($rawRows as $idx => $row) {
            $yearCols = [];
            $hsCol = null;
            $labelCol = null;

            foreach ($row as $colIdx => $cell) {
                $val = trim((string) $cell);
                if (strcasecmp($val, 'HsCode') === 0 || strcasecmp($val, 'Code') === 0) {
                    $hsCol = $colIdx;
                    $labelCol = $colIdx + 1;
                }
                if (preg_match('/Value\s+in\s+(20\d{2})/i', $val, $m)) {
                    $yearCols[$colIdx] = (int) $m[1];
                }
            }

            if ($hsCol !== null && ! empty($yearCols)) {
                $basename = pathinfo($filename, PATHINFO_FILENAME);
                $partnerName = $fallbackPartner ?: trim(str_replace(['__', '_'], ' ', (string) preg_replace('/(_?(export|import|impor|ekspor)(_clean)?)$/i', '', $basename)));
                $detectedType = $fallbackTradeType ?: (preg_match('/impor/i', $basename) ? 'import' : 'export');

                $extracted = [];
                for ($i = $idx + 1; $i < count($rawRows); $i++) {
                    $r = $rawRows[$i];
                    $hs = trim(ltrim((string) ($r[$hsCol] ?? ''), "'"));
                    if ($hs === '' || ! preg_match('/^\d{2,10}$/', $hs)) {
                        continue;
                    }
                    $label = trim((string) ($r[$labelCol] ?? ''));
                    foreach ($yearCols as $cIdx => $yr) {
                        $rawV = $r[$cIdx] ?? null;
                        if ($rawV === null || trim((string) $rawV) === '') {
                            continue;
                        }
                        $numV = is_numeric($rawV) ? (float) $rawV : (float) preg_replace('/[^0-9.\-]/', '', (string) $rawV);
                        $extracted[] = [
                            '_row' => $i + 1,
                            'reporter' => 'Indonesia',
                            'partner' => $partnerName,
                            'hs_code' => $hs,
                            'product_name' => $label ?: ('HS ' . $hs),
                            'year' => $yr,
                            'trade_type' => $detectedType,
                            'value_usd' => $numV,
                            'source' => $defaultSourceName,
                        ];
                    }
                }
                return $extracted;
            }
        }

        // Standard flat table format (CSV / Excel with reporter, partner, hs_code, year, trade_type, value_usd, source)
        $headers = array_map(fn ($h) => strtolower(trim((string) $h)), $rawRows[0]);
        $map = [
            'reporter' => $this->findCol($headers, ['reporter', 'negara_reporter', 'negara reporter']),
            'partner' => $this->findCol($headers, ['partner', 'negara_mitra', 'negara mitra']),
            'hs_code' => $this->findCol($headers, ['hs_code', 'hs code', 'hscode', 'kode_hs', 'kode hs']),
            'product_name' => $this->findCol($headers, ['product_name', 'product', 'produk', 'nama_produk']),
            'year' => $this->findCol($headers, ['year', 'tahun']),
            'trade_type' => $this->findCol($headers, ['trade_type', 'jenis', 'type', 'jenis_perdagangan']),
            'value_usd' => $this->findCol($headers, ['value_usd', 'nilai_usd', 'nilai (usd)', 'nilai', 'value']),
            'source' => $this->findCol($headers, ['source', 'sumber', 'data_source']),
        ];

        $extracted = [];
        for ($i = 1; $i < count($rawRows); $i++) {
            $r = $rawRows[$i];
            if (empty(array_filter($r, fn ($v) => $v !== null && trim((string) $v) !== ''))) {
                continue;
            }

            $rawVal = $map['value_usd'] !== null ? ($r[$map['value_usd']] ?? null) : null;
            $cleanVal = is_numeric($rawVal) ? (float) $rawVal : ($rawVal !== null ? preg_replace('/[^0-9.\-]/', '', str_replace(',', '', (string) $rawVal)) : null);

            $extracted[] = [
                '_row' => $i + 1,
                'reporter' => $map['reporter'] !== null ? trim((string) ($r[$map['reporter']] ?? '')) : '',
                'partner' => $map['partner'] !== null ? trim((string) ($r[$map['partner']] ?? '')) : '',
                'hs_code' => $map['hs_code'] !== null ? trim(ltrim((string) ($r[$map['hs_code']] ?? ''), "'")) : '',
                'product_name' => $map['product_name'] !== null ? trim((string) ($r[$map['product_name']] ?? '')) : '',
                'year' => $map['year'] !== null ? trim((string) ($r[$map['year']] ?? '')) : '',
                'trade_type' => $map['trade_type'] !== null ? strtolower(trim((string) ($r[$map['trade_type']] ?? ''))) : '',
                'value_usd' => $cleanVal,
                'source' => ($map['source'] !== null && trim((string) ($r[$map['source']] ?? '')) !== '')
                    ? trim((string) $r[$map['source']])
                    : $defaultSourceName,
            ];
        }

        return $extracted;
    }

    private function findCol(array $headers, array $candidates): ?int
    {
        foreach ($candidates as $cand) {
            $idx = array_search($cand, $headers, true);
            if ($idx !== false) {
                return (int) $idx;
            }
        }
        return null;
    }

    private function validateRowFields(array $item): array
    {
        $errors = [];
        if (trim((string) ($item['reporter'] ?? '')) === '') {
            $errors[] = 'Reporter kosong';
        }
        if (trim((string) ($item['partner'] ?? '')) === '') {
            $errors[] = 'Partner kosong';
        }
        if (strcasecmp((string) ($item['reporter'] ?? ''), (string) ($item['partner'] ?? '')) === 0 && ($item['reporter'] ?? '') !== '') {
            $errors[] = 'Reporter dan Partner sama';
        }
        if (trim((string) ($item['hs_code'] ?? '')) === '') {
            $errors[] = 'HS Code kosong';
        }
        $year = (int) ($item['year'] ?? 0);
        if ($year < 1900 || $year > 2100) {
            $errors[] = 'Tahun tidak valid';
        }
        if (! in_array(strtolower(trim((string) ($item['trade_type'] ?? ''))), ['export', 'import'], true)) {
            $errors[] = 'Jenis harus export/import';
        }
        if ($item['value_usd'] === null || $item['value_usd'] === '' || ! is_numeric($item['value_usd']) || (float) $item['value_usd'] < 0) {
            $errors[] = 'Nilai USD tidak valid';
        }

        return $errors;
    }

    private function classifyAgainstDatabase(
        string $repNorm,
        string $partNorm,
        string $hsCode,
        int $year,
        string $tradeType,
        string $sourceCode,
        float $valueUsd
    ): array {
        $reporter = Country::where('normalized_name', $repNorm)->first();
        $partner = Country::where('normalized_name', $partNorm)->first();
        $product = Product::where('hs_code', $hsCode)->first();
        $source = DataSource::where('code', $sourceCode)->first();

        if (! $reporter || ! $partner || ! $product || ! $source) {
            return ['classification' => 'new', 'message' => 'Data baru (akan masuk antrean Pending Verification)'];
        }

        $series = TradeSeries::where([
            'reporter_country_id' => $reporter->id,
            'partner_country_id' => $partner->id,
            'product_id' => $product->id,
            'year' => $year,
            'trade_type' => $tradeType,
            'data_source_id' => $source->id,
        ])->with('publishedVersion')->first();

        if (! $series) {
            return ['classification' => 'new', 'message' => 'Data baru untuk sumber ' . $source->name];
        }

        $matchingVal = TradeVersion::where('trade_series_id', $series->id)
            ->where(function ($q) {
                $q->where('is_published', true)
                    ->orWhere('status', TradeVersion::STATUS_PENDING);
            })
            ->where('value_usd', $valueUsd)
            ->first();

        if ($matchingVal) {
            return [
                'classification' => 'duplicate',
                'message' => 'Duplikat identik dengan versi #' . $matchingVal->version_number . ' (' . $matchingVal->status . ')',
                'existing_value_usd' => (float) $matchingVal->value_usd,
            ];
        }

        $existingVal = $series->publishedVersion ? (float) $series->publishedVersion->value_usd : null;

        return [
            'classification' => 'revision',
            'message' => 'Usulan revisi atas data eksisting (versi terpublikasi tidak berubah sampai disetujui)',
            'existing_value_usd' => $existingVal,
        ];
    }
}
