<?php

use App\Workflows\Graph\DateExpression;
use Carbon\CarbonImmutable;

$now = CarbonImmutable::parse('2026-11-30 10:15:00', 'Europe/Madrid'); // a Monday

it('computes days, times, offsets and formats', function (string $expression, string $expected) use ($now) {
    expect(DateExpression::evaluate($expression, $now))->toBe($expected);
})->with([
    ['today', '2026-11-30'],
    ['today+1', '2026-12-01'],
    ['today-7', '2026-11-23'],
    ['today+1 18:00', '2026-12-01T18:00'],
    ['today 09:30:15|Y-m-d\TH:i:s', '2026-11-30T09:30:15'],
    ['now+2h', '2026-11-30T12:15'],
    ['now-30m|H:i', '09:45'],
    ['viernes', '2026-12-04'],
    ['lunes', '2026-11-30'],
    ['sábado 21:00', '2026-12-05T21:00'],
    ['friday+7', '2026-12-11'],
    ['today|Y-m-d\TH:i:sP', '2026-11-30T00:00:00+01:00'],
]);

it('rejects malformed expressions', function (string $expression) {
    expect(DateExpression::isValid($expression))->toBeFalse();
})->with(['tomorrow', 'today+2h', 'now 18:00', 'today 25:00', '']);

it('turns a nearby literal into a relative expression, keeping its format', function (string $literal, ?string $expected) use ($now) {
    expect(DateExpression::fromLiteral($literal, $now))->toBe($expected);
})->with([
    ['2026-12-01', 'today+1'],
    ['2026-11-30', 'today'],
    ['2026-11-28', 'today-2'],
    ['2026-12-05T21:00', 'today+5 21:00'],
    ['2026-12-05T21:00:00', 'today+5 21:00:00|Y-m-d\TH:i:s'],
    ['2026-12-01T00:00:00+01:00', 'today+1 00:00:00|Y-m-d\TH:i:sP'],
    ['2027-06-01', null],
    ['Girona', null],
    ['2026-13-45', null],
]);
