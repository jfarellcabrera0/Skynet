<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\OwntracksController;
use Illuminate\Support\Facades\Route;

// Stateless sync JSON contract (Fase 0): transport layer only — swappable to
// SSE later without touching the orchestrator core.
Route::post('/chat', [ChatController::class, 'store'])
    ->name('chat.store');

// Local TTS for assistant replies (docker/models); returns audio/wav.
Route::post('/tts', [ChatController::class, 'speak'])
    ->name('tts.speak');

Route::get('/chat/history', [ChatController::class, 'history'])
    ->name('chat.history');

// Phone location from OwnTracks (HTTP mode, Basic auth). Exposed to the phone
// on its own through `tailscale serve --set-path`, never the whole app.
Route::post('/ingest/owntracks', [OwntracksController::class, 'store'])
    ->name('ingest.owntracks');
