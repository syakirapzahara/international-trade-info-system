<?php

namespace App\Services;

use App\Exceptions\ConcurrencyConflictException;
use App\Models\AuditLog;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\TradeSeries;
use App\Models\TradeVersion;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class TradeService
{
    public static function cacheVersion(): int
    {
        return (int) Cache::get('trade_dashboard_cache_version', 1);
    }

    public static function invalidateDashboardCache(): void
    {
        if (! Cache::has('trade_dashboard_cache_version')) {
            Cache::forever('trade_dashboard_cache_version', 2);
        } else {
            Cache::increment('trade_dashboard_cache_version');
        }
    }

    /**
     * Submit a new trade record or revision.
     * Automatically distinguishes new data, duplicate attempts, and revisions.
     */
    public function submitRecord(
        array $payload,
        User $operator,
        ?int $expectedLockVersion = null,
        ?int $uploadBatchId = null,
        bool $recordDuplicateAttempt = true
    ): array {
        if (! $operator->isOperator()) {
            throw new InvalidArgumentException('Hanya pengguna dengan role Operator yang dapat mengajukan data.');
        }

        $reporter = Country::findOrCreateByName($payload['reporter']);
        $partner = Country::findOrCreateByName($payload['partner']);

        if ($reporter->id === $partner->id) {
            throw new InvalidArgumentException('Negara reporter dan negara mitra (partner) tidak boleh sama.');
        }

        $valueUsd = round((float) $payload['value_usd'], 2);
        if ($valueUsd < 0) {
            throw new InvalidArgumentException('Nilai perdagangan (USD) tidak boleh negatif.');
        }

        $year = (int) $payload['year'];
        if ($year < 1900 || $year > 2100) {
            throw new InvalidArgumentException('Tahun tidak valid.');
        }

        $tradeType = strtolower(trim($payload['trade_type']));
        if (! in_array($tradeType, ['export', 'import'], true)) {
            throw new InvalidArgumentException('Jenis perdagangan harus export atau import.');
        }

        $product = Product::findOrCreateByHsCode(
            (string) $payload['hs_code'],
            $payload['product_name'] ?? null
        );

        $source = isset($payload['data_source_id'])
            ? DataSource::findOrFail($payload['data_source_id'])
            : DataSource::findOrCreateByName((string) $payload['source']);

        $notes = $payload['notes'] ?? null;

        return DB::transaction(function () use (
            $reporter,
            $partner,
            $product,
            $year,
            $tradeType,
            $source,
            $valueUsd,
            $notes,
            $operator,
            $expectedLockVersion,
            $uploadBatchId,
            $recordDuplicateAttempt
        ) {
            $series = TradeSeries::where([
                'reporter_country_id' => $reporter->id,
                'partner_country_id' => $partner->id,
                'product_id' => $product->id,
                'year' => $year,
                'trade_type' => $tradeType,
                'data_source_id' => $source->id,
            ])->lockForUpdate()->first();

            // Case 1: Brand new trade series
            if (! $series) {
                $series = TradeSeries::create([
                    'reporter_country_id' => $reporter->id,
                    'partner_country_id' => $partner->id,
                    'product_id' => $product->id,
                    'year' => $year,
                    'trade_type' => $tradeType,
                    'data_source_id' => $source->id,
                    'lock_version' => 1,
                ]);

                $version = TradeVersion::create([
                    'trade_series_id' => $series->id,
                    'version_number' => 1,
                    'value_usd' => $valueUsd,
                    'change_type' => TradeVersion::CHANGE_INITIAL,
                    'status' => TradeVersion::STATUS_PENDING,
                    'is_published' => false,
                    'notes' => $notes,
                    'submitted_by' => $operator->id,
                    'upload_batch_id' => $uploadBatchId,
                ]);

                AuditLog::record(
                    'trade.created',
                    'TradeVersion',
                    $version->id,
                    null,
                    [
                        'trade_series_id' => $series->id,
                        'version_number' => 1,
                        'value_usd' => $valueUsd,
                        'status' => $version->status,
                    ],
                    $operator->id
                );

                self::invalidateDashboardCache();

                return ['outcome' => 'created', 'series' => $series, 'version' => $version];
            }

            // Optimistic locking check to prevent concurrent lost updates (Soal 4.2)
            if ($expectedLockVersion !== null && $series->lock_version !== $expectedLockVersion) {
                throw new ConcurrencyConflictException(
                    "Konflik pembaruan bersamaan terdeteksi (expected lock_version={$expectedLockVersion}, current={$series->lock_version}). Silakan muat ulang data terbaru sebelum mengajukan revisi."
                );
            }

            $maxVersion = (int) TradeVersion::where('trade_series_id', $series->id)->max('version_number');

            // Check duplicate against current published version OR any pending version
            $duplicateMatch = TradeVersion::where('trade_series_id', $series->id)
                ->where(function ($q) {
                    $q->where('is_published', true)
                        ->orWhere('status', TradeVersion::STATUS_PENDING);
                })
                ->where('value_usd', $valueUsd)
                ->first();

            if ($duplicateMatch) {
                $version = null;
                if ($recordDuplicateAttempt) {
                    $version = TradeVersion::create([
                        'trade_series_id' => $series->id,
                        'version_number' => $maxVersion + 1,
                        'value_usd' => $valueUsd,
                        'change_type' => TradeVersion::CHANGE_DUPLICATE,
                        'status' => TradeVersion::STATUS_DUPLICATE,
                        'is_published' => false,
                        'notes' => $notes ?: 'Terdeteksi duplikat identik dengan versi #' . $duplicateMatch->version_number,
                        'submitted_by' => $operator->id,
                        'upload_batch_id' => $uploadBatchId,
                    ]);

                    AuditLog::record(
                        'trade.duplicate_detected',
                        'TradeVersion',
                        $version->id,
                        ['matched_version_id' => $duplicateMatch->id],
                        ['value_usd' => $valueUsd, 'status' => TradeVersion::STATUS_DUPLICATE],
                        $operator->id
                    );

                    self::invalidateDashboardCache();
                }

                return ['outcome' => 'duplicate', 'series' => $series, 'version' => $version];
            }

            // Case 3: Revision (new value for existing series; does NOT overwrite published version until approved)
            $oldPublished = $series->publishedVersion;
            $version = TradeVersion::create([
                'trade_series_id' => $series->id,
                'version_number' => $maxVersion + 1,
                'value_usd' => $valueUsd,
                'change_type' => TradeVersion::CHANGE_REVISION,
                'status' => TradeVersion::STATUS_PENDING,
                'is_published' => false,
                'notes' => $notes,
                'submitted_by' => $operator->id,
                'upload_batch_id' => $uploadBatchId,
            ]);

            $series->increment('lock_version');

            AuditLog::record(
                'trade.revision_submitted',
                'TradeVersion',
                $version->id,
                $oldPublished ? ['published_value_usd' => $oldPublished->value_usd, 'published_version' => $oldPublished->version_number] : null,
                ['proposed_value_usd' => $valueUsd, 'version_number' => $version->version_number, 'status' => $version->status],
                $operator->id
            );

            self::invalidateDashboardCache();

            return ['outcome' => 'revision', 'series' => $series->fresh(), 'version' => $version];
        });
    }

    /**
     * Approve a pending version and publish it atomically.
     */
    public function approveVersion(TradeVersion $version, User $verifikator): TradeVersion
    {
        if (! $verifikator->isVerifikator()) {
            throw new InvalidArgumentException('Hanya Verifikator yang dapat menyetujui data.');
        }

        if ($version->submitted_by === $verifikator->id) {
            throw new InvalidArgumentException('Pengguna tidak diperbolehkan menyetujui data yang diajukannya sendiri.');
        }

        if ($version->status !== TradeVersion::STATUS_PENDING) {
            throw new InvalidArgumentException('Hanya data berstatus Pending Verification yang dapat disetujui.');
        }

        return DB::transaction(function () use ($version, $verifikator) {
            $series = TradeSeries::where('id', $version->trade_series_id)->lockForUpdate()->firstOrFail();
            $lockedVersion = TradeVersion::where('id', $version->id)->lockForUpdate()->firstOrFail();

            if ($lockedVersion->status !== TradeVersion::STATUS_PENDING) {
                throw new InvalidArgumentException('Status data sudah berubah sebelum diverifikasi.');
            }

            $previousPublished = TradeVersion::where('trade_series_id', $series->id)
                ->where('is_published', true)
                ->first();

            if ($previousPublished) {
                $previousPublished->update(['is_published' => false]);
            }

            $lockedVersion->update([
                'status' => TradeVersion::STATUS_APPROVED,
                'is_published' => true,
                'verified_by' => $verifikator->id,
                'verified_at' => now(),
                'rejection_reason' => null,
            ]);

            $series->update([
                'current_published_version_id' => $lockedVersion->id,
                'lock_version' => $series->lock_version + 1,
            ]);

            AuditLog::record(
                'trade.approved',
                'TradeVersion',
                $lockedVersion->id,
                $previousPublished ? [
                    'previous_published_version_id' => $previousPublished->id,
                    'previous_value_usd' => $previousPublished->value_usd,
                ] : null,
                [
                    'published_version_id' => $lockedVersion->id,
                    'value_usd' => $lockedVersion->value_usd,
                    'verified_by' => $verifikator->id,
                ],
                $verifikator->id
            );

            // Immediately invalidate dashboard & analytics cache (Soal 4.5)
            self::invalidateDashboardCache();

            return $lockedVersion->fresh();
        });
    }

    /**
     * Reject a pending version with a mandatory reason.
     */
    public function rejectVersion(TradeVersion $version, User $verifikator, string $reason): TradeVersion
    {
        if (! $verifikator->isVerifikator()) {
            throw new InvalidArgumentException('Hanya Verifikator yang dapat menolak data.');
        }

        if ($version->submitted_by === $verifikator->id) {
            throw new InvalidArgumentException('Pengguna tidak diperbolehkan memverifikasi data yang diajukannya sendiri.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Verifikator wajib memberikan alasan penolakan.');
        }

        if ($version->status !== TradeVersion::STATUS_PENDING) {
            throw new InvalidArgumentException('Hanya data berstatus Pending Verification yang dapat ditolak.');
        }

        return DB::transaction(function () use ($version, $verifikator, $trimmedReason) {
            $lockedVersion = TradeVersion::where('id', $version->id)->lockForUpdate()->firstOrFail();

            $lockedVersion->update([
                'status' => TradeVersion::STATUS_REJECTED,
                'is_published' => false,
                'verified_by' => $verifikator->id,
                'verified_at' => now(),
                'rejection_reason' => $trimmedReason,
            ]);

            AuditLog::record(
                'trade.rejected',
                'TradeVersion',
                $lockedVersion->id,
                ['status' => TradeVersion::STATUS_PENDING],
                [
                    'status' => TradeVersion::STATUS_REJECTED,
                    'rejection_reason' => $trimmedReason,
                    'verified_by' => $verifikator->id,
                ],
                $verifikator->id
            );

            self::invalidateDashboardCache();

            return $lockedVersion->fresh();
        });
    }
}
