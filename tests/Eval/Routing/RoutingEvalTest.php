<?php

use App\Routing\DecisionEngine;
use App\Routing\RoutingContext;
use App\Routing\ToolRouter;

/**
 * Routing gate against live Laya (docs/tool-routing.md).
 *
 * HARDWARE-GATED: skipped unless LAYA_EVAL=1 and the decision service
 * answers at DECISION_URL. Runs only Laya; message splitting (which needs
 * the brain) is off here.
 *
 * Each case scores as:
 *   exact  – the expected leaf was chosen, with at most one other leaf
 *   wide   – the router was unsure and widened (to the domain or to every
 *            tool); the brain still gets the tool
 *   WRONG  – a route that leaves out the expected tool; the brain must call
 *            mas_herramientas to recover
 *
 * WRONG is the expensive outcome (the brain can't do what was asked), so the
 * gate caps it hard and only asks for a majority of exact routes.
 */
const ROUTING_EVAL_MAX_WRONG = 2;

const ROUTING_EVAL_MIN_EXACT = 0.7;

beforeEach(function () {
    if (! (bool) env('LAYA_EVAL', false)) {
        $this->markTestSkipped('Set LAYA_EVAL=1 (and DECISION_URL) to run the live routing eval.');
    }

    config(['routing.enabled' => true, 'routing.decompose.enabled' => false]);

    try {
        app(DecisionEngine::class)->decide(['mensaje' => 'hola'], ['x' => ['type' => 'noul', 'instructions' => '¿Saluda `mensaje`?']]);
    } catch (Throwable $e) {
        $this->markTestSkipped('Decision service unreachable at '.config('routing.decision.base_url').': '.$e->getMessage());
    }
});

it('routes the eval cases within the gate', function () {
    $router = app(ToolRouter::class);
    $rows = [];
    $exact = $wrong = 0;
    $cases = require __DIR__.'/cases.php';

    foreach ($cases as $case) {
        [$message, $expected] = $case;
        $previous = $case[2] ?? null;
        $context = $previous === null
            ? new RoutingContext
            : new RoutingContext(previousUser: $previous[0], previousAssistant: $previous[1], previousLeaves: $previous[2]);

        $route = $router->route($message, $context);

        if ($expected === 'ninguna') {
            $outcome = $route->tools === [] ? 'exact' : ($route->leaves === [] ? 'wide' : 'WRONG');
        } elseif (in_array($expected, $route->leaves, true)) {
            $outcome = count($route->leaves) <= 2 ? 'exact' : 'wide';
        } elseif ($route->leaves === [] && $route->reason !== 'none') {
            $outcome = 'wide';
        } else {
            $outcome = 'WRONG';
        }

        $exact += $outcome === 'exact';
        $wrong += $outcome === 'WRONG';
        $rows[] = sprintf('%-6s %-22s %-28s %s (%d call, %.0f ms)', $outcome, $expected, implode(',', $route->leaves) ?: $route->reason, mb_substr($message, 0, 40), $route->decisionCalls, $route->decisionMs);
    }

    fwrite(STDERR, "\n".implode("\n", $rows)."\n".sprintf('exact %d/%d, WRONG %d', $exact, count($cases), $wrong)."\n");

    expect($wrong)->toBeLessThanOrEqual(ROUTING_EVAL_MAX_WRONG)
        ->and($exact / count($cases))->toBeGreaterThanOrEqual(ROUTING_EVAL_MIN_EXACT);
});
