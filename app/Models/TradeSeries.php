<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'reporter_country_id',
    'partner_country_id',
    'product_id',
    'year',
    'trade_type',
    'data_source_id',
    'current_published_version_id',
    'lock_version',
])]
class TradeSeries extends Model
{
    protected $table = 'trade_series';

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'lock_version' => 'integer',
        ];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'reporter_country_id');
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'partner_country_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(TradeVersion::class, 'trade_series_id')->orderByDesc('version_number');
    }

    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(TradeVersion::class, 'current_published_version_id');
    }

    public function latestVersion(): HasOne
    {
        return $this->hasOne(TradeVersion::class, 'trade_series_id')->latestOfMany('version_number');
    }
}
