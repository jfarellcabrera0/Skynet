<?php

namespace App\Tools\Contracts;

/**
 * A tool that offers sample arguments for the model lab's Tools tab, which
 * pre-fills its form with them. They are listed by GET /tools only and are
 * never sent to the model, so they cost no prompt tokens.
 *
 * Keep them realistic and harmless: dates relative to today, and obvious
 * "prueba" values for tools that write something.
 */
interface HasExampleArguments
{
    /** @return array<string, mixed> arguments that pass the tool's own schema */
    public function exampleArguments(): array;
}
