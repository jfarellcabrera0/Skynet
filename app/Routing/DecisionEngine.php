<?php

namespace App\Routing;

/**
 * Seam around the decision engine (Laya, laya-serve). It answers typed
 * questions about a JSON state: `choice` (pick one of the criteria keys,
 * with probabilities), `noul` (probability of yes) and `score`.
 *
 * The HTTP adapter uses Laravel Http, so Http::fake works; tests bind
 * Tests\Support\FakeDecisionEngine for scripted answers.
 */
interface DecisionEngine
{
    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, array<string, mixed>>  $questions
     * @return array<string, array<string, mixed>> answers keyed by question,
     *                                             e.g. ['dominio' => ['choice' => 'agenda', 'probabilities' => [...]]]
     *
     * @throws DecisionEngineException when the engine is unreachable or answers garbage
     */
    public function decide(array $state, array $questions): array;
}
