<?php

use App\Services\Push\NtfyPushChannel;
use App\Services\Push\PushDeliveryException;
use App\Services\Push\PushMessage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'push.ntfy.base_url' => 'http://ntfy.test/',
        'push.ntfy.topic' => 'skynet',
        'push.ntfy.token' => '',
        'push.ntfy.click_url' => '',
    ]);
});

it('publishes the message as JSON to the server root with the topic in the body', function () {
    Http::fake(['ntfy.test/*' => Http::response(['id' => 'abc'])]);

    (new NtfyPushChannel)->send(new PushMessage('Reunión', 'Empieza a las 10:00', PushMessage::PRIORITY_HIGH, ['calendar']));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === 'http://ntfy.test/'
        && $request->data() === [
            'topic' => 'skynet',
            'title' => 'Reunión',
            'message' => 'Empieza a las 10:00',
            'priority' => 4,
            'tags' => ['calendar'],
        ]
        && ! $request->hasHeader('Authorization'));
});

it('sends the token as a Bearer header and the configured click URL', function () {
    config(['push.ntfy.token' => 'tk_secret', 'push.ntfy.click_url' => 'http://skynet.test/chat']);
    Http::fake(['ntfy.test/*' => Http::response(['id' => 'abc'])]);

    (new NtfyPushChannel)->send(new PushMessage('Skynet', 'Hola'));

    Http::assertSent(fn (Request $request): bool => $request->header('Authorization') === ['Bearer tk_secret']
        && $request['click'] === 'http://skynet.test/chat'
        && ! isset($request['tags']));
});

it('caps the title and body and clamps the priority', function () {
    config(['push.title_char_cap' => 10, 'push.body_char_cap' => 20]);
    Http::fake(['ntfy.test/*' => Http::response(['id' => 'abc'])]);

    (new NtfyPushChannel)->send(new PushMessage(str_repeat('t', 50), str_repeat('b', 50), 9));

    Http::assertSent(fn (Request $request): bool => mb_strlen($request['title']) <= 13
        && mb_strlen($request['message']) <= 23
        && $request['priority'] === 5);
});

it('throws a delivery exception when ntfy refuses the message', function () {
    Http::fake(['ntfy.test/*' => Http::response(['error' => 'forbidden'], 403)]);

    (new NtfyPushChannel)->send(new PushMessage('Skynet', 'Hola'));
})->throws(PushDeliveryException::class, 'HTTP 403');

it('throws a delivery exception when ntfy is unreachable', function () {
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    (new NtfyPushChannel)->send(new PushMessage('Skynet', 'Hola'));
})->throws(PushDeliveryException::class, 'ntfy unreachable');
