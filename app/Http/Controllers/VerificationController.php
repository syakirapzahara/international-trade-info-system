<?php

namespace App\Http\Controllers;

use App\Models\TradeVersion;
use App\Services\TradeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class VerificationController extends Controller
{
    public function __construct(private readonly TradeService $tradeService)
    {
    }

    public function index(): View
    {
        $pending = TradeVersion::with([
            'series.reporter',
            'series.partner',
            'series.product',
            'series.dataSource',
            'series.publishedVersion',
            'submitter',
        ])
            ->where('status', TradeVersion::STATUS_PENDING)
            ->orderBy('created_at')
            ->paginate(15);

        $recentReviewed = TradeVersion::with([
            'series.reporter',
            'series.partner',
            'series.product',
            'series.dataSource',
            'submitter',
            'verifier',
        ])
            ->whereIn('status', [TradeVersion::STATUS_APPROVED, TradeVersion::STATUS_REJECTED])
            ->orderByDesc('verified_at')
            ->limit(15)
            ->get();

        return view('verifications.index', compact('pending', 'recentReviewed'));
    }

    public function approve(Request $request, TradeVersion $version): RedirectResponse
    {
        try {
            $this->tradeService->approveVersion($version, $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Data versi #' . $version->version_number . ' berhasil disetujui, dipublikasikan, dan cache dashboard telah diperbarui.');
    }

    public function reject(Request $request, TradeVersion $version): RedirectResponse
    {
        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'rejection_reason.required' => 'Verifikator wajib memberikan alasan penolakan.',
            'rejection_reason.min' => 'Alasan penolakan minimal 5 karakter.',
        ]);

        try {
            $this->tradeService->rejectVersion($version, $request->user(), $validated['rejection_reason']);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return back()->with('success', 'Data versi #' . $version->version_number . ' telah ditolak dengan alasan tercatat. Operator dapat memperbaiki dan mengajukan kembali.');
    }
}
