<?php

namespace App\Observations;

use InvalidArgumentException;

/**
 * The collectors the scheduled sweep runs, keyed by name. Registered in
 * AppServiceProvider, like the ToolRegistry.
 */
class CollectorRegistry
{
    /** @var array<string, Collector> */
    private array $collectors = [];

    public function register(Collector $collector): void
    {
        $this->collectors[$collector->name()] = $collector;
    }

    /**
     * @return list<Collector>
     */
    public function all(): array
    {
        return array_values($this->collectors);
    }

    public function get(string $name): Collector
    {
        return $this->collectors[$name]
            ?? throw new InvalidArgumentException("Unknown collector [{$name}].");
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->collectors);
    }
}
