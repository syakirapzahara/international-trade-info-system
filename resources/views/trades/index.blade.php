@extends('layouts.app')
@section('title', 'Data Perdagangan')

@section('content')
<div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 mb-5">
    <div>
        <h1 class="text-2xl font-bold text-navy-900">Data Perdagangan Internasional</h1>
        <p class="text-sm text-slate-500">
            @if($isViewer)
            Menampilkan data yang telah <strong>diverifikasi dan dipublikasikan</strong> (hak akses Viewer).
            @else
            Kelola, telusuri versi, dan pantau status verifikasi seluruh data perdagangan.
            @endif
        </p>
    </div>

    @if(auth()->user()->isOperator())
    <div class="flex items-center gap-2">
        <a href="{{ route('trades.create') }}" class="px-4 py-2 rounded-lg bg-navy-900 hover:bg-navy-800 text-white text-sm font-medium">
            + Input Manual
        </a>
        <a href="{{ route('trades.upload') }}" class="px-4 py-2 rounded-lg bg-gold-500 hover:bg-gold-600 text-navy-950 text-sm font-semibold">
            Upload CSV / Excel
        </a>
    </div>
    @endif
</div>

<!-- Filter & Search Form -->
<form method="GET" action="{{ route('trades.index') }}" class="bg-white p-4 rounded-xl border border-slate-200 shadow-sm mb-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 text-sm">
    <input type="text" name="search" value="{{ request('search') }}" placeholder="Cari negara / HS Code / produk..."
           class="lg:col-span-2 px-3 py-2 border border-slate-300 rounded-lg">

    <select name="year" class="px-3 py-2 border border-slate-300 rounded-lg bg-white">
        <option value="">Semua Tahun</option>
        @foreach($years as $y)
        <option value="{{ $y }}" @selected((string)request('year') === (string)$y)>{{ $y }}</option>
        @endforeach
    </select>

    <select name="trade_type" class="px-3 py-2 border border-slate-300 rounded-lg bg-white">
        <option value="">Ekspor &amp; Impor</option>
        <option value="export" @selected(request('trade_type') === 'export')>Export</option>
        <option value="import" @selected(request('trade_type') === 'import')>Import</option>
    </select>

    <select name="source" class="px-3 py-2 border border-slate-300 rounded-lg bg-white">
        <option value="">Semua Sumber</option>
        @foreach($sources as $src)
        <option value="{{ $src->code }}" @selected(request('source') === $src->code)>{{ $src->name }}</option>
        @endforeach
    </select>

    @if(!$isViewer)
    <select name="status" class="px-3 py-2 border border-slate-300 rounded-lg bg-white">
        <option value="">Semua Status</option>
        <option value="approved" @selected(request('status') === 'approved')>Approved</option>
        <option value="pending_verification" @selected(request('status') === 'pending_verification')>Pending Verification</option>
        <option value="rejected" @selected(request('status') === 'rejected')>Rejected</option>
        <option value="duplicate_flagged" @selected(request('status') === 'duplicate_flagged')>Duplicate Flagged</option>
    </select>
    @endif

    <div class="lg:col-span-6 flex flex-wrap items-center justify-between gap-2 pt-2 border-t border-slate-100">
        <div class="flex items-center gap-2 text-xs text-slate-600">
            <span>Urutkan:</span>
            <select name="sort_by" class="px-2 py-1 border border-slate-300 rounded bg-white">
                <option value="created_at" @selected(request('sort_by', 'created_at') === 'created_at')>Terbaru</option>
                <option value="value_usd" @selected(request('sort_by') === 'value_usd')>Nilai USD</option>
                <option value="year" @selected(request('sort_by') === 'year')>Tahun</option>
                <option value="partner" @selected(request('sort_by') === 'partner')>Negara Mitra</option>
                <option value="hs_code" @selected(request('sort_by') === 'hs_code')>HS Code</option>
            </select>
            <select name="sort_dir" class="px-2 py-1 border border-slate-300 rounded bg-white">
                <option value="desc" @selected(request('sort_dir', 'desc') === 'desc')>DESC</option>
                <option value="asc" @selected(request('sort_dir') === 'asc')>ASC</option>
            </select>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('trades.index') }}" class="px-3 py-1.5 rounded-lg border border-slate-300 text-slate-600 hover:bg-slate-50 text-xs font-medium">Reset</a>
            <button type="submit" class="px-4 py-1.5 rounded-lg bg-navy-900 text-white text-xs font-semibold hover:bg-navy-800">Filter Data</button>
        </div>
    </div>
</form>

<!-- Data Table -->
<div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-slate-50 border-b border-slate-200 text-xs uppercase text-slate-600">
                <tr>
                    <th class="px-4 py-3 text-left">Negara</th>
                    <th class="px-4 py-3 text-left">HS Code &amp; Produk</th>
                    <th class="px-4 py-3 text-center">Tahun</th>
                    <th class="px-4 py-3 text-center">Jenis</th>
                    <th class="px-4 py-3 text-right">Nilai (USD)</th>
                    <th class="px-4 py-3 text-left">Sumber</th>
                    <th class="px-4 py-3 text-center">Versi &amp; Status</th>
                    <th class="px-4 py-3 text-right">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($records as $row)
                <tr class="hover:bg-slate-50">
                    <td class="px-4 py-3">
                        <div class="font-semibold text-navy-900">{{ $row->partner }}</div>
                        <div class="text-xs text-slate-400">Reporter: {{ $row->reporter }}</div>
                    </td>
                    <td class="px-4 py-3">
                        <span class="font-mono text-xs px-1.5 py-0.5 rounded bg-slate-100 text-navy-800 font-semibold">{{ $row->hs_code }}</span>
                        <div class="text-xs text-slate-600 mt-0.5 max-w-xs truncate" title="{{ $row->product_name }}">{{ $row->product_name }}</div>
                    </td>
                    <td class="px-4 py-3 text-center font-medium">{{ $row->year }}</td>
                    <td class="px-4 py-3 text-center">
                        <span class="px-2 py-0.5 rounded-full text-xs font-semibold {{ $row->trade_type === 'export' ? 'bg-emerald-50 text-emerald-700' : 'bg-sky-50 text-sky-700' }}">
                            {{ ucfirst($row->trade_type) }}
                        </span>
                    </td>
                    <td class="px-4 py-3 text-right font-mono font-semibold text-navy-900">
                        ${{ number_format((float)$row->value_usd, 2, '.', ',') }}
                    </td>
                    <td class="px-4 py-3 text-xs text-slate-700">{{ $row->source_name }}</td>
                    <td class="px-4 py-3 text-center">
                        <div class="inline-flex flex-col items-center gap-0.5">
                            @php
                                $badgeClass = match($row->status) {
                                    'approved' => 'bg-emerald-100 text-emerald-800',
                                    'pending_verification' => 'bg-amber-100 text-amber-800',
                                    'rejected' => 'bg-rose-100 text-rose-800',
                                    default => 'bg-slate-200 text-slate-700',
                                };
                            @endphp
                            <span class="px-2 py-0.5 rounded-full text-[11px] font-semibold {{ $badgeClass }}">
                                v{{ $row->version_number }} &bull; {{ str_replace('_', ' ', $row->status) }}
                            </span>
                            @if($row->is_published)
                            <span class="text-[10px] font-bold text-emerald-700 uppercase">Published</span>
                            @endif
                        </div>
                    </td>
                    <td class="px-4 py-3 text-right">
                        <a href="{{ route('trades.show', $row->series_id) }}"
                           class="text-xs font-semibold text-navy-800 hover:underline">
                            Riwayat &amp; Detail &rarr;
                        </a>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="8" class="px-4 py-10 text-center text-slate-400">Tidak ada data perdagangan yang cocok dengan filter.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="px-4 py-3 border-t border-slate-200 bg-slate-50">
        {{ $records->links() }}
    </div>
</div>
@endsection
