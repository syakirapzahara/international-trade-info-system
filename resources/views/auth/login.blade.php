@extends('layouts.app')
@section('title', 'Masuk')

@section('content')
<div class="min-h-[80vh] flex items-center justify-center">
    <div class="w-full max-w-md bg-white rounded-2xl shadow-lg border border-slate-200 overflow-hidden">
        <div class="bg-navy-900 px-6 py-6 text-white">
            <div class="flex items-center space-x-3">
                <div class="w-10 h-10 rounded-xl bg-gold-500 text-navy-950 font-bold flex items-center justify-center text-lg">
                    IT
                </div>
                <div>
                    <h1 class="text-lg font-bold tracking-wide">International Trade Info System</h1>
                    <p class="text-xs text-slate-300">Portal Manajemen & Analitik Data Perdagangan</p>
                </div>
            </div>
        </div>

        <div class="p-6">
            <form method="POST" action="{{ route('login.submit') }}" class="space-y-4">
                @csrf
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Email</label>
                    <input type="email" name="email" id="email" value="{{ old('email') }}" required autofocus
                           class="w-full px-3.5 py-2.5 rounded-lg border border-slate-300 text-sm focus:outline-none focus:ring-2 focus:ring-navy-800"
                           placeholder="operator@trade.gov.id">
                </div>
                <div>
                    <label class="block text-xs font-semibold uppercase text-slate-600 mb-1">Kata Sandi</label>
                    <input type="password" name="password" id="password" required
                           class="w-full px-3.5 py-2.5 rounded-lg border border-slate-300 text-sm focus:outline-none focus:ring-2 focus:ring-navy-800"
                           placeholder="••••••••">
                </div>
                <button type="submit"
                        class="w-full py-2.5 rounded-lg bg-navy-900 hover:bg-navy-800 text-white font-semibold text-sm transition shadow-sm">
                    Masuk ke Sistem
                </button>
            </form>

            <div class="mt-6 pt-5 border-t border-slate-200">
                <p class="text-xs font-semibold text-slate-500 uppercase mb-2.5">Akun Simulasi RBAC (Password: <code class="text-slate-700">password</code>)</p>
                <div class="grid grid-cols-1 gap-2 text-xs">
                    <button type="button" onclick="fillLogin('operator@trade.gov.id')"
                            class="flex items-center justify-between px-3 py-2 rounded-lg border border-slate-200 hover:bg-slate-50 text-left">
                        <span><strong>Operator</strong> — Input, Upload & Ajukan Revisi</span>
                        <span class="text-navy-800 font-mono">operator@trade.gov.id</span>
                    </button>
                    <button type="button" onclick="fillLogin('verifikator@trade.gov.id')"
                            class="flex items-center justify-between px-3 py-2 rounded-lg border border-slate-200 hover:bg-slate-50 text-left">
                        <span><strong>Verifikator</strong> — Setujui / Tolak Data</span>
                        <span class="text-navy-800 font-mono">verifikator@trade.gov.id</span>
                    </button>
                    <button type="button" onclick="fillLogin('viewer@trade.gov.id')"
                            class="flex items-center justify-between px-3 py-2 rounded-lg border border-slate-200 hover:bg-slate-50 text-left">
                        <span><strong>Viewer</strong> — Lihat Data Terpublikasi</span>
                        <span class="text-navy-800 font-mono">viewer@trade.gov.id</span>
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
    function fillLogin(email) {
        document.getElementById('email').value = email;
        document.getElementById('password').value = 'password';
    }
</script>
@endpush
@endsection
