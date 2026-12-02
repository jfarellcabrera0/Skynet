<?php

namespace Tests\Support;

use App\Routing\DecisionEngine;
use App\Routing\DecisionEngineException;

/**
 * Scripted Laya. Answers each asked question from a map keyed by question
 * name ('dominio', 'modifica', 'hoja', 'dominio_1', ...); questions missing
 * from the map get no answer, like an unsure engine. Records every call.
 */
final class FakeDecisionEngine implements DecisionEngine
{
    /** @var list<array{state: array<string, mixed>, questions: array<string, array<string, mixed>>}> */
    public array $calls = [];

    /**
     * @param  array<string, array<string, mixed>>  $answers
     */
    public function __construct(private readonly array $answers = [], private readonly bool $down = false) {}

    public static function down(): self
    {
        return new self([], true);
    }

    public function decide(array $state, array $questions): array
    {
        $this->calls[] = ['state' => $state, 'questions' => $questions];

        if ($this->down) {
            throw new DecisionEngineException('fake: unreachable');
        }

        return array_intersect_key($this->answers, $questions);
    }

    /**
     * A confident choice.
     *
     * @return array{type: string, choice: string, probabilities: array<string, float>}
     */
    public static function choice(string $choice, float $p = 0.95): array
    {
        return ['type' => 'choice', 'choice' => $choice, 'probabilities' => [$choice => $p, 'otra' => round(1 - $p, 4)]];
    }

    /**
     * @return array{type: string, noul: float}
     */
    public static function noul(float $p): array
    {
        return ['type' => 'noul', 'noul' => $p];
    }
}
