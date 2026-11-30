<?php

namespace App\Routing;

use App\Models\PendingAction;
use App\Models\WorkflowOffer;
use App\Models\WorkflowPlan;
use App\Services\Brain\ChatModel;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Picks the tools for one chat turn by walking the routing tree with Laya,
 * so the brain gets a few tool definitions instead of all of them
 * (docs/tool-routing.md).
 *
 * Call 1 (always): which domain, is it several requests, does it continue
 * the previous turn. Call 2 (only for domains with several leaves): which
 * leaf inside the domain. Several requests go through the brain once
 * to split them, then each part is routed with batched questions.
 *
 * Whenever Laya is unsure or down, the router widens instead of guessing:
 * an unsure leaf gives the whole domain, an unsure domain gives every tool.
 * The worst case is the old behaviour.
 */
class ToolRouter
{
    /** State conditions for "auto.<condition>" routes. */
    public const AUTO_CONDITIONS = ['siempre', 'aprobacion_pendiente', 'oferta_flujo_pendiente', 'plan_pendiente'];

    private const NONE = 'ninguna';

    private int $calls = 0;

    private float $ms = 0.0;

    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly DecisionEngine $engine,
        private readonly ChatModel $brain,
    ) {}

    public function route(string $message, RoutingContext $context = new RoutingContext): RouteResult
    {
        if (! (bool) config('routing.enabled', true)) {
            return RouteResult::untouched('disabled');
        }

        $this->calls = 0;
        $this->ms = 0.0;
        $tree = RoutingTree::fromConfig($this->registry);
        $auto = $this->autoTools($tree, $context);

        if ($tree->domains() === []) {
            return $this->widen($tree, $auto, 'fallback_empty_tree');
        }

        try {
            return $this->decide($tree, $message, $context, $auto);
        } catch (DecisionEngineException $e) {
            Log::warning('Tool routing skipped: decision engine unavailable.', ['error' => $e->getMessage()]);

            return $this->widen($tree, $auto, 'fallback_unavailable');
        }
    }

    /**
     * @param  list<string>  $auto
     */
    private function decide(RoutingTree $tree, string $message, RoutingContext $context, array $auto): RouteResult
    {
        $state = ['mensaje' => $message] + $this->previousTurn($context);
        $questions = $this->domainQuestions($tree, ['mensaje' => '']);
        $questions['varias_cosas'] = [
            'type' => 'noul',
            'instructions' => '¿`mensaje` pide dos o más cosas distintas a la vez, p. ej. consultar algo y además crear o buscar otra cosa?',
        ];

        if ($context->previousLeaves !== []) {
            $questions['continua_tema'] = [
                'type' => 'noul',
                'instructions' => '¿`mensaje` continúa, completa o responde a lo que se habló en `turno_anterior`?',
            ];
        }

        $answers = $this->ask($state, $questions);

        // A follow-up keeps last turn's leaves, plus whatever this message
        // clearly adds ("sí, guárdalo" after a web search adds the note leaf).
        if ($context->previousLeaves !== [] && $this->yes($answers['continua_tema'] ?? [])) {
            $current = $this->resolve($tree, $state, ['mensaje' => ''], $answers);
            $leaves = array_values(array_unique([...$context->previousLeaves, ...($current ?? [])]));

            return $this->result($tree, $leaves, $auto, 'continued');
        }

        if ((bool) config('routing.decompose.enabled', true) && $this->yes($answers['varias_cosas'] ?? [])) {
            $requests = $this->decompose($message);

            if (count($requests) > 1) {
                $partState = $this->previousTurn($context);
                $parts = [];

                foreach ($requests as $i => $request) {
                    $key = 'peticion_'.($i + 1);
                    $partState[$key] = $request;
                    $parts[$key] = '_'.($i + 1);
                }

                $partAnswers = $this->ask($partState, $this->domainQuestions($tree, $parts));
                $leaves = $this->resolve($tree, $partState, $parts, $partAnswers);

                return $leaves === null
                    ? $this->widen($tree, $auto, 'fallback_uncertain', $requests)
                    : $this->result($tree, $leaves, $auto, 'decomposed', $requests);
            }
        }

        $leaves = $this->resolve($tree, $state, ['mensaje' => ''], $answers);

        if ($leaves === null) {
            return $this->widen($tree, $auto, 'fallback_uncertain');
        }

        if ($leaves === []) {
            return $this->result($tree, [], array_values(array_diff($auto, $tree->autoTools('siempre'))), 'none');
        }

        return $this->result($tree, $leaves, $auto, 'routed');
    }

    /**
     * Turns call-1 answers into leaves, asking call 2 for the domains whose
     * leaf isn't settled yet. Null when any request's domain is unsure.
     *
     * @param  array<string, mixed>  $state
     * @param  array<string, string>  $requests  state key => question suffix
     * @param  array<string, array<string, mixed>>  $answers
     * @return list<string>|null
     */
    private function resolve(RoutingTree $tree, array $state, array $requests, array $answers): ?array
    {
        $leaves = [];
        $pending = [];

        foreach ($requests as $key => $suffix) {
            $domain = $this->confidentChoice($answers['dominio'.$suffix] ?? []);

            if ($domain === null) {
                return null;
            }

            if ($domain === self::NONE) {
                continue;
            }

            $candidates = $tree->leaves($domain);

            if ($candidates === []) {
                $leaves[] = $domain;
            } elseif (count($candidates) === 1) {
                $leaves[] = $domain.'.'.array_key_first($candidates);
            } else {
                $pending[$key] = ['suffix' => $suffix, 'domain' => $domain, 'candidates' => $candidates];
            }
        }

        if ($pending !== []) {
            $questions = [];

            foreach ($pending as $key => $item) {
                $questions['hoja'.$item['suffix']] = [
                    'type' => 'choice',
                    'instructions' => "¿Qué herramienta necesita el asistente para responder a `{$key}`?",
                    'criteria' => $item['candidates'],
                ];
            }

            $leafAnswers = $this->ask($state, $questions);

            foreach ($pending as $item) {
                $leaf = $this->confidentChoice($leafAnswers['hoja'.$item['suffix']] ?? []);

                // Unsure inside a domain: offer the candidate leaves, not everything.
                $chosen = $leaf !== null && isset($item['candidates'][$leaf]) ? [$leaf] : array_keys($item['candidates']);

                foreach ($chosen as $name) {
                    $leaves[] = $item['domain'].'.'.$name;
                }
            }
        }

        return array_values(array_unique($leaves));
    }

    /**
     * One domain choice per request.
     *
     * @param  array<string, string>  $requests  state key => question suffix
     * @return array<string, array<string, mixed>>
     */
    private function domainQuestions(RoutingTree $tree, array $requests): array
    {
        $criteria = $tree->domains() + [self::NONE => (string) config('routing.none_criteria')];
        $questions = [];

        foreach ($requests as $key => $suffix) {
            $questions['dominio'.$suffix] = [
                'type' => 'choice',
                'instructions' => "¿Qué herramienta necesita el asistente para responder a `{$key}`?",
                'criteria' => $criteria,
            ];
        }

        return $questions;
    }

    /**
     * Splits a multi-request message with the brain. Any failure keeps the
     * message whole.
     *
     * @return list<string>
     */
    private function decompose(string $message): array
    {
        $max = (int) config('routing.decompose.max_requests', 3);

        try {
            $response = $this->brain->chat([
                ['role' => 'system', 'content' => 'Divide el mensaje del usuario en peticiones independientes. '
                    ."Responde SOLO con un array JSON de cadenas, como mucho {$max}, cada una una petición completa "
                    .'que se entienda sola, en español. Si es una sola petición, devuelve un array con un elemento.'],
                ['role' => 'user', 'content' => $message],
            ]);
        } catch (\RuntimeException $e) {
            Log::warning('Tool routing: could not split the message.', ['error' => $e->getMessage()]);

            return [$message];
        }

        $content = $response['content'];
        $start = strpos($content, '[');
        $end = strrpos($content, ']');
        $parts = $start !== false && $end !== false ? json_decode(substr($content, $start, $end - $start + 1), true) : null;

        if (! is_array($parts)) {
            return [$message];
        }

        $requests = array_values(array_filter(array_map(
            fn (mixed $part): string => is_string($part) ? trim($part) : '',
            $parts,
        ), fn (string $part): bool => $part !== ''));

        return $requests === [] ? [$message] : array_slice($requests, 0, $max);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, array<string, mixed>>  $questions
     * @return array<string, array<string, mixed>>
     */
    private function ask(array $state, array $questions): array
    {
        $started = hrtime(true);

        try {
            return $this->engine->decide($state, $questions);
        } finally {
            $this->calls++;
            $this->ms += (hrtime(true) - $started) / 1e6;
        }
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function confidentChoice(array $answer): ?string
    {
        $choice = $answer['choice'] ?? null;

        if (! is_string($choice) || $choice === '') {
            return null;
        }

        $probabilities = array_values(array_filter((array) ($answer['probabilities'] ?? []), 'is_numeric'));

        if ($probabilities === []) {
            return is_numeric($answer['confidence'] ?? null) && (float) $answer['confidence'] >= (float) config('routing.thresholds.choice_min', 0.55)
                ? $choice
                : null;
        }

        rsort($probabilities);
        $top = (float) $probabilities[0];
        $second = (float) ($probabilities[1] ?? 0.0);

        return $top >= (float) config('routing.thresholds.choice_min', 0.55)
            && $top - $second >= (float) config('routing.thresholds.choice_margin', 0.2)
            ? $choice
            : null;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    private function yes(array $answer): bool
    {
        $p = $answer['noul'] ?? null;

        return is_numeric($p) && (float) $p >= (float) config('routing.thresholds.noul_yes', 0.7);
    }

    /**
     * The previous exchange, so Laya can place short answers like "a las 9".
     *
     * @return array<string, string>
     */
    private function previousTurn(RoutingContext $context): array
    {
        $cap = (int) config('routing.context_char_cap', 300);
        $lines = [];

        if ($context->previousUser !== null && $context->previousUser !== '') {
            $lines[] = 'Usuario: '.mb_substr($context->previousUser, 0, $cap);
        }

        if ($context->previousAssistant !== null && $context->previousAssistant !== '') {
            $lines[] = 'Asistente: '.mb_substr($context->previousAssistant, -$cap);
        }

        return $lines === [] ? [] : ['turno_anterior' => implode("\n", $lines)];
    }

    /**
     * Tools whose "auto.<condition>" route holds right now.
     *
     * @return list<string>
     */
    private function autoTools(RoutingTree $tree, RoutingContext $context): array
    {
        $tools = [];

        foreach (self::AUTO_CONDITIONS as $condition) {
            $candidates = $tree->autoTools($condition);

            if ($candidates !== [] && $this->holds($condition, $context)) {
                $tools = [...$tools, ...$candidates];
            }
        }

        return $tools;
    }

    private function holds(string $condition, RoutingContext $context): bool
    {
        if ($condition === 'siempre') {
            return true;
        }

        if ($context->sessionId === null) {
            return false;
        }

        return match ($condition) {
            'aprobacion_pendiente' => PendingAction::query()
                ->where('session_id', $context->sessionId)
                ->where('status', PendingAction::PENDING)
                ->where('expires_at', '>', CarbonImmutable::now())
                ->exists(),
            'oferta_flujo_pendiente' => WorkflowOffer::query()
                ->where('session_id', $context->sessionId)
                ->when($context->userId !== null, fn ($query) => $query->where('user_id', $context->userId))
                ->whereNull('accepted_at')
                ->where('created_at', '>=', CarbonImmutable::now()->subDay())
                ->exists(),
            'plan_pendiente' => WorkflowPlan::pendingFor($context->sessionId, $context->userId) !== null,
            default => false,
        };
    }

    /**
     * @param  list<string>  $leaves
     * @param  list<string>  $auto
     * @param  list<string>  $requests
     */
    private function result(RoutingTree $tree, array $leaves, array $auto, string $reason, array $requests = []): RouteResult
    {
        $tools = array_values(array_unique([...$tree->toolsFor($leaves), ...$auto, ...$tree->unrouted()]));

        return new RouteResult($tools, $leaves, $reason, $this->calls, $this->ms, $requests);
    }

    /**
     * @param  list<string>  $auto
     * @param  list<string>  $requests
     */
    private function widen(RoutingTree $tree, array $auto, string $reason, array $requests = []): RouteResult
    {
        $tools = array_values(array_unique([...$tree->routableTools(), ...$auto]));

        return new RouteResult($tools, [], $reason, $this->calls, $this->ms, $requests);
    }
}
