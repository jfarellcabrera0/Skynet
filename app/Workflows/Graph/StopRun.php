<?php

namespace App\Workflows\Graph;

/**
 * Ends a run early: a stop step (on purpose), or a step that is waiting
 * for the user's approval ($waiting).
 */
final class StopRun extends \RuntimeException
{
    public function __construct(public readonly bool $waiting = false)
    {
        parent::__construct($waiting ? 'waiting for approval' : 'stopped');
    }
}
