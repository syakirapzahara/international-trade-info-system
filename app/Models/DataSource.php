<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable(['code', 'name', 'description', 'priority', 'is_default', 'is_active'])]
class DataSource extends Model
{
    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'priority' => 'integer',
        ];
    }

    public static function findOrCreateByName(string $name): self
    {
        $clean = trim($name);
        $code = Str::slug($clean, '_');

        return self::firstOrCreate(
            ['code' => $code],
            ['name' => $clean, 'priority' => 100, 'is_default' => false, 'is_active' => true]
        );
    }

    public static function getDefault(): ?self
    {
        return self::where('is_default', true)->first()
            ?? self::orderBy('priority')->first();
    }

    public function tradeSeries(): HasMany
    {
        return $this->hasMany(TradeSeries::class);
    }

    public function uploadBatches(): HasMany
    {
        return $this->hasMany(UploadBatch::class);
    }
}
