<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['iso_code', 'name', 'normalized_name'])]
class Country extends Model
{
    /**
     * Known typo / alias mappings discovered in raw Trade Map dataset filenames.
     */
    private const ALIASES = [
        'bostwana' => ['Botswana', 'botswana'],
        'solomond island' => ['Solomon Islands', 'solomon islands'],
        'solomon island' => ['Solomon Islands', 'solomon islands'],
        'trinidad tobago' => ['Trinidad and Tobago', 'trinidad and tobago'],
        'timor leste' => ['Timor-Leste', 'timor-leste'],
        'viet nam' => ['Viet Nam', 'viet nam'],
        'turkiye' => ['Turkiye', 'turkiye'],
        'vanuatu bolivarian republic of' => ['Vanuatu', 'vanuatu'],
        'united states of america' => ['United States of America', 'united states of america'],
        'usa' => ['United States of America', 'united states of america'],
        'uk' => ['United Kingdom', 'united kingdom'],
    ];

    public static function normalize(string $rawName): array
    {
        $clean = trim(preg_replace('/[_]+/', ' ', $rawName));
        $clean = trim(preg_replace('/\s+/', ' ', $clean));
        $lower = strtolower($clean);

        if (isset(self::ALIASES[$lower])) {
            return self::ALIASES[$lower];
        }

        return [$clean, $lower];
    }

    public static function findOrCreateByName(string $rawName, ?string $isoCode = null): self
    {
        [$displayName, $normalized] = self::normalize($rawName);

        return self::firstOrCreate(
            ['normalized_name' => $normalized],
            ['name' => $displayName, 'iso_code' => $isoCode]
        );
    }

    public function reportedSeries(): HasMany
    {
        return $this->hasMany(TradeSeries::class, 'reporter_country_id');
    }

    public function partnerSeries(): HasMany
    {
        return $this->hasMany(TradeSeries::class, 'partner_country_id');
    }
}
