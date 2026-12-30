<?php

use App\Http\Controllers\AiAssistantController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\TradeController;
use App\Http\Controllers\VerificationController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('dashboard'));

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.submit');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Dashboard (All authenticated roles: Operator, Verifikator, Viewer)
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Trade Data Viewing (Viewer only sees published; Operator & Verifikator see all)
    Route::get('/trades', [TradeController::class, 'index'])->name('trades.index');

    // Operator-only Data Entry, Revision & Bulk CSV/Excel Upload
    Route::middleware('role:operator')->group(function () {
        Route::get('/trades/create', [TradeController::class, 'create'])->name('trades.create');
        Route::post('/trades', [TradeController::class, 'store'])->name('trades.store');
        Route::post('/trades/{series}/revise', [TradeController::class, 'revise'])->name('trades.revise');

        Route::get('/trades/upload', [TradeController::class, 'uploadForm'])->name('trades.upload');
        Route::post('/trades/upload/validate', [TradeController::class, 'validateUpload'])->name('trades.upload.validate');
        Route::post('/trades/upload/commit', [TradeController::class, 'commitUpload'])->name('trades.upload.commit');
    });

    Route::get('/trades/{series}', [TradeController::class, 'show'])->name('trades.show');

    // Verifikator-only Verification Queue
    Route::middleware('role:verifikator')->group(function () {
        Route::get('/verifications', [VerificationController::class, 'index'])->name('verifications.index');
        Route::post('/verifications/{version}/approve', [VerificationController::class, 'approve'])->name('verifications.approve');
        Route::post('/verifications/{version}/reject', [VerificationController::class, 'reject'])->name('verifications.reject');
    });

    // AI Trade Assistant (All authenticated roles)
    Route::get('/ai-assistant', [AiAssistantController::class, 'index'])->name('ai.index');
    Route::post('/ai-assistant/ask', [AiAssistantController::class, 'ask'])->name('ai.ask');
});
