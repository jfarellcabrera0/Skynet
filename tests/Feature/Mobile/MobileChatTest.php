<?php

use App\Models\Device;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\Devices\DevicePairingService;

/**
 * The phone lists chat threads and reads longer histories than the web.
 */
beforeEach(function () {
    $this->owner = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    $code = app(DevicePairingService::class)->start($this->owner, 'Pixel', [Device::SCOPE_CHAT]);
    $this->auth = ['Authorization' => 'Bearer '.$this->postJson('/mobile/pair', ['code' => $code->code])->json('token')];
    $this->conversations = app(ConversationService::class);
});

it('lists threads, most recently active first, with a title and a preview', function () {
    $old = $this->conversations->resolve('old', $this->owner->id);
    $this->conversations->append($old, 'user', '¿Qué tengo mañana?');
    $this->conversations->append($old, 'assistant', 'Nada en el calendario.');

    $this->travel(5)->minutes();
    $new = $this->conversations->resolve('new', $this->owner->id);
    $this->conversations->append($new, 'user', 'Guarda una nota');
    $this->conversations->append($new, 'assistant', 'Hecho.');

    // A thread with no messages yet is not listed.
    $this->conversations->resolve('empty', $this->owner->id);

    $response = $this->getJson('/mobile/chat/sessions', $this->auth)->assertOk();

    expect($response->json('sessions'))->toHaveCount(2)
        ->and($response->json('sessions.0'))->toMatchArray([
            'session_id' => 'new',
            'title' => 'Guarda una nota',
            'preview' => 'Hecho.',
            'message_count' => 2,
        ])
        ->and($response->json('sessions.1.session_id'))->toBe('old')
        ->and($response->json('sessions.0.updated_at'))->toBeString();
});

it('returns more history when the phone asks for it', function () {
    $thread = $this->conversations->resolve('long', $this->owner->id);
    foreach (range(1, 15) as $i) {
        $this->conversations->append($thread, $i % 2 ? 'user' : 'assistant', "mensaje {$i}");
    }

    $this->getJson('/mobile/chat/history?session_id=long', $this->auth)
        ->assertOk()
        ->assertJsonCount(10, 'history');

    $this->getJson('/mobile/chat/history?session_id=long&limit=50', $this->auth)
        ->assertOk()
        ->assertJsonCount(15, 'history')
        ->assertJsonPath('history.0.content', 'mensaje 1');

    $this->getJson('/mobile/chat/history?session_id=long&limit=500', $this->auth)->assertUnprocessable();
});

it('needs a device token to list threads', function () {
    $this->getJson('/mobile/chat/sessions')->assertUnauthorized();
});
