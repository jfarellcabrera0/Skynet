<?php

namespace App\Routing;

use Illuminate\Support\Facades\Http;

/**
 * Laya (laya-serve) over HTTP: POST {base_url}/v1/systemone with
 * {state, questions}. Laya routes Spanish input to its multilingual
 * checkpoint by itself; `routing.decision.model` pins one if set.
 */
class HttpLayaDecisionEngine implements DecisionEngine
{
    public function decide(array $state, array $questions): array
    {
        $base = rtrim((string) config('routing.decision.base_url'), '/');
        $body = ['state' => $state, 'questions' => $questions];

        $model = config('routing.decision.model');
        if (is_string($model) && $model !== '') {
            $body['model'] = $model;
        }

        try {
            $response = Http::connectTimeout((int) config('routing.decision.connect_timeout', 2))
                ->timeout((int) config('routing.decision.timeout', 5))
                ->acceptJson()
                ->post($base.'/v1/systemone', $body);
        } catch (\Throwable $e) {
            throw new DecisionEngineException('Decision engine unreachable: '.$e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new DecisionEngineException('Decision engine non-2xx: '.$response->status());
        }

        $answers = $response->json('answers');

        if (! is_array($answers)) {
            throw new DecisionEngineException('Decision engine returned no answers.');
        }

        /** @var array<string, array<string, mixed>> $answers */
        return $answers;
    }
}
