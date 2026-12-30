@extends('layouts.app')
@section('title', 'AI Trade Assistant')

@section('content')
<div class="max-w-4xl mx-auto">
    <div class="mb-5">
        <h1 class="text-2xl font-bold text-navy-900">AI Trade Query Assistant</h1>
        <p class="text-sm text-slate-500">
            Tanyakan informasi perdagangan internasional dalam bahasa alami. Jawaban dieksekusi langsung terhadap
            <strong>data terverifikasi &amp; terpublikasi di database</strong>, disertai bukti verifikasi, dan menolak menjawab jika tidak ada data pendukung.
        </p>
    </div>

    <!-- Quick Prompt Examples -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 mb-5">
        <div class="text-xs font-semibold uppercase text-slate-500 mb-2">Contoh Pertanyaan Uji:</div>
        <div class="flex flex-wrap gap-2 text-xs">
            <button type="button" onclick="askSample('Berapa nilai ekspor Indonesia ke Jepang pada 2024?')"
                    class="px-3 py-1.5 rounded-full bg-slate-100 hover:bg-navy-900 hover:text-white transition">
                Berapa nilai ekspor Indonesia ke Jepang pada 2024?
            </button>
            <button type="button" onclick="askSample('Produk apa yang pertumbuhan ekspornya tertinggi?')"
                    class="px-3 py-1.5 rounded-full bg-slate-100 hover:bg-navy-900 hover:text-white transition">
                Produk apa yang pertumbuhan ekspornya tertinggi?
            </button>
            <button type="button" onclick="askSample('Apakah terdapat perbedaan nilai antar-sumber?')"
                    class="px-3 py-1.5 rounded-full bg-slate-100 hover:bg-navy-900 hover:text-white transition">
                Apakah terdapat perbedaan nilai antar-sumber?
            </button>
            <button type="button" onclick="askSample('Bagaimana neraca perdagangan Indonesia?')"
                    class="px-3 py-1.5 rounded-full bg-slate-100 hover:bg-navy-900 hover:text-white transition">
                Bagaimana neraca perdagangan Indonesia?
            </button>
            <button type="button" onclick="askSample('Berapa nilai ekspor Indonesia ke Mars pada 2035?')"
                    class="px-3 py-1.5 rounded-full bg-rose-50 text-rose-700 hover:bg-rose-600 hover:text-white transition">
                [Uji Tanpa Data] Ekspor ke Mars 2035?
            </button>
            <button type="button" onclick="askSample('Siapa pemenang piala dunia 2022?')"
                    class="px-3 py-1.5 rounded-full bg-rose-50 text-rose-700 hover:bg-rose-600 hover:text-white transition">
                [Uji Di Luar Cakupan] Siapa pemenang piala dunia?
            </button>
        </div>
    </div>

    <!-- Query Box -->
    <form id="aiForm" class="bg-white rounded-xl border border-slate-200 shadow-sm p-4 mb-5 flex flex-col sm:flex-row gap-2">
        <select id="aiSource" class="px-3 py-2.5 border border-slate-300 rounded-lg text-sm bg-white">
            @foreach($sources as $src)
            <option value="{{ $src->code }}">{{ $src->name }}</option>
            @endforeach
        </select>
        <input type="text" id="aiQuestion" required placeholder="Tulis pertanyaan Anda tentang data perdagangan..."
               class="flex-1 px-4 py-2.5 border border-slate-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-navy-800">
        <button type="submit" id="aiSubmitBtn"
                class="px-5 py-2.5 rounded-lg bg-navy-900 hover:bg-navy-800 text-white text-sm font-semibold">
            Tanyakan AI
        </button>
    </form>

    <!-- Conversation / Result Output -->
    <div id="aiResults" class="space-y-4"></div>
</div>

@push('scripts')
<script>
const aiForm = document.getElementById('aiForm');
const aiQuestion = document.getElementById('aiQuestion');
const aiSource = document.getElementById('aiSource');
const aiResults = document.getElementById('aiResults');
const aiSubmitBtn = document.getElementById('aiSubmitBtn');

function askSample(q) {
    aiQuestion.value = q;
    aiForm.dispatchEvent(new Event('submit'));
}

aiForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const question = aiQuestion.value.trim();
    if (!question) return;

    aiSubmitBtn.disabled = true;
    aiSubmitBtn.textContent = 'Memverifikasi DB...';

    try {
        const res = await fetch("{{ route('ai.ask') }}", {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({ question, source: aiSource.value })
        });
        const data = await res.json();

        const badge = data.supported_by_data
            ? `<span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-emerald-100 text-emerald-800">TERVERIFIKASI DATABASE (${data.verification_status})</span>`
            : `<span class="px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-rose-100 text-rose-800">TIDAK ADA DATA PENDUKUNG (${data.verification_status})</span>`;

        const evidenceJson = JSON.stringify(data.verification.evidence_rows || [], null, 2);

        const card = document.createElement('div');
        card.className = 'bg-white rounded-xl border border-slate-200 shadow-sm p-5';
        card.innerHTML = `
            <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                <div class="text-sm font-bold text-navy-900">Q: ${escapeHtml(question)}</div>
                ${badge}
            </div>
            <div class="text-sm text-slate-800 whitespace-pre-line leading-relaxed bg-slate-50 p-4 rounded-lg border border-slate-100">${escapeHtml(data.answer)}</div>
            <details class="mt-3 text-xs text-slate-600">
                <summary class="cursor-pointer font-semibold text-navy-800 hover:underline">
                    Lihat Bukti Verifikasi Database (${data.verification.matched_records} baris &bull; Engine: ${data.engine})
                </summary>
                <div class="mt-2 p-3 rounded-lg bg-slate-900 text-slate-100 font-mono text-[11px] overflow-x-auto space-y-1">
                    <div><span class="text-amber-400">Policy:</span> ${escapeHtml(data.verification.policy)}</div>
                    <div><span class="text-amber-400">Source:</span> ${escapeHtml(data.verification.source_used || '-')}</div>
                    <div><span class="text-amber-400">Query Summary:</span> ${escapeHtml(data.verification.sql_summary || '-')}</div>
                    <pre class="mt-2 text-emerald-300">${escapeHtml(evidenceJson)}</pre>
                </div>
            </details>
        `;
        aiResults.prepend(card);
    } catch (err) {
        alert('Terjadi kesalahan saat menghubungi AI Assistant.');
    } finally {
        aiSubmitBtn.disabled = false;
        aiSubmitBtn.textContent = 'Tanyakan AI';
    }
});

function escapeHtml(str) {
    return String(str).replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}
</script>
@endpush
@endsection
