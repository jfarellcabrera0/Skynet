<?php

namespace App\Tools\Dummy;

use App\Tools\Contracts\DescribesCall;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Tools\Schema;

class CalculateSum implements DescribesCall, DescribesOutput, HasExampleArguments, Routable, Tool
{
    public function name(): string
    {
        return 'calculate_sum';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['dev.suma'];
    }

    public function outputSchema(): array
    {
        return Schema::object(['a' => Schema::number(), 'b' => Schema::number(), 'sum' => Schema::number()]);
    }

    public function describe(array $args): string
    {
        return 'Sumar '.(is_scalar($args['a'] ?? null) ? $args['a'] : '?').' + '.(is_scalar($args['b'] ?? null) ? $args['b'] : '?');
    }

    public function description(): string
    {
        return 'Adds two numbers and returns the sum. Use for any arithmetic addition request.';
    }

    public function exampleArguments(): array
    {
        return ['a' => 1234, 'b' => 5678];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'a' => ['type' => 'number'],
                'b' => ['type' => 'number'],
            ],
            'required' => ['a', 'b'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{a: float, b: float, sum: float}
     */
    public function execute(array $args): array
    {
        if (! isset($args['a'], $args['b']) || ! is_numeric($args['a']) || ! is_numeric($args['b'])) {
            throw new \InvalidArgumentException('calculate_sum requires numeric arguments a and b.');
        }

        $a = (float) $args['a'];
        $b = (float) $args['b'];

        return [
            'a' => $a,
            'b' => $b,
            'sum' => $a + $b,
        ];
    }
}
