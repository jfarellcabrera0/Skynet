<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\MobileChatController;
use App\Http\Controllers\MobileDeviceController;
use App\Http\Controllers\MobileVoiceController;
use App\Http\Controllers\OwntracksController;
use App\Http\Controllers\PushFeedbackController;
use App\Http\Controllers\ToolController;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Middleware\LabRequestsOnly;
use App\Models\Device;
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

// Model lab: list the registered tools and run one directly (no brain).
// External tools still go through the approval gate. JSON-only and local
// hosts only, so a web page can't trigger tools (LabRequestsOnly).
Route::middleware(LabRequestsOnly::class)->group(function () {
    Route::get('/tools', [ToolController::class, 'index'])
        ->name('tools.index');

    Route::post('/tools/{name}', [ToolController::class, 'run'])
        ->where('name', '[A-Za-z0-9_\-]+')
        ->name('tools.run');
});

// Phone location from OwnTracks (HTTP mode, Basic auth). Exposed to the phone
// on its own through `tailscale serve --set-path`, never the whole app.
Route::post('/ingest/owntracks', [OwntracksController::class, 'store'])
    ->name('ingest.owntracks');

// Approve / Reject buttons on approval pushes. The one-time token is the
// credential; expose only this path to the phone (tailscale serve --set-path).
Route::post('/approvals/{token}/{decision}', [ApprovalController::class, 'decide'])
    ->where(['token' => '[A-Za-z0-9]{48}', 'decision' => 'approve|reject'])
    ->name('approvals.decide');

// "No me sirve" button on pushes. Under /approvals so it shares the one path
// already exposed to the phone; the one-time token is the credential.
Route::post('/approvals/feedback/{token}', [PushFeedbackController::class, 'notUseful'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->name('push.feedback');

// Android apps (android/). Exposed to the phone on its own through
// `tailscale serve --set-path=/mobile`, never the whole app. Pairing trades a
// one-time code from `php artisan device:pair` for a device token; every
// other route needs that token (AuthenticateDevice), and the lab routes need
// a device paired with --lab.
Route::prefix('mobile')->name('mobile.')->group(function () {
    Route::post('/pair', [MobileDeviceController::class, 'pair'])
        ->middleware('throttle:10,1')
        ->name('pair');

    Route::middleware(AuthenticateDevice::class.':'.Device::SCOPE_CHAT)->group(function () {
        Route::get('/me', [MobileDeviceController::class, 'me'])->name('me');
        Route::delete('/me', [MobileDeviceController::class, 'revoke'])->name('revoke');
        Route::post('/chat', [ChatController::class, 'store'])->name('chat.store');
        Route::get('/chat/history', [ChatController::class, 'history'])->name('chat.history');
        Route::get('/chat/sessions', [MobileChatController::class, 'sessions'])->name('chat.sessions');
        Route::post('/tts', [ChatController::class, 'speak'])->name('tts.speak');
        Route::post('/voice/wake', [MobileVoiceController::class, 'wake'])->name('voice.wake');
    });

    Route::middleware(AuthenticateDevice::class.':'.Device::SCOPE_LAB)->group(function () {
        Route::get('/tools', [ToolController::class, 'index'])->name('tools.index');
        Route::post('/tools/{name}', [ToolController::class, 'run'])
            ->where('name', '[A-Za-z0-9_\-]+')
            ->name('tools.run');
    });
});
