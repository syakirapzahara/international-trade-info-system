@extends('layouts.app')
@section('title', 'Antrean Verifikasi Data')

@section('content')
<div class="mb-5">
    <h1 class="text-2xl font-bold text-navy-900">Antrean Verifikasi Data Perdagangan</h1>
    <p class="text-sm text-slate-500">
        Setiap data baru atau usulan revisi wajib diperiksa Verifikator sebelum dipublikasikan ke dashboard.
        Pengguna tidak dapat menyetujui data yang diajukannya sendiri, dan penolakan wajib disertai alasan.
    </p>
</div>

<div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden mb-6">
    <div class="px-5 py-3.5 bg-amber-50 border-b border-amber-200 flex items-center justify-between">
        <h2 class="text-sm font-bold text-amber-900">Menunggu Verifikasi (Pending Verification)</h2>
        <span class="text-xs font-semibold text-amber-800">{{ $pending->total() }} item</span>
    </div>

    <div class="divide-y divide-slate-200">
        @forelse($pending as $v)
        <div class="p-5 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
            <div class="space-y-1">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="px-2 py-0.5 rounded bg-navy-900 text-white text-xs font-mono font-bold">v{{ $v->version_number }}</span>
                    <span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ $v->change_type === 'revision' ? 'bg-sky-100 text-sky-800' : 'bg-emerald-100 text-emerald-800' }}">
                        {{ $v->change_type === 'revision' ? 'USULAN REVISI' : 'DATA BARU' }}
                    </span>
                    <span class="text-sm font-bold text-navy-900">
                        {{ $v->series->reporter->name }} &rarr; {{ $v->series->partner->name }}
                    </span>
                    <span class="font-mono text-xs px-1.5 py-0.5 rounded bg-slate-100 text-slate-700">HS {{ $v->series->product->hs_code }}</span>
                    <span class="text-xs text-slate-500">{{ $v->series->year }} &bull; {{ ucfirst($v->series->trade_type) }} &bull; {{ $v->series->dataSource->name }}</span>
                </div>

                <div class="flex flex-wrap items-center gap-4 text-sm pt-1">
                    @if($v->series->publishedVersion)
                    <div>
                        <span class="text-xs text-slate-400">Nilai Terpublikasi Lama (v{{ $v->series->publishedVersion->version_number }}):</span>
                        <span class="font-mono font-semibold text-slate-600 line-through">${{ number_format((float)$v->series->publishedVersion->value_usd, 2, '.', ',') }}</span>
                    </div>
                    <span class="text-slate-400">&rarr;</span>
                    @endif
                    <div>
                        <span class="text-xs text-slate-400">Nilai Diajukan:</span>
                        <span class="font-mono font-bold text-navy-900 text-base">${{ number_format((float)$v->value_usd, 2, '.', ',') }}</span>
                    </div>
                </div>

                @if($v->notes)
                <p class="text-xs text-slate-600">Catatan: {{ $v->notes }}</p>
                @endif
                <div class="text-[11px] text-slate-400">
                    Diajukan oleh <strong>{{ $v->submitter?->name }}</strong> pada {{ $v->created_at?->format('d M Y H:i') }}
                    &bull; <a href="{{ route('trades.show', $v->trade_series_id) }}" class="text-navy-800 hover:underline">Lihat Riwayat Lengkap</a>
                </div>
            </div>

            <div class="flex flex-col sm:flex-row items-stretch sm:items-center gap-2 shrink-0">
                @if($v->submitted_by === auth()->id())
                <span class="text-xs text-rose-600 font-semibold px-3 py-2 bg-rose-50 rounded-lg">Tidak dapat verifikasi data sendiri</span>
                @else
                <form method="POST" action="{{ route('verifications.approve', $v->id) }}">
                    @csrf
                    <button type="submit" class="w-full sm:w-auto px-4 py-2 rounded-lg bg-emerald-700 hover:bg-emerald-600 text-white text-xs font-semibold">
                        Setujui &amp; Publikasikan
                    </button>
                </form>

                <form method="POST" action="{{ route('verifications.reject', $v->id) }}" class="flex items-center gap-1.5">
                    @csrf
                    <input type="text" name="rejection_reason" required minlength="5" placeholder="Alasan penolakan (wajib)..."
                           class="px-2.5 py-1.5 border border-rose-300 rounded-lg text-xs w-48">
                    <button type="submit" class="px-3 py-2 rounded-lg bg-rose-600 hover:bg-rose-500 text-white text-xs font-semibold">
                        Tolak
                    </button>
                </form>
                @endif
            </div>
        </div>
        @empty
        <div class="p-10 text-center text-sm text-slate-400">Tidak ada data yang menunggu verifikasi saat ini.</div>
        @endforelse
    </div>

    <div class="px-4 py-3 bg-slate-50 border-t border-slate-200">{{ $pending->links() }}</div>
</div>

<!-- Recent Verification History -->
<div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
    <h2 class="text-base font-bold text-navy-900 mb-3">Riwayat Verifikasi Terbaru</h2>
    <div class="overflow-x-auto">
        <table class="w-full text-xs">
            <thead class="bg-slate-50 text-slate-600 uppercase">
                <tr>
                    <th class="px-3 py-2 text-left">Data</th>
                    <th class="px-3 py-2 text-right">Nilai (USD)</th>
                    <th class="px-3 py-2 text-center">Keputusan</th>
                    <th class="px-3 py-2 text-left">Alasan / Catatan</th>
                    <th class="px-3 py-2 text-left">Verifikator</th>
                    <th class="px-3 py-2 text-right">Waktu</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach($recentReviewed as $r)
                <tr>
                    <td class="px-3 py-2 font-medium">{{ $r->series->partner->name }} &bull; HS {{ $r->series->product->hs_code }} ({{ $r->series->year }}) v{{ $r->version_number }}</td>
                    <td class="px-3 py-2 text-right font-mono">${{ number_format((float)$r->value_usd, 0) }}</td>
                    <td class="px-3 py-2 text-center">
                        <span class="px-2 py-0.5 rounded-full font-semibold {{ $r->status === 'approved' ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' }}">
                            {{ ucfirst($r->status) }}
                        </span>
                    </td>
                    <td class="px-3 py-2 text-slate-600">{{ $r->rejection_reason ?? $r->notes ?? '-' }}</td>
                    <td class="px-3 py-2">{{ $r->verifier?->name }}</td>
                    <td class="px-3 py-2 text-right text-slate-400">{{ $r->verified_at?->format('d M Y H:i') }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
