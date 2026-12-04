<?php

use App\Http\Controllers\SessionController;
use App\Http\Controllers\StudySessionController;
use App\Http\Controllers\VocabularyController;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json(['status' => 'ok']);
});

Route::middleware('web')->group(function () {
    Route::get('/csrf-cookie', [SessionController::class, 'csrfCookie']);
    Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:10,1');

    Route::middleware('auth:web')->group(function () {
        Route::get('/me', [SessionController::class, 'show']);
        Route::post('/logout', [SessionController::class, 'destroy']);

        Route::get('/words', [VocabularyController::class, 'index']);
        Route::get('/study-words', [VocabularyController::class, 'progress']);
        Route::post('/study-words', [VocabularyController::class, 'store']);
        Route::post('/study-words/{wordId}/relearn', [VocabularyController::class, 'relearn'])->whereNumber('wordId');

        Route::post('/study-sessions', [StudySessionController::class, 'store']);
        Route::post('/study-sessions/{session}/completion', [StudySessionController::class, 'complete'])->whereUuid('session');
    });
});
