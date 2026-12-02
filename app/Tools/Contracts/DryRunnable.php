<?php

namespace App\Tools\Contracts;

/**
 * A tool with effects that can predict its result without causing it (e.g.
 * check a calendar for conflicts). Optional: without it, a dry run of an
 * effect tool only validates the arguments and describes the call.
 *
 * Read-only tools never need it: a dry run executes them for real.
 */
interface DryRunnable
{
    /**
     * Must not change anything. Return what execute() would return, as far
     * as it can be known, or `{error: ...}` when the call would fail.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function dryRun(array $args): array;
}
