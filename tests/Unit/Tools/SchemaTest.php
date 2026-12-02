<?php

use App\Tools\Schema;

$event = Schema::object(['events' => Schema::list(Schema::object([
    'title' => Schema::string(),
    'start' => Schema::string(nullable: true),
    'all_day' => Schema::boolean(),
]))]);

it('accepts a value that fits', function () use ($event) {
    expect(Schema::validate(['events' => [['title' => 'Cena', 'start' => null, 'all_day' => false]]], $event))->toBe([]);
});

it('reports missing keys and wrong types with their path', function () use ($event) {
    expect(Schema::validate(['events' => [['title' => 3, 'all_day' => false]]], $event))->toBe([
        '$.events[0].start is required.',
        '$.events[0].title must be string, got integer.',
    ]);
});

it('treats an empty array as both an empty list and an empty object', function () {
    expect(Schema::validate([], Schema::object([], [])))->toBe([])
        ->and(Schema::validate([], Schema::list(Schema::string())))->toBe([]);
});

it('checks enums', function () {
    expect(Schema::validate('x', ['type' => 'string', 'enum' => ['a', 'b']]))->toBe(['$ must be one of a, b.']);
});

it('finds the schema at a dotted path, through list items', function () use ($event) {
    expect(Schema::at($event, ['events', '0', 'start']))->toBe(['type' => ['string', 'null']])
        ->and(Schema::at($event, ['events', '*', 'title']))->toBe(['type' => 'string'])
        ->and(Schema::at($event, ['events']))->toHaveKey('items')
        ->and(Schema::at($event, ['events', '0', 'nope']))->toBeNull()
        ->and(Schema::at($event, ['events', '0', 'title', 'deeper']))->toBeNull();
});

it('lets any deeper path through an object without declared properties', function () {
    expect(Schema::at(Schema::object(['ahora' => Schema::any()]), ['ahora', 'lugar']))->toBe(['type' => 'object']);
});

it('decides whether a source type can fill a target slot', function () {
    expect(Schema::accepts(Schema::number(), Schema::integer()))->toBeTrue()
        ->and(Schema::accepts(Schema::integer(), Schema::number()))->toBeFalse()
        ->and(Schema::accepts(Schema::string(), Schema::string(nullable: true)))->toBeTrue()
        ->and(Schema::accepts(Schema::string(), Schema::list(Schema::string())))->toBeFalse()
        ->and(Schema::accepts([], Schema::integer()))->toBeTrue();
});
