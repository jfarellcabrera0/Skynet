<?php

use App\Models\Observation;
use App\Models\User;
use App\Observations\AppendOnlyViolation;
use App\Observations\ObservationData;
use App\Observations\ObservationStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;

/**
 * Life-log store: versioning, dedupe and the append-only guarantee at both
 * the model and the database (trigger) level.
 */
function obs_data(array $payload = ['title' => 'Boda'], string $subject = 'gcal:1', string $at = '2026-12-20T12:00:00+01:00'): ObservationData
{
    return new ObservationData('calendar', 'event', $subject, CarbonImmutable::parse($at), $payload);
}

function obs_store(): ObservationStore
{
    return app(ObservationStore::class);
}

it('records a new subject once and ignores identical repeats', function () {
    $user = User::factory()->create();

    $first = obs_store()->record($user, obs_data());
    $again = obs_store()->record($user, obs_data());

    expect($first->created)->toBeTrue()
        ->and($again->created)->toBeFalse()
        ->and($again->observation->id)->toBe($first->observation->id)
        ->and(Observation::count())->toBe(1);
});

it('treats payload key order as the same content', function () {
    $user = User::factory()->create();

    obs_store()->record($user, obs_data(['title' => 'Boda', 'location' => ['city' => 'Girona', 'venue' => 'Mas']]));
    $reordered = obs_store()->record($user, obs_data(['location' => ['venue' => 'Mas', 'city' => 'Girona'], 'title' => 'Boda']));

    expect($reordered->created)->toBeFalse()->and(Observation::count())->toBe(1);
});

it('stores a changed subject as a new version that supersedes the previous one', function () {
    $user = User::factory()->create();

    $v1 = obs_store()->record($user, obs_data())->observation;
    $v2 = obs_store()->record($user, obs_data(at: '2026-12-21T12:00:00+01:00'))->observation;

    expect($v2->id)->not->toBe($v1->id)
        ->and($v2->supersedes_id)->toBe($v1->id)
        ->and(obs_store()->current($user, 'calendar', 'gcal:1')?->id)->toBe($v2->id)
        ->and(Observation::count())->toBe(2);
});

it('keeps every version when a subject returns to an earlier state', function () {
    $user = User::factory()->create();

    obs_store()->record($user, obs_data(['title' => 'A']));
    obs_store()->record($user, obs_data(['title' => 'B']));
    $back = obs_store()->record($user, obs_data(['title' => 'A']));

    expect($back->created)->toBeTrue()
        ->and($back->observation->payload)->toBe(['title' => 'A'])
        ->and(Observation::count())->toBe(3);
});

it('stores occurred_at in UTC', function () {
    $user = User::factory()->create();

    $stored = obs_store()->record($user, obs_data(at: '2026-12-20T12:00:00+01:00'))->observation->fresh();

    expect($stored?->occurred_at->utc()->format(DATE_ATOM))->toBe('2026-12-20T11:00:00+00:00');
});

it('refuses to delete an observation through the model', function () {
    $user = User::factory()->create();
    $stored = obs_store()->record($user, obs_data())->observation;

    expect(fn () => $stored->delete())->toThrow(AppendOnlyViolation::class)
        ->and(Observation::count())->toBe(1);
});

it('refuses to delete observations through the query builder (database trigger)', function () {
    $user = User::factory()->create();
    obs_store()->record($user, obs_data());

    expect(fn () => Observation::query()->delete())->toThrow(QueryException::class, 'append-only')
        ->and(Observation::count())->toBe(1);
});

it('refuses to rewrite an observation through the model', function () {
    $user = User::factory()->create();
    $stored = obs_store()->record($user, obs_data())->observation;

    $stored->payload = ['title' => 'Edited'];

    expect(fn () => $stored->save())->toThrow(AppendOnlyViolation::class);
});

it('refuses to rewrite observations through the query builder (database trigger)', function () {
    $user = User::factory()->create();
    obs_store()->record($user, obs_data());

    expect(fn () => Observation::query()->update(['payload' => json_encode(['title' => 'Edited'])]))
        ->toThrow(QueryException::class, 'append-only')
        ->and(Observation::query()->first()?->payload)->toBe(['title' => 'Boda']);
});

it('allows one retraction and makes it final', function () {
    $user = User::factory()->create();
    $stored = obs_store()->record($user, obs_data())->observation;

    obs_store()->retract($stored, 'Wrong calendar');

    expect($stored->fresh()?->retracted_at)->not->toBeNull()
        ->and($stored->fresh()?->retraction_reason)->toBe('Wrong calendar')
        ->and(fn () => obs_store()->retract($stored, 'Again'))->toThrow(AppendOnlyViolation::class)
        ->and(fn () => Observation::query()->update(['retraction_reason' => 'Again']))
        ->toThrow(QueryException::class, 'final');
});

it('keeps observations when someone tries to delete their user', function () {
    $user = User::factory()->create();
    obs_store()->record($user, obs_data());

    expect(fn () => $user->delete())->toThrow(QueryException::class)
        ->and(Observation::count())->toBe(1);
});
