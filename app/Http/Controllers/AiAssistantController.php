<?php

namespace App\Http\Controllers;

use App\Models\DataSource;
use App\Services\AiTradeAssistantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AiAssistantController extends Controller
{
    public function __construct(private readonly AiTradeAssistantService $assistant)
    {
    }

    public function index(): View
    {
        $sources = DataSource::where('is_active', true)->orderBy('priority')->get();

        return view('ai.index', compact('sources'));
    }

    public function ask(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'max:500'],
            'source' => ['nullable', 'string', 'max:50'],
        ]);

        $result = $this->assistant->ask(
            $validated['question'],
            $validated['source'] ?? 'trade_map'
        );

        return response()->json($result);
    }
}
