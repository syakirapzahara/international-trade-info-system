<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'uploaded_by',
    'data_source_id',
    'filename',
    'file_hash',
    'total_rows',
    'inserted_rows',
    'revision_rows',
    'duplicate_rows',
    'error_rows',
    'status',
    'validation_summary',
])]
class UploadBatch extends Model
{
    protected function casts(): array
    {
        return [
            'validation_summary' => 'array',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(TradeVersion::class);
    }
}
