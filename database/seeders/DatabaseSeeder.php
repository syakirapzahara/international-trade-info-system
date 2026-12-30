<?php

namespace Database\Seeders;

use App\Models\AuditLog;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\TradeSeries;
use App\Models\TradeVersion;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Demo Users for RBAC (Operator, Operator 2, Verifikator, Viewer)
        $operator = User::firstOrCreate(
            ['email' => 'operator@trade.gov.id'],
            [
                'name' => 'Budi Operator',
                'password' => Hash::make('password'),
                'role' => User::ROLE_OPERATOR,
            ]
        );

        $operator2 = User::firstOrCreate(
            ['email' => 'operator2@trade.gov.id'],
            [
                'name' => 'Siti Operator',
                'password' => Hash::make('password'),
                'role' => User::ROLE_OPERATOR,
            ]
        );

        $verifikator = User::firstOrCreate(
            ['email' => 'verifikator@trade.gov.id'],
            [
                'name' => 'Andi Verifikator',
                'password' => Hash::make('password'),
                'role' => User::ROLE_VERIFIKATOR,
            ]
        );

        User::firstOrCreate(
            ['email' => 'viewer@trade.gov.id'],
            [
                'name' => 'Dewi Pimpinan (Viewer)',
                'password' => Hash::make('password'),
                'role' => User::ROLE_VIEWER,
            ]
        );

        // 2. Data Sources
        $tradeMap = DataSource::firstOrCreate(
            ['code' => 'trade_map'],
            [
                'name' => 'Trade Map',
                'description' => 'International Trade Centre (ITC) Trade Map statistics',
                'priority' => 1,
                'is_default' => true,
                'is_active' => true,
            ]
        );

        $unComtrade = DataSource::firstOrCreate(
            ['code' => 'un_comtrade'],
            [
                'name' => 'UN Comtrade',
                'description' => 'United Nations International Trade Statistics Database',
                'priority' => 2,
                'is_default' => false,
                'is_active' => true,
            ]
        );

        DataSource::firstOrCreate(
            ['code' => 'bps'],
            [
                'name' => 'BPS Indonesia',
                'description' => 'Badan Pusat Statistik Republik Indonesia',
                'priority' => 3,
                'is_default' => false,
                'is_active' => true,
            ]
        );

        // 3. Master Countries
        $indonesia = Country::findOrCreateByName('Indonesia', 'IDN');
        $china = Country::findOrCreateByName('China', 'CHN');
        $japan = Country::findOrCreateByName('Japan', 'JPN');
        $usa = Country::findOrCreateByName('United States of America', 'USA');
        $singapore = Country::findOrCreateByName('Singapore', 'SGP');
        $india = Country::findOrCreateByName('India', 'IND');
        $korea = Country::findOrCreateByName('South Korea', 'KOR');

        // 4. Master Products (HS 4-digit)
        $hs1511 = Product::findOrCreateByHsCode('1511', 'Palm oil and its fractions', 'Palm oil and its fractions, whether or not refined, but not chemically modified');
        $hs2701 = Product::findOrCreateByHsCode('2701', 'Coal; briquettes and similar solid fuels', 'Coal; briquettes, ovoids and similar solid fuels manufactured from coal');
        $hs7202 = Product::findOrCreateByHsCode('7202', 'Ferro-alloys', 'Ferro-alloys including ferronickel and stainless inputs');
        $hs2711 = Product::findOrCreateByHsCode('2711', 'Petroleum gases and gaseous hydrocarbons', 'Petroleum gases and other gaseous hydrocarbons (LNG/LPG)');
        $hs8542 = Product::findOrCreateByHsCode('8542', 'Electronic integrated circuits', 'Electronic integrated circuits and microassemblies');
        $hs4001 = Product::findOrCreateByHsCode('4001', 'Natural rubber', 'Natural rubber, balata, gutta-percha, guayule, chicle and similar natural gums');

        // =====================================================================
        // 5. EXACT 8 TEST ROWS FROM PDF (ID 1 - ID 8)
        // =====================================================================

        // ID 1: Indonesia -> China, 1511, 2024, Export, 850.000, Trade Map (Published v1)
        $seriesId1 = $this->seedPublishedSeries(
            $indonesia, $china, $hs1511, 2024, 'export', $tradeMap, 850000, $operator, $verifikator,
            'Data awal ID 1 (PDF)'
        );

        // ID 2: Pengiriman ulang identik dari ID 1 (Duplicate Attempt -> Flagged, NOT published)
        TradeVersion::firstOrCreate(
            ['trade_series_id' => $seriesId1->id, 'version_number' => 2],
            [
                'value_usd' => 850000,
                'change_type' => TradeVersion::CHANGE_DUPLICATE,
                'status' => TradeVersion::STATUS_DUPLICATE,
                'is_published' => false,
                'notes' => 'Data ID 2 (PDF) - pengiriman ulang identik terdeteksi sebagai duplikat',
                'submitted_by' => $operator->id,
            ]
        );

        // ID 8: Usulan revisi data ID 1 (850.000 -> 880.000, Pending Verification; v1 tetap aktif terpublikasi)
        TradeVersion::firstOrCreate(
            ['trade_series_id' => $seriesId1->id, 'version_number' => 3],
            [
                'value_usd' => 880000,
                'change_type' => TradeVersion::CHANGE_REVISION,
                'status' => TradeVersion::STATUS_PENDING,
                'is_published' => false,
                'notes' => 'Data ID 8 (PDF) - usulan revisi nilai ekspor HS 1511 ke China 2024',
                'submitted_by' => $operator->id,
            ]
        );

        // ID 3: Indonesia -> China, 1511, 2024, Export, 870.000, UN Comtrade (Multi-source, NOT duplicate)
        $this->seedPublishedSeries(
            $indonesia, $china, $hs1511, 2024, 'export', $unComtrade, 870000, $operator, $verifikator,
            'Data ID 3 (PDF) - sumber UN Comtrade'
        );

        // ID 4: Indonesia -> Japan, 2701, 2024, Export, 750.000, Trade Map
        $this->seedPublishedSeries(
            $indonesia, $japan, $hs2701, 2024, 'export', $tradeMap, 750000, $operator, $verifikator,
            'Data ID 4 (PDF)'
        );

        // ID 5: Indonesia -> Japan, 2701, 2024, Import, 150.000, Trade Map
        $this->seedPublishedSeries(
            $indonesia, $japan, $hs2701, 2024, 'import', $tradeMap, 150000, $operator, $verifikator,
            'Data ID 5 (PDF)'
        );

        // ID 6: Indonesia -> China, 1511, 2023, Export, 650.000, Trade Map
        $this->seedPublishedSeries(
            $indonesia, $china, $hs1511, 2023, 'export', $tradeMap, 650000, $operator, $verifikator,
            'Data ID 6 (PDF)'
        );

        // ID 7: Indonesia -> Japan, 2701, 2023, Export, 700.000, Trade Map
        $this->seedPublishedSeries(
            $indonesia, $japan, $hs2701, 2023, 'export', $tradeMap, 700000, $operator, $verifikator,
            'Data ID 7 (PDF)'
        );

        // =====================================================================
        // 6. ADDITIONAL REALISTIC DATA FOR TOP-3 GROWTH, TOP-5 PARTNERS & CHARTS
        // =====================================================================
        $additionalPublished = [
            // China imports & multi-year
            [$china, $hs8542, 2023, 'import', $tradeMap, 420000],
            [$china, $hs8542, 2024, 'import', $tradeMap, 490000],
            [$china, $hs7202, 2023, 'export', $tradeMap, 500000],
            [$china, $hs7202, 2024, 'export', $tradeMap, 780000], // +56% growth!
            [$china, $hs1511, 2022, 'export', $tradeMap, 590000],

            // Japan additional
            [$japan, $hs2711, 2023, 'export', $tradeMap, 310000],
            [$japan, $hs2711, 2024, 'export', $tradeMap, 385000], // +24.2%
            [$japan, $hs2701, 2022, 'export', $tradeMap, 660000],
            [$japan, $hs2701, 2024, 'export', $unComtrade, 765000], // Cross-source comparison

            // USA
            [$usa, $hs4001, 2023, 'export', $tradeMap, 340000],
            [$usa, $hs4001, 2024, 'export', $tradeMap, 476000], // +40% growth!
            [$usa, $hs8542, 2024, 'import', $tradeMap, 290000],
            [$usa, $hs4001, 2024, 'export', $unComtrade, 462000], // Cross-source comparison

            // Singapore
            [$singapore, $hs2711, 2023, 'export', $tradeMap, 280000],
            [$singapore, $hs2711, 2024, 'export', $tradeMap, 350000],
            [$singapore, $hs8542, 2024, 'import', $tradeMap, 410000], // Trade deficit partner!

            // India
            [$india, $hs1511, 2023, 'export', $tradeMap, 410000],
            [$india, $hs1511, 2024, 'export', $tradeMap, 520000],
            [$india, $hs2701, 2024, 'export', $tradeMap, 390000],
            [$india, $hs7202, 2024, 'import', $tradeMap, 125000],

            // South Korea
            [$korea, $hs7202, 2023, 'export', $tradeMap, 210000],
            [$korea, $hs7202, 2024, 'export', $tradeMap, 295000],
            [$korea, $hs8542, 2024, 'import', $tradeMap, 315000], // Slight deficit
        ];

        foreach ($additionalPublished as [$partner, $product, $year, $type, $source, $value]) {
            $this->seedPublishedSeries($indonesia, $partner, $product, $year, $type, $source, $value, $operator, $verifikator);
        }

        // Sample Rejected Submission (so verification status chart shows Approved, Pending, Rejected, Duplicate)
        $rejectedSeries = TradeSeries::firstOrCreate([
            'reporter_country_id' => $indonesia->id,
            'partner_country_id' => $korea->id,
            'product_id' => $hs4001->id,
            'year' => 2024,
            'trade_type' => 'export',
            'data_source_id' => $tradeMap->id,
        ]);

        TradeVersion::firstOrCreate(
            ['trade_series_id' => $rejectedSeries->id, 'version_number' => 1],
            [
                'value_usd' => 9999999,
                'change_type' => TradeVersion::CHANGE_INITIAL,
                'status' => TradeVersion::STATUS_REJECTED,
                'is_published' => false,
                'notes' => 'Draft nilai ekspor karet ke Korea Selatan',
                'submitted_by' => $operator2->id,
                'verified_by' => $verifikator->id,
                'verified_at' => now()->subHours(2),
                'rejection_reason' => 'Nilai terindikasi salah satuan (ribuan USD vs USD penuh). Mohon periksa kembali dokumen sumber.',
            ]
        );

        // Initial Audit Log entries
        if (AuditLog::count() === 0) {
            AuditLog::record(
                'system.seeded',
                'TradeSeries',
                $seriesId1->id,
                null,
                ['note' => 'Database awal diisi dengan 8 data uji PDF beserta data pembanding multi-sumber'],
                $operator->id
            );
        }
    }

    private function seedPublishedSeries(
        Country $reporter,
        Country $partner,
        Product $product,
        int $year,
        string $tradeType,
        DataSource $source,
        float $valueUsd,
        User $submitter,
        User $verifier,
        ?string $notes = null
    ): TradeSeries {
        $series = TradeSeries::firstOrCreate([
            'reporter_country_id' => $reporter->id,
            'partner_country_id' => $partner->id,
            'product_id' => $product->id,
            'year' => $year,
            'trade_type' => $tradeType,
            'data_source_id' => $source->id,
        ]);

        $version = TradeVersion::firstOrCreate(
            ['trade_series_id' => $series->id, 'version_number' => 1],
            [
                'value_usd' => $valueUsd,
                'change_type' => TradeVersion::CHANGE_INITIAL,
                'status' => TradeVersion::STATUS_APPROVED,
                'is_published' => true,
                'notes' => $notes,
                'submitted_by' => $submitter->id,
                'verified_by' => $verifier->id,
                'verified_at' => now()->subDay(),
            ]
        );

        if ($series->current_published_version_id !== $version->id) {
            $series->update(['current_published_version_id' => $version->id]);
        }

        return $series;
    }
}
