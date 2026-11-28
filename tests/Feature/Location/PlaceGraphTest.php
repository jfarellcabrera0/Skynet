<?php

use App\Location\LocationProcessor;
use App\Models\LocationPoint;
use App\Models\Place;
use App\Models\Trip;
use App\Models\User;
use App\Models\Visit;
use App\Observations\AppendOnlyViolation;
use App\Services\Geocoding\NominatimReverseGeocoder;
use App\Services\Geocoding\NullReverseGeocoder;
use App\Services\Geocoding\ReverseGeocoder;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

const HOME = [41.3870, 2.1700];
const OFFICE = [41.4030, 2.1900];

beforeEach(function () {
    config(['app.assistant_timezone' => 'Europe/Madrid']);
    CarbonImmutable::setTestNow('2026-12-01T19:00:00+01:00');
    $this->user = User::factory()->create();
});

/**
 * Fixes every 2 minutes at one spot (with ~10 m of jitter), or moving in a
 * straight line between two spots.
 */
function fixes(User $user, string $from, string $to, array $a, ?array $b = null, ?string $ssid = null): void
{
    $start = CarbonImmutable::parse($from, 'Europe/Madrid');
    $end = CarbonImmutable::parse($to, 'Europe/Madrid');
    $steps = max(1, intdiv($end->getTimestamp() - $start->getTimestamp(), 120));

    for ($i = 0; $i <= $steps; $i++) {
        $f = $i / $steps;
        $lat = $b === null ? $a[0] + (($i % 3) - 1) * 0.00008 : $a[0] + ($b[0] - $a[0]) * $f;
        $lon = $b === null ? $a[1] : $a[1] + ($b[1] - $a[1]) * $f;

        LocationPoint::create([
            'user_id' => $user->id,
            'recorded_at' => $start->addSeconds($i * 120)->utc(),
            'lat' => $lat,
            'lon' => $lon,
            'accuracy_m' => 15,
            'ssid' => $ssid,
        ]);
    }
}

function a_day(User $user): void
{
    fixes($user, '2026-12-01 08:00', '2026-12-01 08:40', HOME, ssid: 'CasaWifi');
    fixes($user, '2026-12-01 08:42', '2026-12-01 09:08', HOME, OFFICE);
    fixes($user, '2026-12-01 09:10', '2026-12-01 13:00', OFFICE, ssid: 'Oficina');
    fixes($user, '2026-12-01 13:02', '2026-12-01 13:30', OFFICE, HOME);
    // Back home and still there: an open stay, kept for the next run.
    fixes($user, '2026-12-01 13:32', '2026-12-01 18:58', HOME, ssid: 'CasaWifi');
}

it('turns closed stays into visits, places and a trip, and wipes the used fixes', function () {
    a_day($this->user);
    $total = LocationPoint::query()->count();

    $result = app(LocationProcessor::class)->process($this->user);

    expect($result['visits'])->toBe(2)
        ->and($result['trips'])->toBe(1)
        ->and($result['places'])->toBe(2)
        ->and($result['wiped'] + $result['kept'])->toBe($total)
        ->and(LocationPoint::query()->count())->toBe($result['kept']);

    $trip = Trip::query()->sole();

    expect($trip->duration_seconds)->toBeGreaterThanOrEqual(26 * 60)
        ->and($trip->duration_seconds)->toBeLessThanOrEqual(32 * 60)
        ->and($trip->distance_m)->toBeGreaterThan(2000)
        ->and(Place::query()->find($trip->to_place_id)->ssid)->toBe('Oficina');

    // The open stay at home is all that's left; the oldest kept fix is after 13:30.
    expect(LocationPoint::query()->min('recorded_at'))->toBeGreaterThanOrEqual(CarbonImmutable::parse('2026-12-01 13:30', 'Europe/Madrid')->utc()->toDateTimeString());
});

it('closes the stay at home on the next run, as another visit to the same place', function () {
    a_day($this->user);
    app(LocationProcessor::class)->process($this->user);

    fixes($this->user, '2026-12-01 19:00', '2026-12-01 19:20', HOME, OFFICE);
    CarbonImmutable::setTestNow('2026-12-01T19:30:00+01:00');
    $again = app(LocationProcessor::class)->process($this->user);

    $home = Place::query()->where('ssid', 'CasaWifi')->sole();

    expect($again['visits'])->toBe(1)
        ->and($again['places'])->toBe(0)
        ->and($again['trips'])->toBe(1)
        ->and($home->visit_count)->toBe(2)
        ->and(Trip::query()->count())->toBe(2);

    // Running again changes nothing.
    expect(app(LocationProcessor::class)->process($this->user)['visits'])->toBe(0);
});

it('keeps visits and trips append-only', function () {
    a_day($this->user);
    app(LocationProcessor::class)->process($this->user);

    expect(fn () => Visit::query()->first()->delete())->toThrow(AppendOnlyViolation::class)
        ->and(fn () => Trip::query()->first()->update(['mode' => 'x']))->toThrow(AppendOnlyViolation::class);
});

it('names new places with the local geocoder and survives its failures', function () {
    config(['location.nominatim.base_url' => 'http://nominatim.test']);
    Http::fake(['nominatim.test/*' => Http::sequence()
        ->push(['name' => '', 'type' => 'house', 'display_name' => 'Carrer de Mallorca 1, Barcelona', 'address' => ['road' => 'Carrer de Mallorca', 'house_number' => '1']])
        ->push([], 500)]);

    expect(app(ReverseGeocoder::class))->toBeInstanceOf(NominatimReverseGeocoder::class);

    a_day($this->user);
    app(LocationProcessor::class)->process($this->user);

    $names = Place::query()->orderBy('id')->pluck('name')->all();

    expect($names)->toBe(['Carrer de Mallorca 1', null]);

    Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'http://nominatim.test/reverse')
        && $request['format'] === 'jsonv2');
});

it('uses no geocoder by default', function () {
    expect(app(ReverseGeocoder::class))->toBeInstanceOf(NullReverseGeocoder::class);
});

it('answers donde_estuve with visits, trips and where the phone is now', function () {
    a_day($this->user);
    app(LocationProcessor::class)->process($this->user);

    $result = app(ToolRegistry::class)->get('donde_estuve')->execute(['desde' => '2026-12-01']);

    expect($result['visitas'])->toHaveCount(2)
        ->and($result['visitas'][0]['llegada'])->toBe('2026-12-01 08:00')
        ->and($result['visitas'][1]['minutos'])->toBeGreaterThanOrEqual(225)
        ->and($result['trayectos'])->toHaveCount(1)
        ->and($result['ahora']['lugar_id'])->toBe($result['visitas'][0]['lugar_id']);

    $empty = app(ToolRegistry::class)->get('donde_estuve')->execute(['desde' => '2026-11-01', 'hasta' => '2026-11-02']);

    expect($empty['nota'])->toBe('No hay datos de ubicación para esas fechas.');
});

it('rejects a malformed date', function () {
    app(ToolRegistry::class)->get('donde_estuve')->execute(['desde' => 'el martes']);
})->throws(InvalidArgumentException::class);

it('names the current place with nombrar_lugar, or a given one', function () {
    a_day($this->user);
    app(LocationProcessor::class)->process($this->user);

    $here = app(ToolRegistry::class)->get('nombrar_lugar')->execute(['nombre' => 'Casa']);
    $office = Place::query()->where('ssid', 'Oficina')->sole();
    app(ToolRegistry::class)->get('nombrar_lugar')->execute(['nombre' => 'Oficina', 'lugar_id' => $office->id]);

    expect($here['status'])->toBe('saved')
        ->and(Place::query()->find($here['lugar_id'])->ssid)->toBe('CasaWifi')
        ->and($office->fresh()->name)->toBe('Oficina')
        ->and($office->fresh()->name_source)->toBe('owner')
        ->and(app(ToolRegistry::class)->get('nombrar_lugar')->execute(['nombre' => 'X', 'lugar_id' => 999]))->toBe(['error' => 'lugar_no_encontrado']);
});
