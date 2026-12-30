<?php

use App\Http\Controllers\Api\TradeApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Token issuance for API clients (Operator / Verifikator / Viewer)
    Route::post('/auth/token', [TradeApiController::class, 'issueToken']);

    // Published trade data endpoint (Read-only, verified & published data only)
    Route::get('/trades', [TradeApiController::class, 'index']);

    // Protected endpoints with strict RBAC
    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/trades', [TradeApiController::class, 'store'])->middleware('role:operator');
        Route::post('/trades/versions/{version}/approve', [TradeApiController::class, 'approve'])->middleware('role:verifikator');
        Route::post('/trades/versions/{version}/reject', [TradeApiController::class, 'reject'])->middleware('role:verifikator');
        Route::post('/ai/ask', [TradeApiController::class, 'aiAsk']);
    });
});
