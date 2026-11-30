<?php

use App\Models\Device;
use App\Models\DevicePairing;
use App\Models\User;
use App\Support\TerminalQr;

/**
 * device:pair shows a one-time QR code; device:list and device:revoke manage
 * the paired phones.
 */
it('starts a chat-only pairing by default', function () {
    User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    config(['mobile.public_url' => 'https://pc.tailnet.ts.net:8446']);

    $this->artisan('device:pair', ['name' => 'Pixel'])
        ->expectsOutputToContain('skynet://pair?url=https%3A%2F%2Fpc.tailnet.ts.net%3A8446%2Fmobile&code=')
        ->doesntExpectOutputToContain('MOBILE_PUBLIC_URL is empty')
        ->assertSuccessful();

    $pairing = DevicePairing::query()->sole();
    expect($pairing->name)->toBe('Pixel')
        ->and($pairing->scopes)->toBe(['chat']);
});

it('adds the lab scope with --lab and warns without a public URL', function () {
    User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    config(['mobile.public_url' => '']);

    $this->artisan('device:pair', ['name' => 'Lab phone', '--lab' => true])
        ->expectsOutputToContain('MOBILE_PUBLIC_URL is empty')
        ->assertSuccessful();

    expect(DevicePairing::query()->sole()->scopes)->toBe(['chat', 'lab']);
});

it('needs an owner to pair', function () {
    $this->artisan('device:pair')->assertFailed();
});

it('lists active devices and revokes one', function () {
    $user = User::create(['name' => 'Tester', 'email' => 'tester@example.com']);
    $device = Device::create(['user_id' => $user->id, 'name' => 'Pixel', 'token_hash' => str_repeat('a', 64), 'scopes' => ['chat']]);

    $this->artisan('device:list')->expectsOutputToContain('Pixel')->assertSuccessful();

    $this->artisan('device:revoke', ['id' => $device->id])->assertSuccessful();
    $this->artisan('device:revoke', ['id' => 999])->assertFailed();

    $this->artisan('device:list')->expectsOutputToContain('No paired devices')->assertSuccessful();
    $this->artisan('device:list', ['--all' => true])->expectsOutputToContain('Pixel')->assertSuccessful();
});

it('draws the QR code light-on-dark by default, with a quiet zone', function () {
    $dark = explode("\n", TerminalQr::render('skynet://pair?url=x&code=y'));
    $light = explode("\n", TerminalQr::render('skynet://pair?url=x&code=y', darkTerminal: false));

    // Every row has the same width, and the first rows are pure margin:
    // solid blocks on a dark terminal, blank on a light one.
    expect(array_unique(array_map('mb_strlen', $dark)))->toHaveCount(1)
        ->and($dark[0])->toMatch('/^█+$/u')
        ->and($light[0])->toMatch('/^ +$/');
});
