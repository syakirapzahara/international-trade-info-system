@extends('layouts.app')
@section('title', 'Upload CSV / Excel')

@section('content')
<div class="mb-5">
    <h1 class="text-2xl font-bold text-navy-900">Upload Data Perdagangan (CSV / Excel)</h1>
    <p class="text-sm text-slate-500">
        Mendukung format tabel standar (<code>reporter, partner, hs_code, year, trade_type, value_usd, source</code>) maupun format asli Trade Map (<code>.xls</code> / <code>.xlsx</code>).
        Sistem melakukan <strong>validasi &amp; deteksi duplikasi sebelum penyimpanan</strong>.
    </p>
</div>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-6">
    <!-- Upload Form -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
        <h2 class="text-base font-bold text-navy-900 mb-3">1. Pilih &amp; Validasi File</h2>
        <form method="POST" action="{{ route('trades.upload.validate') }}" enctype="multipart/form-data" class="space-y-4">
            @csrf
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">File CSV / XLS / XLSX *</label>
                <input type="file" name="file" accept=".csv,.xls,.xlsx" required
                       class="w-full text-xs border border-slate-300 rounded-lg p-2 bg-slate-50">
            </div>
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Sumber Data Default *</label>
                <select name="data_source_id" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
                    @foreach($sources as $src)
                    <option value="{{ $src->id }}">{{ $src->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="grid grid-cols-2 gap-2">
                <div>
                    <label class="block text-[11px] font-semibold uppercase text-slate-500 mb-1">Partner (Opsional)</label>
                    <input type="text" name="fallback_partner" placeholder="Auto dari nama file"
                           class="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs">
                </div>
                <div>
                    <label class="block text-[11px] font-semibold uppercase text-slate-500 mb-1">Jenis (Opsional)</label>
                    <select name="fallback_trade_type" class="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs bg-white">
                        <option value="">Auto</option>
                        <option value="export">Export</option>
                        <option value="import">Import</option>
                    </select>
                </div>
            </div>
            <button type="submit" class="w-full py-2.5 rounded-lg bg-navy-900 hover:bg-navy-800 text-white text-sm font-semibold">
                Validasi File Sebelum Simpan
            </button>
        </form>
    </div>

    <!-- Validation Preview Result -->
    <div class="lg:col-span-2 bg-white rounded-xl border border-slate-200 shadow-sm p-5">
        <h2 class="text-base font-bold text-navy-900 mb-3">2. Hasil Validasi File (Pre-Save Check)</h2>

        @isset($preview)
            @if($preview['is_duplicate_file'])
            <div class="mb-4 p-4 rounded-lg bg-rose-50 border border-rose-300 text-rose-800 text-sm">
                <strong>Peringatan File Duplikat (SHA-256 Match):</strong>
                File <code>{{ $preview['filename'] }}</code> identik dengan unggahan sebelumnya
                (Batch #{{ $preview['existing_batch']['id'] }} pada {{ $preview['existing_batch']['created_at'] }}).
                Penyimpanan diblokir untuk mencegah penggandaan data.
            </div>
            @endif

            <div class="grid grid-cols-2 sm:grid-cols-5 gap-2 mb-4 text-center text-xs">
                <div class="p-2.5 rounded-lg bg-slate-100"><div class="text-slate-500">Total</div><div class="text-lg font-bold">{{ $preview['summary']['total'] }}</div></div>
                <div class="p-2.5 rounded-lg bg-emerald-50 text-emerald-800"><div>Data Baru</div><div class="text-lg font-bold">{{ $preview['summary']['new'] }}</div></div>
                <div class="p-2.5 rounded-lg bg-sky-50 text-sky-800"><div>Usulan Revisi</div><div class="text-lg font-bold">{{ $preview['summary']['revision'] }}</div></div>
                <div class="p-2.5 rounded-lg bg-amber-50 text-amber-800"><div>Duplikat</div><div class="text-lg font-bold">{{ $preview['summary']['duplicate'] }}</div></div>
                <div class="p-2.5 rounded-lg bg-rose-50 text-rose-800"><div>Error</div><div class="text-lg font-bold">{{ $preview['summary']['error'] }}</div></div>
            </div>

            <div class="max-h-72 overflow-y-auto border border-slate-200 rounded-lg mb-4">
                <table class="w-full text-xs">
                    <thead class="bg-slate-50 sticky top-0 text-slate-600 uppercase">
                        <tr>
                            <th class="px-2 py-2 text-left">Baris</th>
                            <th class="px-2 py-2 text-left">Partner &amp; HS</th>
                            <th class="px-2 py-2 text-center">Tahun/Jenis</th>
                            <th class="px-2 py-2 text-right">Nilai USD</th>
                            <th class="px-2 py-2 text-left">Hasil Validasi</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach(array_slice($preview['rows'], 0, 100) as $r)
                        @php
                            $cls = match($r['classification']) {
                                'new' => 'bg-emerald-100 text-emerald-800',
                                'revision' => 'bg-sky-100 text-sky-800',
                                'duplicate' => 'bg-amber-100 text-amber-800',
                                default => 'bg-rose-100 text-rose-800',
                            };
                        @endphp
                        <tr>
                            <td class="px-2 py-1.5 font-mono">#{{ $r['row_number'] }}</td>
                            <td class="px-2 py-1.5">{{ $r['partner'] }} &bull; <span class="font-mono">{{ $r['hs_code'] }}</span></td>
                            <td class="px-2 py-1.5 text-center">{{ $r['year'] }} / {{ $r['trade_type'] }}</td>
                            <td class="px-2 py-1.5 text-right font-mono">{{ is_numeric($r['value_usd']) ? number_format((float)$r['value_usd'], 0) : '-' }}</td>
                            <td class="px-2 py-1.5">
                                <span class="px-1.5 py-0.5 rounded font-semibold uppercase text-[10px] {{ $cls }}">{{ $r['classification'] }}</span>
                                <span class="text-slate-600 ml-1">{{ $r['message'] }}</span>
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if(!$preview['is_duplicate_file'] && ($preview['summary']['new'] + $preview['summary']['revision']) > 0)
            <form method="POST" action="{{ route('trades.upload.commit') }}" class="flex justify-end">
                @csrf
                <input type="hidden" name="preview_token" value="{{ $preview['token'] }}">
                <button type="submit" class="px-5 py-2.5 rounded-lg bg-emerald-700 hover:bg-emerald-600 text-white text-sm font-semibold">
                    Konfirmasi &amp; Kirim ke Antrean Verifikasi ({{ $preview['summary']['new'] + $preview['summary']['revision'] }} baris valid)
                </button>
            </form>
            @endif
        @else
            <div class="py-12 text-center text-sm text-slate-400">
                Unggah file CSV/Excel di sebelah kiri untuk melihat hasil deteksi duplikasi, revisi, dan kelengkapan data sebelum disimpan ke database.
            </div>
        @endisset
    </div>
</div>

<!-- Upload History -->
<div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
    <h2 class="text-base font-bold text-navy-900 mb-3">Riwayat Upload Batch (Proteksi File Hash SHA-256)</h2>
    <div class="overflow-x-auto">
        <table class="w-full text-xs">
            <thead class="bg-slate-50 text-slate-600 uppercase">
                <tr>
                    <th class="px-3 py-2 text-left">Batch</th>
                    <th class="px-3 py-2 text-left">Nama File</th>
                    <th class="px-3 py-2 text-left">Pengunggah</th>
                    <th class="px-3 py-2 text-center">Baru / Revisi / Duplikat / Error</th>
                    <th class="px-3 py-2 text-left">Hash (SHA-256)</th>
                    <th class="px-3 py-2 text-right">Waktu</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($recentBatches as $b)
                <tr>
                    <td class="px-3 py-2 font-mono font-bold">#{{ $b->id }}</td>
                    <td class="px-3 py-2 font-medium">{{ $b->filename }}</td>
                    <td class="px-3 py-2">{{ $b->uploader?->name }}</td>
                    <td class="px-3 py-2 text-center">
                        <span class="text-emerald-700 font-bold">{{ $b->inserted_rows }}</span> /
                        <span class="text-sky-700 font-bold">{{ $b->revision_rows }}</span> /
                        <span class="text-amber-700 font-bold">{{ $b->duplicate_rows }}</span> /
                        <span class="text-rose-700 font-bold">{{ $b->error_rows }}</span>
                    </td>
                    <td class="px-3 py-2 font-mono text-[11px] text-slate-400">{{ substr($b->file_hash, 0, 16) }}...</td>
                    <td class="px-3 py-2 text-right text-slate-500">{{ $b->created_at?->format('d M Y H:i') }}</td>
                </tr>
                @empty
                <tr><td colspan="6" class="px-3 py-6 text-center text-slate-400">Belum ada riwayat upload batch.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
