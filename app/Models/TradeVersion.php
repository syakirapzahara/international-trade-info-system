<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'trade_series_id',
    'version_number',
    'value_usd',
    'change_type',
    'status',
    'is_published',
    'notes',
    'submitted_by',
    'verified_by',
    'verified_at',
    'rejection_reason',
    'upload_batch_id',
])]
class TradeVersion extends Model
{
    public const STATUS_PENDING = 'pending_verification';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_DUPLICATE = 'duplicate_flagged';

    public const CHANGE_INITIAL = 'initial';
    public const CHANGE_REVISION = 'revision';
    public const CHANGE_DUPLICATE = 'duplicate_attempt';

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'value_usd' => 'decimal:2',
            'is_published' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(TradeSeries::class, 'trade_series_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function uploadBatch(): BelongsTo
    {
        return $this->belongsTo(UploadBatch::class);
    }
}
