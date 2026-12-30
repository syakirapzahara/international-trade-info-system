<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['hs_code', 'name', 'description'])]
class Product extends Model
{
    public static function findOrCreateByHsCode(string $hsCode, ?string $name = null, ?string $description = null): self
    {
        $code = trim(ltrim($hsCode, "'"));
        $product = self::where('hs_code', $code)->first();

        if ($product) {
            if ($name && ($product->name === 'HS ' . $code || strlen($name) > strlen($product->name))) {
                $product->update([
                    'name' => mb_substr(trim($name), 0, 255),
                    'description' => $description ?? $product->description,
                ]);
            }
            return $product;
        }

        return self::create([
            'hs_code' => $code,
            'name' => mb_substr(trim($name ?: 'HS ' . $code), 0, 255),
            'description' => $description,
        ]);
    }

    public function tradeSeries(): HasMany
    {
        return $this->hasMany(TradeSeries::class);
    }
}
