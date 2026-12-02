<?php

use App\Events\NotificationCreated;
use App\Models\LocationPoint;
use App\Models\Notification;
use App\Models\Place;
use App\Models\Trip;
use App\Models\User;
use App\Models\Visit;
use App\Observations\ObservationData;
use App\Observations\ObservationStore;
use App\Tools\ToolRegistry;
use App\Transit\LeaveAlerts;
use App\Transit\NullTripPlanner;
use App\Transit\OtpTripPlanner;
use App\Transit\TravelEstimator;
use App\Transit\TripPlanner;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['app.assistant_timezone' => 'Europe/Madrid', 'transit.leave_buffer_minutes' => 5, 'transit.alert_advance_minutes' => 5]);
    CarbonImmutable::setTestNow('2026-12-01T08:00:00+01:00');
    $this->user = User::factory()->create();

    $place = fn (string $name, float $lat): Place => Place::create([
        'user_id' => $this->user->id, 'lat' => $lat, 'lon' => 2.17, 'radius_m' => 120, 'name' => $name, 'name_source' => 'owner',
        'first_seen_at' => now(), 'last_seen_at' => now(), 'visit_count' => 3, 'total_seconds' => 1,
    ]);
    $this->home = $place('Casa', 41.3800);
    $this->office = $place('Oficina', 41.4000);

    // Three past commutes home → office: 28, 32 and 35 minutes, around 8-9 am.
    foreach ([[28, '2026-11-24'], [32, '2026-11-25'], [35, '2026-11-26']] as $i => [$minutes, $day]) {
        $left = CarbonImmutable::parse("{$day} 08:20", 'Europe/Madrid')->utc();
        $a = Visit::create(['user_id' => $this->user->id, 'place_id' => $this->home->id, 'arrived_at' => $left->subHours(9), 'departed_at' => $left, 'duration_seconds' => 1, 'point_count' => 2]);
        $b = Visit::create(['user_id' => $this->user->id, 'place_id' => $this->office->id, 'arrived_at' => $left->addMinutes($minutes), 'departed_at' => $left->addHours(8), 'duration_seconds' => 1, 'point_count' => 2]);
        Trip::create(['user_id' => $this->user->id, 'from_visit_id' => $a->id, 'to_visit_id' => $b->id, 'from_place_id' => $this->home->id,
            'to_place_id' => $this->office->id, 'departed_at' => $left, 'arrived_at' => $left->addMinutes($minutes), 'duration_seconds' => $minutes * 60, 'distance_m' => 2200]);
    }

    // The phone is at home right now.
    LocationPoint::create(['user_id' => $this->user->id, 'recorded_at' => now()->subMinutes(3)->utc(), 'lat' => 41.3801, 'lon' => 2.1701]);
});

function leave_test_event(User $user, string $start, string $location = 'Oficina'): void
{
    app(ObservationStore::class)->record($user, new ObservationData('calendar', 'event', 'gcal:meet',
        CarbonImmutable::parse($start, 'Europe/Madrid'),
        ['title' => 'Reunión de equipo', 'start' => $start, 'all_day' => false, 'location' => $location]));
}

it('estimates from the median of the owner\'s own trips first', function () {
    $estimate = app(TravelEstimator::class)->estimate($this->user, 41.3801, 2.1701, 41.4001, 2.1701, CarbonImmutable::parse('2026-12-01 09:00', 'Europe/Madrid'));

    expect($estimate['source'])->toBe('learned')
        ->and($estimate['minutes'])->toBe(32)
        ->and($estimate['detail'])->toContain('3 trayectos');
});

it('falls back to OpenTripPlanner, then to a rough distance estimate', function () {
    config(['transit.otp.base_url' => 'http://otp.test']);
    expect(app(TripPlanner::class))->toBeInstanceOf(OtpTripPlanner::class);

    $start = CarbonImmutable::parse('2026-12-01 08:20', 'Europe/Madrid');
    Http::fake(['otp.test/*' => Http::response(['data' => ['plan' => ['itineraries' => [[
        'startTime' => $start->getTimestampMs(),
        'endTime' => $start->addMinutes(37)->getTimestampMs(),
        'legs' => [
            ['mode' => 'WALK', 'startTime' => $start->getTimestampMs(), 'endTime' => $start->addMinutes(6)->getTimestampMs()],
            ['mode' => 'SUBWAY', 'route' => ['shortName' => 'L3'], 'from' => ['name' => 'Drassanes']],
        ],
    ]]]]])]);

    // No learned trips from this spot: the planner answers.
    $planned = app(TravelEstimator::class)->estimate($this->user, 41.39, 2.20, 41.4001, 2.1701, CarbonImmutable::parse('2026-12-01 09:00', 'Europe/Madrid'));

    expect($planned['source'])->toBe('planner')
        ->and($planned['minutes'])->toBe(37)
        ->and($planned['detail'])->toBe('a pie 6 min → L3 desde Drassanes');

    config(['transit.otp.base_url' => '']);
    expect(app(TripPlanner::class))->toBeInstanceOf(NullTripPlanner::class);

    $rough = app(TravelEstimator::class)->estimate($this->user, 41.39, 2.20, 41.4001, 2.1701, null);

    expect($rough['source'])->toBe('rough')->and($rough['minutes'])->toBeGreaterThan(10);
});

it('answers planificar_ruta with a named place and a departure time', function () {
    $result = app(ToolRegistry::class)->get('planificar_ruta')->execute(['destino' => 'la oficina', 'llegar_a' => '2026-12-01T09:00']);

    expect($result)->toMatchArray([
        'origen' => 'Casa',
        'destino' => 'Oficina',
        'minutos' => 32,
        'fuente' => 'tus trayectos anteriores',
        'salir_a' => '2026-12-01 08:23',
    ]);

    expect(app(ToolRegistry::class)->get('planificar_ruta')->execute(['destino' => 'Narnia'])['error'])->toBe('destino_desconocido');
});

it('pushes "time to leave" once, just before it\'s time', function () {
    Event::fake([NotificationCreated::class]);
    leave_test_event($this->user, '2026-12-01T09:00:00+01:00');

    // Leave at 08:23 (32 min + 5 min margin); alert from 08:18.
    expect(app(LeaveAlerts::class)->run($this->user)['sent'])->toBe(0);

    CarbonImmutable::setTestNow('2026-12-01T08:19:00+01:00');
    LocationPoint::create(['user_id' => $this->user->id, 'recorded_at' => now()->utc(), 'lat' => 41.3801, 'lon' => 2.1701]);

    expect(app(LeaveAlerts::class)->run($this->user)['sent'])->toBe(1)
        ->and(app(LeaveAlerts::class)->run($this->user)['sent'])->toBe(0);

    $notification = Notification::query()->where('type', 'leave_alert')->sole();

    expect($notification->payload['body'])->toBe('Sal a las 08:23 para llegar a las 09:00 a Oficina. Unos 32 min (según tus trayectos anteriores).');
    Event::assertDispatched(NotificationCreated::class);
});

it('skips events without a known place, or when already there', function () {
    Event::fake([NotificationCreated::class]);
    leave_test_event($this->user, '2026-12-01T08:30:00+01:00', 'Casa');

    expect(app(LeaveAlerts::class)->run($this->user)['sent'])->toBe(0);

    leave_test_event($this->user, '2026-12-01T08:30:00+01:00', 'Algún sitio desconocido');

    expect(app(LeaveAlerts::class)->run($this->user)['sent'])->toBe(0);
});
