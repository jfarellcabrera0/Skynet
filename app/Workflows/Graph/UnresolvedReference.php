<?php

namespace App\Workflows\Graph;

/**
 * A reference that can't be resolved at run time (a step that didn't run,
 * a field the result doesn't have, an index past the end of a list).
 */
final class UnresolvedReference extends \RuntimeException {}
