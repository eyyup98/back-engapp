<?php

use App\EnglishGalaxy\Recordings;
use App\Http\Controllers\EnglishGalaxySyncController;
use App\Http\Controllers\PersonalWordAudioController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\StudySessionController;
use App\Http\Controllers\StudySettingsController;
use App\Http\Controllers\StudyStatisticsController;
use App\Http\Controllers\VocabularyController;
use App\Http\Controllers\WordImageController;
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
        Route::get('/english-galaxy/sync', [EnglishGalaxySyncController::class, 'show']);
        Route::post('/english-galaxy/sync', [EnglishGalaxySyncController::class, 'store']);

        Route::get('/words', [VocabularyController::class, 'index']);
        Route::post('/words/{wordId}/translations', [VocabularyController::class, 'addTranslation'])->whereNumber('wordId');
        Route::post('/personal-words', [VocabularyController::class, 'storePersonal']);
        Route::patch('/personal-words/{wordId}', [VocabularyController::class, 'updatePersonal'])->whereNumber('wordId');
        Route::delete('/personal-words/{wordId}', [VocabularyController::class, 'deletePersonal'])->whereNumber('wordId');
        Route::get('/personal-word-audio/{wordId}/{batch}/{variant}', PersonalWordAudioController::class)
            ->whereNumber('wordId')->whereUlid('batch')->where('variant', Recordings::VARIANT_PATTERN)->name('personal-word-audio');
        Route::get('/word-image/{wordId}/{hash}', WordImageController::class)
            ->whereNumber('wordId')->where('hash', '[a-f0-9]{64}')->name('word-image');
        Route::get('/study-words', [VocabularyController::class, 'progress']);
        Route::get('/study-statistics', StudyStatisticsController::class);
        Route::post('/study-words', [VocabularyController::class, 'store']);
        Route::post('/study-words/{wordId}/learn', [VocabularyController::class, 'learn'])->whereNumber('wordId');
        Route::post('/study-words/{wordId}/relearn', [VocabularyController::class, 'relearn'])->whereNumber('wordId');

        Route::patch('/study-settings', [StudySettingsController::class, 'update']);
        Route::post('/study-sessions/preview', [StudySessionController::class, 'preview']);
        Route::post('/study-sessions', [StudySessionController::class, 'store']);
        Route::post('/study-sessions/{session}/completion', [StudySessionController::class, 'complete'])->whereUuid('session');
    });
});
