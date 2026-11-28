<?php

namespace App\Observations;

use LogicException;

/**
 * Raised when code tries to delete or rewrite an observation. This is a
 * programming error, not a runtime condition: fix the caller.
 */
class AppendOnlyViolation extends LogicException {}
