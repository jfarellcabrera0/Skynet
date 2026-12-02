<?php

namespace App\Workflows\Graph;

/**
 * Thrown by a stop step to end a run on purpose.
 */
final class StopRun extends \RuntimeException {}
