@extends('layouts.app')
@section('title', 'Riwayat & Detail Data')

@section('content')
<div class="mb-5">
    <a href="{{ route('trades.index') }}" class="text-xs text-slate-500 hover:underline">&larr; Kembali ke Data Perdagangan</a>
    <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-2 mt-1">
        <div>
            <h1 class="text-2xl font-bold text-navy-900">
                {{ $series->reporter->name }} &rarr; {{ $series->partner->name }}
                <span class="font-mono text-lg text-navy-800">(HS {{ $series->product->hs_code }})</span>
            </h1>
            <p class="text-sm text-slate-500">
                {{ $series->product->name }} &bull; Tahun <strong>{{ $series->year }}</strong> &bull;
                <strong>{{ ucfirst($series->trade_type) }}</strong> &bull; Sumber: <strong>{{ $series->dataSource->name }}</strong>
            </p>
        </div>
        <div class="bg-white px-4 py-2.5 rounded-xl border border-slate-200 text-right">
            <div class="text-[11px] uppercase text-slate-400 font-semibold">Nilai Aktif Terpublikasi</div>
            <div class="text-lg font-bold text-emerald-700 font-mono">
                @if($series->publishedVersion)
                    ${{ number_format((float)$series->publishedVersion->value_usd, 2, '.', ',') }}
                    <span class="text-xs text-slate-400 font-sans">(v{{ $series->publishedVersion->version_number }})</span>
                @else
                    <span class="text-amber-600 text-sm font-sans">Belum Dipublikasikan</span>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Version History Timeline -->
    <div class="lg:col-span-2 bg-white rounded-xl border border-slate-200 shadow-sm p-5">
        <h2 class="text-base font-bold text-navy-900 mb-1">Riwayat Perubahan Nilai (Versioning)</h2>
        <p class="text-xs text-slate-500 mb-4">Seluruh versi terdahulu dipertahankan agar setiap revisi, penolakan, maupun upaya duplikasi dapat ditelusuri.</p>

        <div class="space-y-3">
            @forelse($versions as $v)
            <div class="p-4 rounded-xl border {{ $v->is_published ? 'border-emerald-300 bg-emerald-50/40' : 'border-slate-200 bg-white' }}">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                    <div class="flex items-center gap-2">
                        <span class="px-2 py-0.5 rounded bg-navy-900 text-white text-xs font-mono font-bold">v{{ $v->version_number }}</span>
                        <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ str_replace('_', ' ', $v->change_type) }}</span>
                        @php
                            $stClass = match($v->status) {
                                'approved' => 'bg-emerald-100 text-emerald-800',
                                'pending_verification' => 'bg-amber-100 text-amber-800',
                                'rejected' => 'bg-rose-100 text-rose-800',
                                default => 'bg-slate-200 text-slate-700',
                            };
                        @endphp
                        <span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ $stClass }}">{{ str_replace('_', ' ', $v->status) }}</span>
                        @if($v->is_published)
                        <span class="px-2 py-0.5 rounded-full text-[11px] font-bold bg-emerald-600 text-white">AKTIF TERPUBLIKASI</span>
                        @endif
                    </div>
                    <div class="text-base font-bold font-mono text-navy-900">
                        ${{ number_format((float)$v->value_usd, 2, '.', ',') }}
                    </div>
                </div>

                @if($v->notes)
                <p class="text-xs text-slate-600 mb-2"><strong>Catatan:</strong> {{ $v->notes }}</p>
                @endif

                @if($v->rejection_reason)
                <div class="p-2.5 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-800 mb-2">
                    <strong>Alasan Penolakan:</strong> {{ $v->rejection_reason }}
                </div>
                @endif

                <div class="text-[11px] text-slate-400 flex flex-wrap gap-x-4 gap-y-1">
                    <span>Diajukan oleh: <strong class="text-slate-600">{{ $v->submitter?->name }}</strong> ({{ $v->created_at?->format('d M Y H:i') }})</span>
                    @if($v->verifier)
                    <span>Diverifikasi oleh: <strong class="text-slate-600">{{ $v->verifier->name }}</strong> ({{ $v->verified_at?->format('d M Y H:i') }})</span>
                    @endif
                </div>
            </div>
            @empty
            <p class="text-sm text-slate-400">Belum ada versi terpublikasi untuk seri ini.</p>
            @endforelse
        </div>
    </div>

    <!-- Sidebar: Operator Revision Form + Cross-Source Comparison -->
    <div class="space-y-6">
        @if(auth()->user()->isOperator())
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
            <h2 class="text-base font-bold text-navy-900 mb-1">Ajukan Revisi / Perbaikan Nilai</h2>
            <p class="text-xs text-slate-500 mb-4">
                Revisi akan membuat versi baru (<strong>Pending Verification</strong>) tanpa menggantikan data terpublikasi lama sebelum disetujui Verifikator.
                Dilengkapi <em>Optimistic Locking</em> (<code class="text-navy-800">lock_version={{ $series->lock_version }}</code>).
            </p>
            <form method="POST" action="{{ route('trades.revise', $series->id) }}" class="space-y-3">
                @csrf
                <input type="hidden" name="lock_version" value="{{ $series->lock_version }}">
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Nilai Revisi Baru (USD) *</label>
                    <input type="number" step="0.01" min="0" name="value_usd" required
                           value="{{ old('value_usd', $series->publishedVersion?->value_usd) }}"
                           class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-mono">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Alasan / Catatan Revisi</label>
                    <textarea name="notes" rows="2" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
                              placeholder="Jelaskan dasar koreksi atau revisi nilai">{{ old('notes') }}</textarea>
                </div>
                <button type="submit" class="w-full py-2 rounded-lg bg-navy-900 hover:bg-navy-800 text-white text-sm font-semibold">
                    Kirim Usulan Revisi
                </button>
            </form>
        </div>
        @endif

        <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
            <h2 class="text-base font-bold text-navy-900 mb-1">Perbandingan Sumber Lain</h2>
            <p class="text-xs text-slate-500 mb-3">Data dari sumber berbeda untuk negara, produk, tahun, dan jenis yang sama.</p>
            @forelse($otherSources as $other)
            <div class="p-3 rounded-lg bg-slate-50 border border-slate-100 flex items-center justify-between text-xs mb-2">
                <div>
                    <div class="font-bold text-navy-900">{{ $other->dataSource->name }}</div>
                    <a href="{{ route('trades.show', $other->id) }}" class="text-navy-800 hover:underline">Lihat riwayat &rarr;</a>
                </div>
                <div class="font-mono font-bold text-slate-800">
                    @if($other->publishedVersion)
                    ${{ number_format((float)$other->publishedVersion->value_usd, 2, '.', ',') }}
                    @else
                    <span class="text-slate-400">Belum published</span>
                    @endif
                </div>
            </div>
            @empty
            <p class="text-xs text-slate-400">Tidak ada data dari sumber lain untuk seri ini.</p>
            @endforelse
        </div>
    </div>
</div>
@endsection
