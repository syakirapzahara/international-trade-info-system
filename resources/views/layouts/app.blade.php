<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Dashboard') — International Trade Information System</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        navy: { 800: '#133152', 900: '#0b2239', 950: '#071728' },
                        gold: { 500: '#c8a24a', 600: '#b08b36' }
                    }
                }
            }
        }
    </script>
</head>
<body class="bg-slate-50 text-slate-800 min-h-screen flex flex-col">
    @auth
    <nav class="bg-navy-900 text-white shadow-md border-b border-navy-800">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex items-center justify-between h-16">
                <div class="flex items-center space-x-6">
                    <a href="{{ route('dashboard') }}" class="flex items-center space-x-2.5">
                        <div class="w-8 h-8 rounded-lg bg-gold-500 text-navy-950 font-bold flex items-center justify-center text-sm shadow">
                            IT
                        </div>
                        <div class="leading-tight">
                            <div class="font-semibold text-sm tracking-wide">Trade Data Portal</div>
                            <div class="text-[11px] text-slate-300">International Trade Info System</div>
                        </div>
                    </a>

                    <div class="hidden md:flex items-center space-x-1 text-sm">
                        <a href="{{ route('dashboard') }}"
                           class="px-3 py-2 rounded-md {{ request()->routeIs('dashboard') ? 'bg-navy-800 text-gold-500 font-medium' : 'text-slate-200 hover:bg-navy-800' }}">
                            Dashboard
                        </a>
                        <a href="{{ route('trades.index') }}"
                           class="px-3 py-2 rounded-md {{ request()->routeIs('trades.index', 'trades.show') ? 'bg-navy-800 text-gold-500 font-medium' : 'text-slate-200 hover:bg-navy-800' }}">
                            Data Perdagangan
                        </a>

                        @if(auth()->user()->isOperator())
                        <a href="{{ route('trades.create') }}"
                           class="px-3 py-2 rounded-md {{ request()->routeIs('trades.create') ? 'bg-navy-800 text-gold-500 font-medium' : 'text-slate-200 hover:bg-navy-800' }}">
                            Input Manual
                        </a>
                        <a href="{{ route('trades.upload') }}"
                           class="px-3 py-2 rounded-md {{ request()->routeIs('trades.upload*') ? 'bg-navy-800 text-gold-500 font-medium' : 'text-slate-200 hover:bg-navy-800' }}">
                            Upload CSV/Excel
                        </a>
                        @endif

                        @if(auth()->user()->isVerifikator())
                        @php $pendingCount = \App\Models\TradeVersion::where('status', 'pending_verification')->count(); @endphp
                        <a href="{{ route('verifications.index') }}"
                           class="px-3 py-2 rounded-md flex items-center space-x-1.5 {{ request()->routeIs('verifications.*') ? 'bg-navy-800 text-gold-500 font-medium' : 'text-slate-200 hover:bg-navy-800' }}">
                            <span>Verifikasi</span>
                            @if($pendingCount > 0)
                            <span class="px-1.5 py-0.5 text-xs rounded-full bg-amber-500 text-navy-950 font-bold">{{ $pendingCount }}</span>
                            @endif
                        </a>
                        @endif

                        <a href="{{ route('ai.index') }}"
                           class="px-3 py-2 rounded-md {{ request()->routeIs('ai.*') ? 'bg-navy-800 text-gold-500 font-medium' : 'text-slate-200 hover:bg-navy-800' }}">
                            AI Assistant
                        </a>
                    </div>
                </div>

                <div class="flex items-center space-x-3 text-sm">
                    <div class="text-right hidden sm:block leading-tight">
                        <div class="font-medium text-white">{{ auth()->user()->name }}</div>
                        <span class="inline-block text-[11px] uppercase tracking-wider px-2 py-0.5 rounded bg-navy-800 text-gold-500 font-semibold">
                            {{ auth()->user()->role }}
                        </span>
                    </div>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="px-3 py-1.5 rounded-md bg-slate-700 hover:bg-slate-600 text-xs font-medium text-white transition">
                            Keluar
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </nav>
    @endauth

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-6">
        @if(session('success'))
        <div class="mb-4 p-4 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm flex items-start justify-between">
            <span>{{ session('success') }}</span>
        </div>
        @endif

        @if(session('warning'))
        <div class="mb-4 p-4 rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-sm">
            {{ session('warning') }}
        </div>
        @endif

        @if($errors->any())
        <div class="mb-4 p-4 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-sm">
            <ul class="list-disc pl-5 space-y-1">
                @foreach($errors->all() as $err)
                <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
        @endif

        @yield('content')
    </main>

    <footer class="border-t border-slate-200 bg-white py-4 text-center text-xs text-slate-500">
        International Trade Information System &bull; Verified Multi-Source Trade Data Governance
    </footer>

    @stack('scripts')
</body>
</html>
