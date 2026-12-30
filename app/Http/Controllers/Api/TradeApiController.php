<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ConcurrencyConflictException;
use App\Http\Controllers\Controller;
use App\Models\TradeVersion;
use App\Models\User;
use App\Services\AiTradeAssistantService;
use App\Services\TradeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;

class TradeApiController extends Controller
{
    public function __construct(
        private readonly TradeService $tradeService,
        private readonly AiTradeAssistantService $assistant
    ) {
    }

    /**
     * Issue a Sanctum Bearer token for API authentication.
     */
    public function issueToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $user = User::where('email', $validated['email'])->first();
        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'message' => 'Kredensial tidak valid.',
            ], 401);
        }

        $token = $user->createToken($validated['device_name'] ?? 'api-client')->plainTextToken;

        return response()->json([
            'token_type' => 'Bearer',
            'access_token' => $token,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
            ],
        ]);
    }

    /**
     * GET /api/v1/trades
     * Returns ONLY published & verified trade data with filtering and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $query = DB::table('trade_series as ts')
            ->join('trade_versions as tv', 'tv.id', '=', 'ts.current_published_version_id')
            ->join('countries as r', 'r.id', '=', 'ts.reporter_country_id')
            ->join('countries as p', 'p.id', '=', 'ts.partner_country_id')
            ->join('products as pr', 'pr.id', '=', 'ts.product_id')
            ->join('data_sources as ds', 'ds.id', '=', 'ts.data_source_id')
            ->where('tv.is_published', true)
            ->where('tv.status', TradeVersion::STATUS_APPROVED)
            ->select(
                'ts.id as series_id',
                'tv.id as version_id',
                'tv.version_number',
                'r.name as reporter',
                'p.name as partner',
                'pr.hs_code',
                'pr.name as product_name',
                'ts.year',
                'ts.trade_type',
                'tv.value_usd',
                'ds.code as source_code',
                'ds.name as source_name',
                'tv.verified_at as published_at'
            );

        if ($request->filled('reporter')) {
            $query->whereRaw('LOWER(r.name) LIKE ?', ['%' . strtolower(trim((string) $request->query('reporter'))) . '%']);
        }
        if ($request->filled('partner')) {
            $query->whereRaw('LOWER(p.name) LIKE ?', ['%' . strtolower(trim((string) $request->query('partner'))) . '%']);
        }
        if ($request->filled('year')) {
            $query->where('ts.year', (int) $request->query('year'));
        }
        if ($request->filled('hs_code')) {
            $query->where('pr.hs_code', trim((string) $request->query('hs_code')));
        }
        if ($request->filled('trade_type')) {
            $query->where('ts.trade_type', strtolower(trim((string) $request->query('trade_type'))));
        }
        if ($request->filled('source')) {
            $src = strtolower(trim((string) $request->query('source')));
            $query->where(function ($q) use ($src) {
                $q->where('ds.code', $src)->orWhereRaw('LOWER(ds.name) = ?', [$src]);
            });
        }

        $allowedSorts = [
            'year' => 'ts.year',
            'value_usd' => 'tv.value_usd',
            'partner' => 'p.name',
            'hs_code' => 'pr.hs_code',
            'published_at' => 'tv.verified_at',
        ];
        $sortCol = $allowedSorts[$request->query('sort_by', 'year')] ?? 'ts.year';
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $paginated = $query->orderBy($sortCol, $sortDir)->orderBy('ts.id')->paginate($perPage);

        return response()->json([
            'data' => $paginated->items(),
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
                'filters' => $request->only(['reporter', 'partner', 'year', 'hs_code', 'trade_type', 'source']),
            ],
            'links' => [
                'first' => $paginated->url(1),
                'last' => $paginated->url($paginated->lastPage()),
                'prev' => $paginated->previousPageUrl(),
                'next' => $paginated->nextPageUrl(),
            ],
        ]);
    }

    /**
     * POST /api/v1/trades
     * Operator-only endpoint to submit new trade record or revision (Viewer receives 403 Forbidden).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reporter' => ['required', 'string', 'max:150'],
            'partner' => ['required', 'string', 'max:150', 'different:reporter'],
            'hs_code' => ['required', 'string', 'max:20'],
            'product_name' => ['nullable', 'string', 'max:255'],
            'year' => ['required', 'integer', 'between:1900,2100'],
            'trade_type' => ['required', 'in:export,import'],
            'value_usd' => ['required', 'numeric', 'min:0'],
            'source' => ['required', 'string', 'max:150'],
            'expected_lock_version' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->tradeService->submitRecord(
                $validated,
                $request->user(),
                $validated['expected_lock_version'] ?? null
            );
        } catch (ConcurrencyConflictException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $statusCode = $result['outcome'] === 'duplicate' ? 409 : 201;

        return response()->json([
            'outcome' => $result['outcome'],
            'series_id' => $result['series']->id,
            'lock_version' => $result['series']->lock_version,
            'version' => $result['version'],
        ], $statusCode);
    }

    /**
     * POST /api/v1/trades/versions/{version}/approve (Verifikator only)
     */
    public function approve(Request $request, TradeVersion $version): JsonResponse
    {
        try {
            $updated = $this->tradeService->approveVersion($version, $request->user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Data disetujui dan dipublikasikan.',
            'version' => $updated,
        ]);
    }

    /**
     * POST /api/v1/trades/versions/{version}/reject (Verifikator only)
     */
    public function reject(Request $request, TradeVersion $version): JsonResponse
    {
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        try {
            $updated = $this->tradeService->rejectVersion($version, $request->user(), $validated['rejection_reason']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Data ditolak.',
            'version' => $updated,
        ]);
    }

    /**
     * POST /api/v1/ai/ask
     */
    public function aiAsk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'source' => ['nullable', 'string', 'max:50'],
        ]);

        return response()->json(
            $this->assistant->ask($validated['question'], $validated['source'] ?? 'trade_map')
        );
    }
}
