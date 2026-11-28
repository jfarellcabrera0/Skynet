<?php

use App\Models\LocationPoint;
use App\Models\Observation;
use App\Models\User;

beforeEach(function () {
    config(['location.owntracks.username' => 'skynet', 'location.owntracks.password' => 'secret']);
    User::factory()->create();
});

/**
 * @param  array<string, mixed>  $body
 */
function owntracks_post(array $body, ?string $password = 'secret', array $headers = [])
{
    $auth = $password === null ? [] : ['Authorization' => 'Basic '.base64_encode('skynet:'.$password)];

    return test()->postJson('/ingest/owntracks', $body, [...$auth, ...$headers]);
}

function owntracks_location(array $overrides = []): array
{
    return [
        '_type' => 'location', 'lat' => 41.387917, 'lon' => 2.169919, 'tst' => 1796000000,
        'acc' => 12, 'alt' => 40, 'vel' => 3, 'batt' => 81, 'conn' => 'w', 'SSID' => 'CasaWifi', 'tid' => 'ab',
        ...$overrides,
    ];
}

it('buffers a location fix and answers with an empty JSON array', function () {
    owntracks_post(owntracks_location(), headers: ['X-Limit-D' => 'pixel'])
        ->assertOk()
        ->assertExactJson([]);

    $point = LocationPoint::query()->sole();

    expect($point->lat)->toBe(41.387917)
        ->and($point->lon)->toBe(2.169919)
        ->and($point->recorded_at->getTimestamp())->toBe(1796000000)
        ->and($point->accuracy_m)->toBe(12)
        ->and($point->battery)->toBe(81)
        ->and($point->connection)->toBe('w')
        ->and($point->ssid)->toBe('CasaWifi')
        ->and($point->device)->toBe('pixel');
});

it('ignores a fix the phone re-sends', function () {
    owntracks_post(owntracks_location())->assertOk();
    owntracks_post(owntracks_location())->assertOk();

    expect(LocationPoint::query()->count())->toBe(1);
});

it('refuses wrong or missing credentials, and everything when no password is set', function () {
    owntracks_post(owntracks_location(), 'wrong')->assertUnauthorized();
    owntracks_post(owntracks_location(), null)->assertUnauthorized();

    config(['location.owntracks.password' => '']);
    owntracks_post(owntracks_location(), '')->assertUnauthorized();

    expect(LocationPoint::query()->count())->toBe(0);
});

it('drops invalid and imprecise fixes but still acknowledges them', function (array $overrides) {
    owntracks_post(owntracks_location($overrides))->assertOk()->assertExactJson([]);

    expect(LocationPoint::query()->count())->toBe(0);
})->with([
    [['lat' => 91]],
    [['lon' => 'x']],
    [['tst' => null]],
    [['acc' => 5000]],
]);

it('records region transitions in the life log and ignores other message types', function () {
    owntracks_post(['_type' => 'transition', 'event' => 'enter', 'desc' => 'Casa', 'tst' => 1796000100, 'lat' => 41.38, 'lon' => 2.17])->assertOk();
    owntracks_post(['_type' => 'lwt', 'tst' => 1796000200])->assertOk()->assertExactJson([]);

    $observation = Observation::query()->sole();

    expect($observation->source)->toBe('location')
        ->and($observation->kind)->toBe('region_enter')
        ->and($observation->payload['region'])->toBe('Casa')
        ->and(LocationPoint::query()->count())->toBe(0);
});
