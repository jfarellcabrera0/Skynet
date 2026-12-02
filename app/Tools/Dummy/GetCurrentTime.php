<?php

namespace App\Tools\Dummy;

use App\Tools\Contracts\DescribesCall;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Tools\Schema;

class GetCurrentTime implements DescribesCall, DescribesOutput, Routable, Tool
{
    public function name(): string
    {
        return 'get_current_time';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['dev.hora'];
    }

    public function outputSchema(): array
    {
        return Schema::object(['iso_datetime' => Schema::string()]);
    }

    public function describe(array $args): string
    {
        return 'Ver la hora actual';
    }

    public function description(): string
    {
        return 'Returns the current server date and time in ISO-8601 format. Use when the user asks for the current time or date.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass,
        ];
    }

    public function execute(array $args): array
    {
        return [
            'iso_datetime' => now()->toIso8601String(),
        ];
    }
}
