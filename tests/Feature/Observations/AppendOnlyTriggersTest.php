<?php

use App\Models\Place;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->place = Place::create([
        'user_id' => $this->user->id, 'lat' => 41.38, 'lon' => 2.17, 'radius_m' => 120,
        'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);
    $this->visit = Visit::create([
        'user_id' => $this->user->id, 'place_id' => $this->place->id, 'arrived_at' => now()->subHour(),
        'departed_at' => now(), 'duration_seconds' => 3600, 'point_count' => 30,
    ]);
});

it('refuses raw deletes and updates of append-only memory, past the model guards', function () {
    expect(fn () => DB::table('visits')->delete())->toThrow(QueryException::class)
        ->and(fn () => DB::table('visits')->update(['duration_seconds' => 1]))->toThrow(QueryException::class)
        ->and(fn () => DB::table('places')->delete())->toThrow(QueryException::class)
        ->and(Visit::query()->count())->toBe(1);
});

it('still lets status-carrying rows change and working data be cleared', function () {
    DB::table('places')->where('id', $this->place->id)->update(['name' => 'Casa']);
    DB::table('location_points')->delete();

    expect(Place::query()->find($this->place->id)->name)->toBe('Casa');
});
