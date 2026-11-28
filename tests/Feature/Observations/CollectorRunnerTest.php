<?php

use App\Models\CollectorCursor;
use App\Models\Observation;
use App\Models\User;
use App\Observations\Collector;
use App\Observations\CollectorBatch;
use App\Observations\CollectorRunner;
use App\Observations\ObservationData;
use Carbon\CarbonImmutable;

/**
 * CollectorRunner: cursor bookkeeping and failure isolation.
 */
function inline_collector(Closure $collect, string $name = 'test'): Collector
{
    return new class($collect, $name) implements Collector
    {
        /** @var list<string|null> */
        public array $cursorsSeen = [];

        public function __construct(private Closure $collect, private string $collectorName) {}

        public function name(): string
        {
            return $this->collectorName;
        }

        public function collect(User $user, ?string $cursor): CollectorBatch
        {
            $this->cursorsSeen[] = $cursor;

            return ($this->collect)($cursor);
        }
    };
}

function runner_point(string $subject): ObservationData
{
    return new ObservationData('test', 'thing', $subject, CarbonImmutable::parse('2026-11-27T10:00:00Z'), ['s' => $subject]);
}

it('records the batch, counts new vs unchanged and resumes from the saved cursor', function () {
    $user = User::factory()->create();
    $collector = inline_collector(fn (?string $cursor): CollectorBatch => new CollectorBatch(
        [runner_point('a'), runner_point('b')],
        cursor: 'after-b',
    ));
    $runner = app(CollectorRunner::class);

    $first = $runner->run($collector, $user);
    $second = $runner->run($collector, $user);

    expect([$first->created, $first->unchanged, $first->error])->toBe([2, 0, null])
        ->and([$second->created, $second->unchanged])->toBe([0, 2])
        ->and($collector->cursorsSeen)->toBe([null, 'after-b'])
        ->and(Observation::count())->toBe(2)
        ->and(CollectorCursor::query()->where('collector', 'test')->value('cursor'))->toBe('after-b');
});

it('stores a failure on the cursor row without throwing or advancing the cursor', function () {
    $user = User::factory()->create();
    CollectorCursor::create(['collector' => 'broken', 'cursor' => 'kept']);
    $collector = inline_collector(fn (): never => throw new RuntimeException('google down'), 'broken');

    $report = app(CollectorRunner::class)->run($collector, $user);

    $cursor = CollectorCursor::query()->where('collector', 'broken')->firstOrFail();

    expect($report->error)->toContain('google down')
        ->and($cursor->cursor)->toBe('kept')
        ->and($cursor->last_error)->toContain('RuntimeException: google down')
        ->and($cursor->last_success_at)->toBeNull();
});

it('clears the last error after a successful run', function () {
    $user = User::factory()->create();
    CollectorCursor::create(['collector' => 'test', 'last_error' => 'old failure']);

    app(CollectorRunner::class)->run(inline_collector(fn (): CollectorBatch => new CollectorBatch([])), $user);

    expect(CollectorCursor::query()->where('collector', 'test')->firstOrFail()->last_error)->toBeNull();
});
