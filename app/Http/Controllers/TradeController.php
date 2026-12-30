<?php

namespace App\Http\Controllers;

use App\Exceptions\ConcurrencyConflictException;
use App\Models\Country;
use App\Models\DataSource;
use App\Models\Product;
use App\Models\TradeSeries;
use App\Models\TradeVersion;
use App\Models\UploadBatch;
use App\Services\TradeImportService;
use App\Services\TradeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use InvalidArgumentException;

class TradeController extends Controller
{
    public function __construct(
        private readonly TradeService $tradeService,
        private readonly TradeImportService $importService
    ) {
    }

    public function index(Request $request): View
    {
        $user = $request->user();
        $isViewer = $user->isViewer();

        $query = DB::table('trade_versions as tv')
            ->join('trade_series as ts', 'ts.id', '=', 'tv.trade_series_id')
            ->join('countries as r', 'r.id', '=', 'ts.reporter_country_id')
            ->join('countries as p', 'p.id', '=', 'ts.partner_country_id')
            ->join('products as pr', 'pr.id', '=', 'ts.product_id')
            ->join('data_sources as ds', 'ds.id', '=', 'ts.data_source_id')
            ->join('users as sub', 'sub.id', '=', 'tv.submitted_by')
            ->leftJoin('users as ver', 'ver.id', '=', 'tv.verified_by')
            ->select(
                'tv.id as version_id',
                'ts.id as series_id',
                'r.name as reporter',
                'p.name as partner',
                'pr.hs_code',
                'pr.name as product_name',
                'ts.year',
                'ts.trade_type',
                'ds.name as source_name',
                'ds.code as source_code',
                'tv.version_number',
                'tv.value_usd',
                'tv.change_type',
                'tv.status',
                'tv.is_published',
                'tv.rejection_reason',
                'sub.name as submitted_by_name',
                'ver.name as verified_by_name',
                'tv.created_at'
            );

        // RBAC enforcement: Viewer can ONLY view published & verified data
        if ($isViewer) {
            $query->where('tv.is_published', true)
                ->where('tv.status', TradeVersion::STATUS_APPROVED);
        } elseif ($request->filled('status')) {
            $query->where('tv.status', $request->query('status'));
        }

        if ($request->filled('search')) {
            $term = '%' . strtolower(trim((string) $request->query('search'))) . '%';
            $query->where(function ($q) use ($term) {
                $q->whereRaw('LOWER(p.name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(r.name) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(pr.hs_code) LIKE ?', [$term])
                    ->orWhereRaw('LOWER(pr.name) LIKE ?', [$term]);
            });
        }

        if ($request->filled('partner')) {
            $query->where('p.id', (int) $request->query('partner'));
        }
        if ($request->filled('year')) {
            $query->where('ts.year', (int) $request->query('year'));
        }
        if ($request->filled('trade_type')) {
            $query->where('ts.trade_type', $request->query('trade_type'));
        }
        if ($request->filled('source')) {
            $query->where('ds.code', $request->query('source'));
        }
        if ($request->filled('hs_code')) {
            $query->where('pr.hs_code', trim((string) $request->query('hs_code')));
        }

        $allowedSorts = [
            'year' => 'ts.year',
            'value_usd' => 'tv.value_usd',
            'partner' => 'p.name',
            'hs_code' => 'pr.hs_code',
            'created_at' => 'tv.created_at',
        ];
        $sortBy = $allowedSorts[$request->query('sort_by', 'created_at')] ?? 'tv.created_at';
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $records = $query->orderBy($sortBy, $sortDir)
            ->orderByDesc('tv.id')
            ->paginate(15)
            ->withQueryString();

        $sources = DataSource::orderBy('priority')->get();
        $partners = Country::orderBy('name')->get();
        $years = TradeSeries::select('year')->distinct()->orderByDesc('year')->pluck('year');

        return view('trades.index', compact('records', 'sources', 'partners', 'years', 'isViewer'));
    }

    public function create(): View
    {
        $sources = DataSource::where('is_active', true)->orderBy('priority')->get();
        $countries = Country::orderBy('name')->get();
        $products = Product::orderBy('hs_code')->limit(200)->get();

        return view('trades.create', compact('sources', 'countries', 'products'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'reporter' => ['required', 'string', 'max:150'],
            'partner' => ['required', 'string', 'max:150', 'different:reporter'],
            'hs_code' => ['required', 'string', 'max:20'],
            'product_name' => ['nullable', 'string', 'max:255'],
            'year' => ['required', 'integer', 'between:1900,2100'],
            'trade_type' => ['required', 'in:export,import'],
            'value_usd' => ['required', 'numeric', 'min:0'],
            'data_source_id' => ['required', 'exists:data_sources,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->tradeService->submitRecord($validated, $request->user());
        } catch (InvalidArgumentException|ConcurrencyConflictException $e) {
            return back()->withErrors(['error' => $e->getMessage()])->withInput();
        }

        $msg = match ($result['outcome']) {
            'created' => 'Data perdagangan baru berhasil diajukan dan masuk antrean Pending Verification.',
            'revision' => 'Data eksisting terdeteksi — usulan revisi (v' . $result['version']->version_number . ') telah diajukan tanpa mengubah data terpublikasi sampai disetujui Verifikator.',
            'duplicate' => 'Peringatan Duplikasi: Data dengan nilai dan sumber identik sudah tercatat. Pengiriman ditandai sebagai Duplicate Flagged.',
            default => 'Data berhasil diproses.',
        };

        $flashType = $result['outcome'] === 'duplicate' ? 'warning' : 'success';

        return redirect()->route('trades.show', $result['series']->id)->with($flashType, $msg);
    }

    public function show(Request $request, TradeSeries $series): View
    {
        $series->load(['reporter', 'partner', 'product', 'dataSource', 'publishedVersion']);

        $versionsQuery = $series->versions()->with(['submitter', 'verifier', 'uploadBatch']);
        if ($request->user()->isViewer()) {
            $versionsQuery->where('status', TradeVersion::STATUS_APPROVED);
        }
        $versions = $versionsQuery->get();

        // Cross-source siblings for comparison
        $otherSources = TradeSeries::with(['dataSource', 'publishedVersion'])
            ->where('reporter_country_id', $series->reporter_country_id)
            ->where('partner_country_id', $series->partner_country_id)
            ->where('product_id', $series->product_id)
            ->where('year', $series->year)
            ->where('trade_type', $series->trade_type)
            ->where('id', '!=', $series->id)
            ->get();

        return view('trades.show', compact('series', 'versions', 'otherSources'));
    }

    public function revise(Request $request, TradeSeries $series): RedirectResponse
    {
        $validated = $request->validate([
            'value_usd' => ['required', 'numeric', 'min:0'],
            'lock_version' => ['required', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $series->load(['reporter', 'partner', 'product', 'dataSource']);

        try {
            $result = $this->tradeService->submitRecord([
                'reporter' => $series->reporter->name,
                'partner' => $series->partner->name,
                'hs_code' => $series->product->hs_code,
                'product_name' => $series->product->name,
                'year' => $series->year,
                'trade_type' => $series->trade_type,
                'value_usd' => $validated['value_usd'],
                'data_source_id' => $series->data_source_id,
                'notes' => $validated['notes'] ?? 'Usulan revisi / perbaikan data',
            ], $request->user(), (int) $validated['lock_version']);
        } catch (ConcurrencyConflictException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        if ($result['outcome'] === 'duplicate') {
            return back()->with('warning', 'Nilai yang diajukan identik dengan versi aktif/pending saat ini sehingga ditandai sebagai duplikat.');
        }

        return redirect()->route('trades.show', $series->id)
            ->with('success', 'Usulan revisi v' . $result['version']->version_number . ' berhasil dikirim ke Verifikator. Data terpublikasi lama tetap aman sampai revisi disetujui.');
    }

    public function uploadForm(): View
    {
        $sources = DataSource::where('is_active', true)->orderBy('priority')->get();
        $recentBatches = UploadBatch::with(['uploader', 'dataSource'])->orderByDesc('created_at')->limit(10)->get();

        return view('trades.upload', compact('sources', 'recentBatches'));
    }

    public function validateUpload(Request $request): View|RedirectResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xls,xlsx', 'max:20480'],
            'data_source_id' => ['required', 'exists:data_sources,id'],
            'fallback_partner' => ['nullable', 'string', 'max:150'],
            'fallback_trade_type' => ['nullable', 'in:export,import'],
        ]);

        try {
            $file = $request->file('file');
            $preview = $this->importService->validateFile(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                (int) $validated['data_source_id'],
                $validated['fallback_partner'] ?? null,
                $validated['fallback_trade_type'] ?? null
            );
        } catch (\Throwable $e) {
            return back()->withErrors(['file' => 'Gagal membaca file: ' . $e->getMessage()]);
        }

        $sources = DataSource::where('is_active', true)->orderBy('priority')->get();
        $recentBatches = UploadBatch::with(['uploader', 'dataSource'])->orderByDesc('created_at')->limit(10)->get();

        return view('trades.upload', compact('sources', 'recentBatches', 'preview'));
    }

    public function commitUpload(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'preview_token' => ['required', 'string'],
        ]);

        try {
            $batch = $this->importService->commitPreview($validated['preview_token'], $request->user());
        } catch (InvalidArgumentException $e) {
            return redirect()->route('trades.upload')->withErrors(['file' => $e->getMessage()]);
        }

        return redirect()->route('trades.upload')->with(
            'success',
            sprintf(
                'Upload selesai (Batch #%d): %d data baru, %d revisi masuk Pending Verification, %d duplikat dicegah, %d baris error dilewati.',
                $batch->id,
                $batch->inserted_rows,
                $batch->revision_rows,
                $batch->duplicate_rows,
                $batch->error_rows
            )
        );
    }
}
