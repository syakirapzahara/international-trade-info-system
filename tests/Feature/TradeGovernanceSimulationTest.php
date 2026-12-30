<?php

namespace Tests\Feature;

use App\Exceptions\ConcurrencyConflictException;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\TradeSeries;
use App\Models\TradeVersion;
use App\Models\User;
use App\Services\AiTradeAssistantService;
use App\Services\TradeAnalyticsService;
use App\Services\TradeImportService;
use App\Services\TradeService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class TradeGovernanceSimulationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /**
     * SIMULASI MASALAH #1:
     * Operator mengunggah file yang sama dua kali -> sistem memblokir file hash duplikat
     * dan nilai dashboard tidak meningkat dua kali lipat.
     */
    public function test_simulation_1_double_file_upload_is_blocked_and_does_not_double_dashboard(): void
    {
        $operator = User::where('email', 'operator@trade.gov.id')->firstOrFail();
        $source = DataSource::where('code', 'trade_map')->firstOrFail();
        $importService = app(TradeImportService::class);
        $analytics = app(TradeAnalyticsService::class);

        $beforeTotalExport = $analytics->getDashboardData('trade_map')['kpi']['total_export_usd'];

        // Create a temporary CSV file
        $tmpCsv = tempnam(sys_get_temp_dir(), 'trade_sim1_') . '.csv';
        file_put_contents($tmpCsv, implode("\n", [
            'reporter,partner,hs_code,product_name,year,trade_type,value_usd,source',
            'Indonesia,Germany,8504,Electrical transformers,2024,export,120000,Trade Map',
            'Indonesia,Germany,8504,Electrical transformers,2024,export,120000,Trade Map',
        ]));

        // 1st upload: detects 1 new row and 1 in-file duplicate
        $preview1 = $importService->validateFile($tmpCsv, 'germany_2024.csv', $source->id);
        $this->assertFalse($preview1['is_duplicate_file']);
        $this->assertSame(1, $preview1['summary']['new']);
        $this->assertSame(1, $preview1['summary']['duplicate']);

        $batch1 = $importService->commitPreview($preview1['token'], $operator);
        $this->assertSame(1, $batch1->inserted_rows);
        $this->assertSame(1, $batch1->duplicate_rows);

        // 2nd upload of the EXACT same file: flagged as duplicate file by SHA-256 hash and blocked
        $preview2 = $importService->validateFile($tmpCsv, 'germany_2024.csv', $source->id);
        $this->assertTrue($preview2['is_duplicate_file']);

        $this->expectException(InvalidArgumentException::class);
        try {
            $importService->commitPreview($preview2['token'], $operator);
        } finally {
            @unlink($tmpCsv);
            // Dashboard published total has NOT doubled (and pending data isn't published yet)
            $afterTotalExport = $analytics->getDashboardData('trade_map')['kpi']['total_export_usd'];
            $this->assertSame($beforeTotalExport, $afterTotalExport);
        }
    }

    /**
     * SIMULASI MASALAH #2:
     * Dua operator memperbarui data yang sama dalam waktu hampir bersamaan ->
     * Optimistic Locking (lock_version) menolak update kedua yang memakai versi usang (409 Conflict).
     */
    public function test_simulation_2_concurrent_update_by_two_operators_triggers_optimistic_lock_conflict(): void
    {
        $operator1 = User::where('email', 'operator@trade.gov.id')->firstOrFail();
        $operator2 = User::where('email', 'operator2@trade.gov.id')->firstOrFail();
        $tradeService = app(TradeService::class);

        $series = TradeSeries::with(['reporter', 'partner', 'product', 'dataSource'])->firstOrFail();
        $initialLockVersion = $series->lock_version;

        $basePayload = [
            'reporter' => $series->reporter->name,
            'partner' => $series->partner->name,
            'hs_code' => $series->product->hs_code,
            'year' => $series->year,
            'trade_type' => $series->trade_type,
            'data_source_id' => $series->data_source_id,
        ];

        // Operator 1 submits revision using lock_version = initial -> succeeds, increments lock_version
        $res1 = $tradeService->submitRecord(
            array_merge($basePayload, ['value_usd' => 910000, 'notes' => 'Revisi Operator 1']),
            $operator1,
            $initialLockVersion
        );
        $this->assertSame('revision', $res1['outcome']);
        $this->assertSame($initialLockVersion + 1, $series->fresh()->lock_version);

        // Operator 2 tries to submit using stale lock_version = initial -> blocked!
        $this->expectException(ConcurrencyConflictException::class);
        $tradeService->submitRecord(
            array_merge($basePayload, ['value_usd' => 920000, 'notes' => 'Revisi Operator 2 (stale)']),
            $operator2,
            $initialLockVersion
        );
    }

    /**
     * SIMULASI MASALAH #3:
     * Viewer mencoba mengakses REST API untuk mengubah data -> ditolak 403 Forbidden
     * dan percobaan dicatat di audit_logs.
     */
    public function test_simulation_3_viewer_attempting_to_mutate_via_api_gets_403_and_audit_log(): void
    {
        $viewer = User::where('email', 'viewer@trade.gov.id')->firstOrFail();
        $token = $viewer->createToken('viewer-test')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/v1/trades', [
                'reporter' => 'Indonesia',
                'partner' => 'China',
                'hs_code' => '1511',
                'year' => 2024,
                'trade_type' => 'export',
                'value_usd' => 999999,
                'source' => 'Trade Map',
            ]);

        $response->assertStatus(403);
        $this->assertTrue(
            AuditLog::where('user_id', $viewer->id)
                ->where('action', 'auth.forbidden_attempt')
                ->exists()
        );
    }

    /**
     * SIMULASI MASALAH #5:
     * Data telah disetujui Verifikator -> cache dashboard otomatis di-invalidate
     * sehingga nilai baru langsung tampil di dashboard tanpa menunggu TTL habis.
     */
    public function test_simulation_5_approving_revision_invalidates_dashboard_cache_immediately(): void
    {
        $verifikator = User::where('email', 'verifikator@trade.gov.id')->firstOrFail();
        $analytics = app(TradeAnalyticsService::class);
        $tradeService = app(TradeService::class);

        // Prime dashboard cache before approval (ID 1 published = 850,000; ID 8 pending = 880,000)
        $before = $analytics->getDashboardData('trade_map', 2024);
        $beforeCacheVer = $before['cache_version'];
        $beforeExport = $before['kpi']['total_export_usd'];

        // Find pending revision ID 8 (value = 880,000)
        $pendingRevision = TradeVersion::where('status', TradeVersion::STATUS_PENDING)
            ->where('value_usd', 880000)
            ->firstOrFail();

        // Approve revision (+30,000 net difference from 850,000 -> 880,000)
        $approved = $tradeService->approveVersion($pendingRevision, $verifikator);
        $this->assertTrue($approved->is_published);
        $this->assertSame(TradeVersion::STATUS_APPROVED, $approved->status);

        // Dashboard immediately reflects the +30,000 increase with incremented cache version
        $after = $analytics->getDashboardData('trade_map', 2024);
        $this->assertGreaterThan($beforeCacheVer, $after['cache_version']);
        $this->assertEquals($beforeExport + 30000, $after['kpi']['total_export_usd']);
    }

    /**
     * Verifikasi aturan bisnis: larangan self-approve, wajib alasan penolakan,
     * filter REST API data terpublikasi, dan AI grounding/abstention.
     */
    public function test_governance_rules_rest_api_and_ai_verification(): void
    {
        $verifikator = User::where('email', 'verifikator@trade.gov.id')->firstOrFail();
        $tradeService = app(TradeService::class);
        $pending = TradeVersion::where('status', TradeVersion::STATUS_PENDING)->firstOrFail();

        // Mandatory rejection reason check
        try {
            $tradeService->rejectVersion($pending, $verifikator, '   ');
            $this->fail('Expected InvalidArgumentException when rejection reason is empty.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('alasan', strtolower($e->getMessage()));
        }

        // REST API published data filtering & pagination
        $apiRes = $this->getJson('/api/v1/trades?reporter=Indonesia&partner=China&year=2024&hs_code=1511&per_page=10');
        $apiRes->assertStatus(200)
            ->assertJsonPath('meta.total', 2); // Trade Map (850k) + UN Comtrade (870k); pending 880k & duplicate NOT included

        // AI Assistant: supported question vs unsupported question
        $ai = app(AiTradeAssistantService::class);

        $supported = $ai->ask('Berapa nilai ekspor Indonesia ke Jepang pada 2024?', 'trade_map');
        $this->assertTrue($supported['supported_by_data']);
        $this->assertSame('VERIFIED_AGAINST_DB', $supported['verification_status']);

        $outOfScope = $ai->ask('Siapa pemenang piala dunia 2022?', 'trade_map');
        $this->assertFalse($outOfScope['supported_by_data']);
        $this->assertSame('OUT_OF_SCOPE', $outOfScope['verification_status']);

        $noData = $ai->ask('Berapa nilai ekspor Indonesia ke Mars pada 2035?', 'trade_map');
        $this->assertFalse($noData['supported_by_data']);
        $this->assertSame('NO_SUPPORTING_DATA', $noData['verification_status']);
    }
}
