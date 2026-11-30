<?php

namespace App\Routing;

/**
 * The decision engine is unreachable or returned something unusable. The
 * router catches it and offers every tool, so a turn never fails on routing.
 */
final class DecisionEngineException extends \RuntimeException {}
