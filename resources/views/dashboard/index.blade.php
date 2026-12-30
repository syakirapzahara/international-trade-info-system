@extends('layouts.app')
@section('title', 'Dashboard Eksekutif')

@section('content')
<div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-6">
    <div>
        <h1 class="text-2xl font-bold text-navy-900">Dashboard Perdagangan Internasional</h1>
        <p class="text-sm text-slate-500">
            Menampilkan data <strong>terverifikasi & terpublikasi</strong> dari sumber <strong>{{ $dashboard['source']['name'] }}</strong>
            (anti penghitungan ganda &bull; Cache v{{ $dashboard['cache_version'] }}).
        </p>
    </div>

    <form method="GET" action="{{ route('dashboard') }}" class="flex flex-wrap items-center gap-2">
        <select name="source" class="px-3 py-2 text-sm bg-white border border-slate-300 rounded-lg">
            @foreach($sources as $src)
            <option value="{{ $src->code }}" @selected($sourceCode === $src->code)>Sumber: {{ $src->name }}</option>
            @endforeach
        </select>
        <select name="year" class="px-3 py-2 text-sm bg-white border border-slate-300 rounded-lg">
            <option value="">Semua Tahun</option>
            @foreach($years as $y)
            <option value="{{ $y }}" @selected((string)$year === (string)$y)>Tahun {{ $y }}</option>
            @endforeach
        </select>
        <button type="submit" class="px-4 py-2 text-sm bg-navy-900 text-white rounded-lg hover:bg-navy-800 font-medium">
            Terapkan
        </button>
    </form>
</div>

<!-- (a) KPI Cards: Export, Import, Trade Balance -->
<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <div class="text-xs font-semibold uppercase tracking-wider text-slate-500">Total Ekspor (USD)</div>
        <div class="mt-2 text-2xl font-bold text-emerald-700">${{ number_format($dashboard['kpi']['total_export_usd'], 0, '.', ',') }}</div>
        <div class="mt-1 text-xs text-slate-400">Versi terpublikasi ({{ $dashboard['source']['name'] }})</div>
    </div>

    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <div class="text-xs font-semibold uppercase tracking-wider text-slate-500">Total Impor (USD)</div>
        <div class="mt-2 text-2xl font-bold text-sky-700">${{ number_format($dashboard['kpi']['total_import_usd'], 0, '.', ',') }}</div>
        <div class="mt-1 text-xs text-slate-400">Versi terpublikasi ({{ $dashboard['source']['name'] }})</div>
    </div>

    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <div class="flex items-center justify-between">
            <span class="text-xs font-semibold uppercase tracking-wider text-slate-500">Neraca Perdagangan</span>
            <span class="text-[11px] font-bold px-2 py-0.5 rounded-full {{ $dashboard['kpi']['trade_balance_usd'] >= 0 ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}">
                {{ $dashboard['kpi']['balance_status'] }}
            </span>
        </div>
        <div class="mt-2 text-2xl font-bold {{ $dashboard['kpi']['trade_balance_usd'] >= 0 ? 'text-navy-900' : 'text-rose-700' }}">
            {{ $dashboard['kpi']['trade_balance_usd'] >= 0 ? '+' : '' }}${{ number_format($dashboard['kpi']['trade_balance_usd'], 0, '.', ',') }}
        </div>
        <div class="mt-1 text-xs text-slate-400">Ekspor dikurangi Impor</div>
    </div>

    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <div class="text-xs font-semibold uppercase tracking-wider text-slate-500">Seri Terpublikasi</div>
        <div class="mt-2 text-2xl font-bold text-navy-900">{{ number_format($dashboard['kpi']['published_records']) }}</div>
        <div class="mt-1 text-xs text-amber-600 font-medium">
            {{ $dashboard['verification_stats']['pending_verification'] }} menunggu verifikasi
        </div>
    </div>
</div>

<!-- Charts Row 1: (b) Top 5 Partners & (e) Verification Status -->
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-6">
    <div class="lg:col-span-2 bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <h2 class="text-base font-bold text-navy-900 mb-1">5 Negara Mitra Perdagangan Terbesar</h2>
        <p class="text-xs text-slate-500 mb-4">Perbandingan nilai ekspor dan impor terverifikasi (USD)</p>
        <div class="h-72">
            <canvas id="topPartnersChart"></canvas>
        </div>
    </div>

    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <h2 class="text-base font-bold text-navy-900 mb-1">Status Verifikasi Data</h2>
        <p class="text-xs text-slate-500 mb-4">Distribusi seluruh versi data di database</p>
        <div class="h-56 flex items-center justify-center">
            <canvas id="verificationStatusChart"></canvas>
        </div>
        <div class="mt-3 grid grid-cols-2 gap-2 text-xs">
            <div class="p-2 rounded bg-emerald-50 text-emerald-800 flex justify-between">
                <span>Approved</span><strong>{{ $dashboard['verification_stats']['approved'] }}</strong>
            </div>
            <div class="p-2 rounded bg-amber-50 text-amber-800 flex justify-between">
                <span>Pending</span><strong>{{ $dashboard['verification_stats']['pending_verification'] }}</strong>
            </div>
            <div class="p-2 rounded bg-rose-50 text-rose-800 flex justify-between">
                <span>Rejected</span><strong>{{ $dashboard['verification_stats']['rejected'] }}</strong>
            </div>
            <div class="p-2 rounded bg-slate-100 text-slate-700 flex justify-between">
                <span>Duplikat</span><strong>{{ $dashboard['verification_stats']['duplicate_flagged'] }}</strong>
            </div>
        </div>
    </div>
</div>

<!-- Charts Row 2: (c) Product & Year Trend & (d) Cross-Source Comparison -->
<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <h2 class="text-base font-bold text-navy-900 mb-1">Tren Perdagangan Berdasarkan Produk & Tahun</h2>
        <p class="text-xs text-slate-500 mb-4">Total nilai perdagangan tahunan (USD) untuk produk utama</p>
        <div class="h-72">
            <canvas id="productTrendChart"></canvas>
        </div>
    </div>

    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <h2 class="text-base font-bold text-navy-900 mb-1">Perbandingan Nilai Antar-Sumber Data</h2>
        <p class="text-xs text-slate-500 mb-4">Deteksi perbedaan nilai pada seri yang tersedia di &ge; 2 sumber</p>
        @if(count($dashboard['source_comparisons']) > 0)
        <div class="h-48 mb-4">
            <canvas id="sourceCompareChart"></canvas>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-xs">
                <thead class="bg-slate-50 text-slate-600 uppercase">
                    <tr>
                        <th class="px-2 py-1.5 text-left">Seri Data</th>
                        <th class="px-2 py-1.5 text-left">Rincian Sumber</th>
                        <th class="px-2 py-1.5 text-right">Selisih</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($dashboard['source_comparisons'] as $cmp)
                    <tr>
                        <td class="px-2 py-1.5 font-medium">{{ $cmp['label'] }}</td>
                        <td class="px-2 py-1.5">
                            @foreach($cmp['sources'] as $sName => $sVal)
                            <span class="inline-block mr-2 text-slate-700">{{ $sName }}: <strong>${{ number_format($sVal, 0) }}</strong></span>
                            @endforeach
                        </td>
                        <td class="px-2 py-1.5 text-right font-semibold text-amber-700">
                            ${{ number_format($cmp['diff_usd'], 0) }} ({{ $cmp['diff_pct'] }}%)
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @else
        <p class="text-sm text-slate-400 py-12 text-center">Belum ada data pembanding dari dua sumber berbeda.</p>
        @endif
    </div>
</div>

<!-- Top 3 Export Growth (2023 vs 2024) + Recent Audit Logs -->
<div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <h2 class="text-base font-bold text-navy-900 mb-1">Top 3 Pertumbuhan Ekspor Tertinggi (2023 &rarr; 2024)</h2>
        <p class="text-xs text-slate-500 mb-4">Sumber: {{ $dashboard['source']['name'] }} (terverifikasi)</p>
        <div class="space-y-3">
            @forelse($topGrowth as $i => $g)
            <div class="p-3 rounded-lg bg-slate-50 border border-slate-100 flex items-center justify-between">
                <div>
                    <div class="text-sm font-bold text-navy-900">#{{ $i + 1 }} HS {{ $g['hs_code'] }} &mdash; {{ $g['product_name'] }}</div>
                    <div class="text-xs text-slate-500">
                        2023: ${{ number_format($g['export_2023_usd'], 0) }} &rarr; 2024: ${{ number_format($g['export_2024_usd'], 0) }}
                    </div>
                </div>
                <span class="px-2.5 py-1 rounded-full text-xs font-bold bg-emerald-100 text-emerald-800">
                    +{{ $g['growth_pct'] }}%
                </span>
            </div>
            @empty
            <p class="text-sm text-slate-400">Belum cukup data 2023 &amp; 2024 untuk menghitung pertumbuhan.</p>
            @endforelse
        </div>
    </div>

    @if(!auth()->user()->isViewer())
    <div class="bg-white rounded-xl p-5 border border-slate-200 shadow-sm">
        <h2 class="text-base font-bold text-navy-900 mb-1">Aktivitas Audit Trail Terbaru</h2>
        <p class="text-xs text-slate-500 mb-4">Riwayat pengguna, waktu, dan perubahan data terbaru</p>
        <div class="space-y-2 text-xs">
            @forelse($recentAudits as $log)
            <div class="p-2.5 rounded-lg border border-slate-100 flex items-center justify-between">
                <div>
                    <span class="font-mono font-semibold text-navy-800">{{ $log->action }}</span>
                    <span class="text-slate-500">oleh {{ $log->user?->name ?? 'System' }}</span>
                </div>
                <span class="text-slate-400">{{ $log->created_at?->diffForHumans() }}</span>
            </div>
            @empty
            <p class="text-sm text-slate-400">Belum ada aktivitas tercatat.</p>
            @endforelse
        </div>
    </div>
    @endif
</div>
@endsection

@push('scripts')
<script>
const dashboardData = @json($dashboard);

// 1. Top 5 Partners Chart
new Chart(document.getElementById('topPartnersChart'), {
    type: 'bar',
    data: {
        labels: dashboardData.top_partners.map(p => p.partner),
        datasets: [
            {
                label: 'Ekspor (USD)',
                data: dashboardData.top_partners.map(p => p.export_usd),
                backgroundColor: '#0f766e',
                borderRadius: 6
            },
            {
                label: 'Impor (USD)',
                data: dashboardData.top_partners.map(p => p.import_usd),
                backgroundColor: '#0284c7',
                borderRadius: 6
            }
        ]
    },
    options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
});

// 2. Verification Status Chart
new Chart(document.getElementById('verificationStatusChart'), {
    type: 'doughnut',
    data: {
        labels: ['Approved', 'Pending', 'Rejected', 'Duplicate'],
        datasets: [{
            data: [
                dashboardData.verification_stats.approved,
                dashboardData.verification_stats.pending_verification,
                dashboardData.verification_stats.rejected,
                dashboardData.verification_stats.duplicate_flagged
            ],
            backgroundColor: ['#10b981', '#f59e0b', '#ef4444', '#64748b']
        }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'bottom' } } }
});

// 3. Product & Year Trend Chart
const palette = ['#0b2239', '#0f766e', '#c8a24a', '#2563eb', '#dc2626'];
new Chart(document.getElementById('productTrendChart'), {
    type: 'line',
    data: {
        labels: dashboardData.product_trends.years,
        datasets: dashboardData.product_trends.series.map((s, idx) => ({
            label: s.label,
            data: s.values,
            borderColor: palette[idx % palette.length],
            backgroundColor: palette[idx % palette.length] + '22',
            tension: 0.25,
            fill: false
        }))
    },
    options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
});

// 4. Cross-Source Comparison Chart
const compareEl = document.getElementById('sourceCompareChart');
if (compareEl && dashboardData.source_comparisons.length > 0) {
    const allSourceNames = [...new Set(dashboardData.source_comparisons.flatMap(c => Object.keys(c.sources)))];
    const srcColors = ['#0b2239', '#c8a24a', '#0284c7'];
    new Chart(compareEl, {
        type: 'bar',
        data: {
            labels: dashboardData.source_comparisons.map(c => c.partner + ' (' + c.hs_code + ')'),
            datasets: allSourceNames.map((srcName, idx) => ({
                label: srcName,
                data: dashboardData.source_comparisons.map(c => c.sources[srcName] || 0),
                backgroundColor: srcColors[idx % srcColors.length],
                borderRadius: 5
            }))
        },
        options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
    });
}
</script>
@endpush
