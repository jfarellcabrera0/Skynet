<?php

namespace App\Workflows\Graph;

use App\Tools\Contracts\Tool;
use App\Tools\ToolDryRun;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;

/**
 * Runs a workflow graph: resolves each step's references from the
 * parameters and earlier results, evaluates conditions, walks loops, and
 * hands each tool call to a step executor.
 *
 * The executor decides how a call runs: live (self::live, the default),
 * dry (ToolDryRun) or under the execution policy (App\Workflows\StepPolicy:
 * retries, idempotency, per-step approval). It gets the resolved and the
 * raw arguments, and returns ['result' => ..., 'mode' => ...].
 * A result with an `error` key fails the run at that step; one with status
 * pending_approval pauses it there (RunResult::WAITING).
 */
final class GraphRunner
{
    /** @var list<array{path: string, id: string, tool: string, arguments: array<string, mixed>, result: array<string, mixed>, mode: string, description: string}> */
    private array $steps = [];

    private ?string $stopMessage = null;

    private ?CarbonImmutable $now = null;

    /** @var callable(Tool, array<string, mixed>, string, array<string, mixed>): array{result: array<string, mixed>, mode: string} */
    private $executor;

    /**
     * @param  (callable(Tool, array<string, mixed>, string, array<string, mixed>): array{result: array<string, mixed>, mode: string})|null  $executor
     */
    public function __construct(private readonly ToolRegistry $registry, ?callable $executor = null)
    {
        $this->executor = $executor ?? self::live(...);
    }

    /**
     * @param  array<string, mixed>  $graph
     * @param  array<string, mixed>  $parameters
     */
    public function run(array $graph, array $parameters = []): RunResult
    {
        $this->steps = [];
        $this->stopMessage = null;
        $this->now = CarbonImmutable::now((string) config('app.assistant_timezone'));

        try {
            $scope = $this->nodes((array) ($graph['steps'] ?? []), [References::PARAM => $parameters], '');
        } catch (StepFailed $failed) {
            return new RunResult(RunResult::FAILED, $this->steps, $failed->getMessage(), $failed->failure);
        } catch (StopRun $stop) {
            return new RunResult($stop->waiting ? RunResult::WAITING : RunResult::STOPPED, $this->steps, $this->stopMessage);
        }

        unset($scope[References::PARAM]);

        return new RunResult(RunResult::DONE, $this->steps, null, null, $scope);
    }

    /**
     * A dry runner: read-only tools run for real, effect tools only validate
     * and describe (ToolDryRun).
     */
    public static function dry(ToolRegistry $registry): self
    {
        return new self($registry, function (Tool $tool, array $args): array {
            $run = ToolDryRun::run($tool, $args);

            return ['result' => $run['result'], 'mode' => $run['mode']];
        });
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{result: array<string, mixed>, mode: string}
     */
    public static function live(Tool $tool, array $args): array
    {
        try {
            return ['result' => $tool->execute($args), 'mode' => 'run'];
        } catch (\Throwable $e) {
            return ['result' => ['error' => 'execution_failed', 'message' => mb_substr($e->getMessage(), 0, 300)], 'mode' => 'run'];
        }
    }

    /**
     * @param  array<mixed>  $nodes
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    private function nodes(array $nodes, array $scope, string $prefix): array
    {
        foreach ($nodes as $node) {
            $id = (string) $node['id'];
            $path = $prefix.$id;

            if (isset($node['when']) && ! $this->holds($node['when'], $scope, $path, $node['tool'] ?? null)) {
                continue;
            }

            $scope[$id] = match (WorkflowGraph::kind($node)) {
                'tool' => $this->tool($node, $scope, $path),
                'foreach' => $this->foreach($node, $scope, $path),
                'repeat' => $this->repeat($node, $scope, $path),
                'stop' => $this->stop($node),
                default => throw new StepFailed($path, null, 'invalid_step', "Step [{$path}] has no valid kind."),
            };
        }

        return $scope;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    private function tool(array $node, array $scope, string $path): array
    {
        $name = (string) $node['tool'];

        if (! $this->registry->has($name)) {
            throw new StepFailed($path, $name, 'unknown_tool', "La herramienta [{$name}] ya no existe.");
        }

        $tool = $this->registry->get($name);

        $raw = is_array($node['args'] ?? null) ? $node['args'] : [];

        try {
            $args = RefResolver::fill($raw, $scope, $this->now);
        } catch (UnresolvedReference $e) {
            throw new StepFailed($path, $name, 'reference_failed', $e->getMessage());
        }

        /** @var array<string, mixed> $args */
        $outcome = ($this->executor)($tool, $args, $path, $raw);
        $result = $outcome['result'];

        $this->steps[] = [
            'path' => $path,
            'id' => (string) $node['id'],
            'tool' => $name,
            'arguments' => $args,
            'result' => $result,
            'mode' => $outcome['mode'],
            'description' => ToolDryRun::describe($tool, $args),
        ];

        if (isset($result['error'])) {
            throw new StepFailed($path, $name, is_string($result['error']) ? $result['error'] : 'error', mb_substr((string) json_encode($result, JSON_UNESCAPED_UNICODE), 0, 300));
        }

        if (($result['status'] ?? null) === 'pending_approval') {
            $this->stopMessage = 'Esperando la aprobación del usuario para: '.($result['resumen'] ?? $name).'. Los pasos siguientes no se han hecho.';

            throw new StopRun(waiting: true);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $scope
     * @return array{items: list<array<string, mixed>>}
     */
    private function foreach(array $node, array $scope, string $path): array
    {
        try {
            $list = RefResolver::fill((string) $node['foreach'], $scope, $this->now);
        } catch (UnresolvedReference $e) {
            throw new StepFailed($path, null, 'reference_failed', $e->getMessage());
        }

        if (! is_array($list) || ($list !== [] && ! array_is_list($list))) {
            throw new StepFailed($path, null, 'not_a_list', "Step [{$path}]: {$node['foreach']} is not a list.");
        }

        $items = [];

        foreach (array_slice($list, 0, (int) $node['max']) as $i => $item) {
            $inner = $this->nodes((array) $node['steps'], [...$scope, (string) $node['as'] => $item], "{$path}[{$i}].");
            $items[] = array_diff_key($inner, $scope, [(string) $node['as'] => true]);
        }

        return ['items' => $items];
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $scope
     * @return array{iterations: int, last: array<string, mixed>}
     */
    private function repeat(array $node, array $scope, string $path): array
    {
        $max = (int) ($node['repeat']['max'] ?? 1);
        $last = [];
        $iterations = 0;

        while ($iterations < $max) {
            $inner = $this->nodes((array) $node['steps'], $scope, "{$path}[{$iterations}].");
            $iterations++;
            $last = array_diff_key($inner, $scope);

            if ($this->holds($node['repeat']['until'], $inner, $path, null)) {
                break;
            }
        }

        return ['iterations' => $iterations, 'last' => $last];
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function stop(array $node): never
    {
        $this->stopMessage = (string) $node['stop'];

        throw new StopRun;
    }

    /**
     * @param  array<string, mixed>  $condition
     * @param  array<string, mixed>  $scope
     */
    private function holds(array $condition, array $scope, string $path, ?string $tool): bool
    {
        try {
            return Conditions::holds($condition, $scope, $this->now);
        } catch (UnresolvedReference $e) {
            throw new StepFailed($path, $tool, 'reference_failed', $e->getMessage());
        }
    }
}
