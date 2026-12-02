<?php

use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\MobileChatController;
use App\Http\Controllers\MobileDeviceController;
use App\Http\Controllers\MobileGoogleController;
use App\Http\Controllers\MobileLabController;
use App\Http\Controllers\MobileSettingsController;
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
// Allow / No on the push that confirms a pre-approval asked from the phone.
// Under /approvals so it shares the path already exposed to the phone.
Route::post('/approvals/preapproval/{token}/{decision}', [MobileSettingsController::class, 'decidePreapproval'])
    ->where(['token' => '[A-Za-z0-9]{48}', 'decision' => 'approve|reject'])
    ->name('approvals.preapproval');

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

    // The phone's browser runs the Google consent: the one-time link from
    // /google/link is the credential, then Google returns to the callback.
    Route::middleware('throttle:20,1')->group(function () {
        Route::get('/google/start/{link}', [MobileGoogleController::class, 'start'])
            ->where('link', '[A-Za-z0-9]{48}')
            ->name('google.start');
        Route::get('/google/callback', [MobileGoogleController::class, 'callback'])->name('google.callback');
    });

    Route::middleware(AuthenticateDevice::class.':'.Device::SCOPE_CHAT)->group(function () {
        Route::get('/me', [MobileDeviceController::class, 'me'])->name('me');
        Route::delete('/me', [MobileDeviceController::class, 'revoke'])->name('revoke');
        Route::post('/chat', [ChatController::class, 'store'])->name('chat.store');
        Route::get('/chat/history', [ChatController::class, 'history'])->name('chat.history');
        Route::get('/chat/sessions', [MobileChatController::class, 'sessions'])->name('chat.sessions');
        Route::post('/tts', [ChatController::class, 'speak'])->name('tts.speak');
        Route::post('/voice/wake', [MobileVoiceController::class, 'wake'])->name('voice.wake');

        // Google accounts (Ajustes > Cuentas de Google).
        Route::post('/google/link', [MobileGoogleController::class, 'link'])->name('google.link');
        Route::get('/google/accounts', [MobileGoogleController::class, 'accounts'])->name('google.accounts');
        Route::post('/google/accounts/{account}/sync', [MobileGoogleController::class, 'sync'])->name('google.sync');
        Route::delete('/google/accounts/{account}', [MobileGoogleController::class, 'disconnect'])->name('google.disconnect');
        Route::patch('/google/calendars/{calendar}', [MobileGoogleController::class, 'select'])->name('google.select');

        // Ajustes: tool switches and pre-approvals, OwnTracks, integrations.
        Route::get('/settings/tools', [MobileSettingsController::class, 'tools'])->name('settings.tools');
        Route::patch('/settings/tools/{name}', [MobileSettingsController::class, 'updateTool'])
            ->where('name', '[A-Za-z0-9_\-]+')
            ->name('settings.tools.update');
        Route::get('/settings/owntracks', [MobileSettingsController::class, 'owntracks'])->name('settings.owntracks');
        Route::get('/settings/integrations', [MobileSettingsController::class, 'integrations'])->name('settings.integrations');
    });

    Route::middleware(AuthenticateDevice::class.':'.Device::SCOPE_LAB)->group(function () {
        Route::get('/tools', [ToolController::class, 'index'])->name('tools.index');

        // The model lab's tabs, proxied to the lab server (MobileLabController).
        Route::get('/lab/health', [MobileLabController::class, 'health'])->name('lab.health');
        Route::get('/lab/system', [MobileLabController::class, 'system'])->name('lab.system');
        Route::post('/lab/brain', [MobileLabController::class, 'brain'])->name('lab.brain');
        Route::post('/lab/stt', [MobileLabController::class, 'stt'])->name('lab.stt');
        Route::post('/lab/tts', [MobileLabController::class, 'tts'])->name('lab.tts');
        Route::post('/lab/decision', [MobileLabController::class, 'decision'])->name('lab.decision');
        Route::post('/tools/{name}', [ToolController::class, 'run'])
            ->where('name', '[A-Za-z0-9_\-]+')
            ->name('tools.run');
    });
});
