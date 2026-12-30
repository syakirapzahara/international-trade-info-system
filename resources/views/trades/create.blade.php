@extends('layouts.app')
@section('title', 'Input Data Manual')

@section('content')
<div class="max-w-3xl mx-auto">
    <div class="mb-5">
        <a href="{{ route('trades.index') }}" class="text-xs text-slate-500 hover:underline">&larr; Kembali ke Data Perdagangan</a>
        <h1 class="text-2xl font-bold text-navy-900 mt-1">Input Data Perdagangan Manual</h1>
        <p class="text-sm text-slate-500">
            Data baru atau revisi akan masuk ke tahap <strong>Pending Verification</strong> terlebih dahulu. Jika data identik sudah ada pada sumber yang sama, sistem otomatis menandainya sebagai duplikat.
        </p>
    </div>

    <form method="POST" action="{{ route('trades.store') }}" class="bg-white rounded-xl border border-slate-200 shadow-sm p-6 space-y-4">
        @csrf
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Negara Reporter *</label>
                <input type="text" name="reporter" list="countriesList" value="{{ old('reporter', 'Indonesia') }}" required
                       class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Negara Mitra (Partner) *</label>
                <input type="text" name="partner" list="countriesList" value="{{ old('partner') }}" required placeholder="Contoh: China, Japan"
                       class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
        </div>

        <datalist id="countriesList">
            @foreach($countries as $c)
            <option value="{{ $c->name }}">
            @endforeach
        </datalist>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">HS Code *</label>
                <input type="text" name="hs_code" list="productsList" value="{{ old('hs_code') }}" required placeholder="Contoh: 1511"
                       class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-mono">
            </div>
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Nama Produk (Opsional)</label>
                <input type="text" name="product_name" value="{{ old('product_name') }}" placeholder="Otomatis jika HS Code sudah terdaftar"
                       class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
        </div>

        <datalist id="productsList">
            @foreach($products as $p)
            <option value="{{ $p->hs_code }}">{{ $p->hs_code }} - {{ $p->name }}</option>
            @endforeach
        </datalist>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Tahun *</label>
                <input type="number" name="year" value="{{ old('year', 2024) }}" min="1900" max="2100" required
                       class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Jenis Perdagangan *</label>
                <select name="trade_type" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
                    <option value="export" @selected(old('trade_type') === 'export')>Export</option>
                    <option value="import" @selected(old('trade_type') === 'import')>Import</option>
                </select>
            </div>
            <div>
                <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Sumber Data *</label>
                <select name="data_source_id" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
                    @foreach($sources as $src)
                    <option value="{{ $src->id }}" @selected((string)old('data_source_id') === (string)$src->id)>{{ $src->name }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div>
            <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Nilai Perdagangan (USD) *</label>
            <input type="number" step="0.01" min="0" name="value_usd" value="{{ old('value_usd') }}" required placeholder="Contoh: 850000"
                   class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-mono">
        </div>

        <div>
            <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Catatan / Keterangan</label>
            <textarea name="notes" rows="2" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
                      placeholder="Contoh: Sumber laporan tahunan Trade Map atau alasan pengajuan revisi">{{ old('notes') }}</textarea>
        </div>

        <div class="flex justify-end gap-2 pt-3 border-t border-slate-100">
            <a href="{{ route('trades.index') }}" class="px-4 py-2 rounded-lg border border-slate-300 text-sm text-slate-600 hover:bg-slate-50">Batal</a>
            <button type="submit" class="px-5 py-2 rounded-lg bg-navy-900 hover:bg-navy-800 text-white text-sm font-semibold">
                Ajukan untuk Verifikasi
            </button>
        </div>
    </form>
</div>
@endsection
