<?php

namespace App\Tools\Contracts;

/**
 * The JSON Schema of what execute() returns on success (build it with
 * App\Tools\Schema). Failures are always `{error: string, ...}` and are not
 * part of it.
 *
 * Workflows use it to wire one step's output into a later step's argument
 * ("the id of the first email found") and to check that wiring without
 * running anything. ToolContractsTest checks real outputs against it.
 */
interface DescribesOutput
{
    /** @return array<string, mixed> */
    public function outputSchema(): array;
}
