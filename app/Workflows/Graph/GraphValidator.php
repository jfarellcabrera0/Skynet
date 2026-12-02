<?php

namespace App\Workflows\Graph;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Schema;
use App\Tools\ToolRegistry;

/**
 * Checks a workflow graph without running anything:
 *
 * - every node has one kind and a unique id; loops are capped and nested at
 *   most workflows.max_depth deep; the graph has at most workflows.max_steps
 *   nodes;
 * - every tool exists and may be used in a workflow, and its arguments fit
 *   its schema (unknown keys and missing required ones included);
 * - every reference points to a parameter, a date expression, an earlier
 *   step's declared output (Contracts\DescribesOutput) or the current loop
 *   item, and its type fits the argument it fills;
 * - conditions are well formed and read valid references.
 *
 * Problems make a graph unusable. Warnings flag things that are probably
 * mistakes, like a fixed value in an id argument (an id copied from an
 * earlier result instead of referenced).
 */
final class GraphValidator
{
    private const ID = '/^[a-z][a-z0-9_]{0,31}$/';

    /** @var list<string> */
    private array $problems = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, true> */
    private array $ids = [];

    private int $count = 0;

    public function __construct(private readonly ToolRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $graph
     * @param  list<string>  $parameters  names of the workflow's parameters
     * @return array{problems: list<string>, warnings: list<string>}
     */
    public function validate(array $graph, array $parameters = []): array
    {
        $this->problems = [];
        $this->warnings = [];
        $this->ids = [];
        $this->count = 0;

        if (($graph['version'] ?? null) !== WorkflowGraph::VERSION) {
            $this->problems[] = 'The graph needs "version": '.WorkflowGraph::VERSION.'.';
        }

        $steps = $graph['steps'] ?? null;

        if (! is_array($steps) || ! array_is_list($steps) || $steps === []) {
            $this->problems[] = 'The graph needs a non-empty "steps" list.';

            return ['problems' => $this->problems, 'warnings' => $this->warnings];
        }

        $paramSchema = Schema::object(array_fill_keys($parameters, Schema::string()));
        $this->nodes($steps, [References::PARAM => $paramSchema], 1);

        $max = (int) config('workflows.max_steps', 15);
        if ($this->count > $max) {
            $this->problems[] = "The graph has {$this->count} steps; the limit is {$max}.";
        }

        return ['problems' => $this->problems, 'warnings' => $this->warnings];
    }

    /**
     * @param  list<mixed>  $nodes
     * @param  array<string, array<string, mixed>>  $scope  name => schema of what it holds
     * @return array<string, array<string, mixed>> the scope after these nodes
     */
    private function nodes(array $nodes, array $scope, int $depth): array
    {
        foreach ($nodes as $i => $node) {
            $this->count++;

            if (! is_array($node) || array_is_list($node)) {
                $this->problems[] = "Step #{$i} must be an object.";

                continue;
            }

            $id = $node['id'] ?? null;
            $where = is_string($id) ? "Step [{$id}]" : "Step #{$i}";

            if (! is_string($id) || preg_match(self::ID, $id) !== 1) {
                $this->problems[] = "{$where}: \"id\" must be lowercase letters, digits and _ (starting with a letter).";
            } elseif (isset($this->ids[$id]) || in_array($id, [References::PARAM, References::DATE], true)) {
                $this->problems[] = "{$where}: the id is already used or reserved.";
            } else {
                $this->ids[$id] = true;
            }

            $kind = WorkflowGraph::kind($node);

            if ($kind === null) {
                $this->problems[] = "{$where}: a step has exactly one of ".implode(', ', WorkflowGraph::KINDS).'.';

                continue;
            }

            if (array_key_exists('when', $node)) {
                $this->condition($node['when'], $scope, "{$where}.when");
            }

            $output = match ($kind) {
                'tool' => $this->tool($node, $scope, $where),
                'foreach' => $this->foreach($node, $scope, $where, $depth),
                'repeat' => $this->repeat($node, $scope, $where, $depth),
                default => $this->stop($node, $where),
            };

            if (is_string($id) && $output !== null) {
                $scope[$id] = $output;
            }
        }

        return $scope;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, array<string, mixed>>  $scope
     * @return array<string, mixed>|null
     */
    private function tool(array $node, array $scope, string $where): ?array
    {
        $name = $node['tool'];

        if (! is_string($name) || ! $this->registry->has($name)) {
            $this->problems[] = "{$where}: unknown tool [".(is_string($name) ? $name : '?').'].'
                .(in_array($name, WorkflowGraph::KINDS, true) ? " \"{$name}\" is a kind of step, not a tool: write {\"id\": …, \"{$name}\": …}." : '');

            return null;
        }

        if (in_array($name, WorkflowGraph::FORBIDDEN_TOOLS, true) || str_starts_with($name, 'flujo_')) {
            $this->problems[] = "{$where}: [{$name}] can't be used inside a workflow.";

            return null;
        }

        $tool = $this->registry->get($name);
        $external = ApprovalGate::effectOf($tool) === Effect::External;
        $schema = $tool->schema();
        $properties = Schema::properties($schema);
        $args = $node['args'] ?? [];

        if (! is_array($args) || ($args !== [] && array_is_list($args))) {
            $this->problems[] = "{$where}: \"args\" must be an object.";
            $args = [];
        }

        foreach ((array) ($schema['required'] ?? []) as $required) {
            if (! array_key_exists($required, $args)) {
                $this->problems[] = "{$where}: [{$name}] needs the argument `{$required}`.";
            }
        }

        foreach ($args as $key => $value) {
            if (! isset($properties[$key])) {
                $this->problems[] = "{$where}: [{$name}] has no argument `{$key}`; it takes ".(implode(', ', array_keys($properties)) ?: 'none').'.';

                continue;
            }

            $this->argument($value, $properties[$key], $scope, "{$where}.args.{$key}");

            // The approval of a run shows parameters and dates, not values
            // that only exist at run time (an email subject could come from
            // anyone), so such a call is approved on its own when reached
            // (StepPolicy), with the real values.
            if ($external && WorkflowGraph::runtimeReferences($value) !== []) {
                $this->warnings[] = "{$where}: [{$name}] affects others and `{$key}` uses run-time results; the user will approve this call on its own, with the real values, when the run reaches it.";
            }

            if (preg_match('/(^|_)id$/', (string) $key) === 1 && $value !== '' && $value !== null && References::collect($value) === []) {
                $this->warnings[] = "{$where}: `{$key}` is a fixed value; an id usually comes from an earlier step's result.";
            }
        }

        return $tool instanceof DescribesOutput ? $tool->outputSchema() : Schema::any();
    }

    /**
     * @param  array<string, mixed>  $target
     * @param  array<string, array<string, mixed>>  $scope
     */
    private function argument(mixed $value, array $target, array $scope, string $where): void
    {
        if (is_string($value) && str_contains($value, '{{')) {
            $whole = References::whole($value);

            if ($whole !== null) {
                $source = $this->reference($whole, $scope, $where);

                if ($source !== null && ! Schema::accepts($target, $source)) {
                    $this->problems[] = "{$where}: {{{$whole}}} is ".(implode('|', Schema::types($source)) ?: '?').', but the argument takes '.implode('|', Schema::types($target)).'.';
                }

                return;
            }

            foreach (References::in($value) as $reference) {
                $this->reference($reference, $scope, $where);
            }

            if (! Schema::accepts($target, Schema::string())) {
                $this->problems[] = "{$where}: text with references is a string, but the argument takes ".implode('|', Schema::types($target)).'.';
            }

            return;
        }

        $references = References::collect($value);

        if ($references !== []) {
            foreach ($references as $reference) {
                $this->reference($reference, $scope, $where);
            }

            return;
        }

        foreach (Schema::validate($value, $target, $where) as $error) {
            $this->problems[] = $error;
        }
    }

    /**
     * The schema a reference points to, or null (with a problem) when it
     * points nowhere.
     *
     * @param  array<string, array<string, mixed>>  $scope
     * @return array<string, mixed>|null
     */
    private function reference(string $reference, array $scope, string $where): ?array
    {
        [$root, $path] = References::parse($reference);

        if ($root === References::DATE) {
            if (! DateExpression::isValid($path[0] ?? '')) {
                $this->problems[] = "{$where}: {{{$reference}}} is not a valid date expression (e.g. date:today+1, date:today 18:00, date:now+2h).";

                return null;
            }

            return Schema::string();
        }

        if (! isset($scope[$root])) {
            $this->problems[] = "{$where}: {{{$reference}}}: [{$root}] is not a parameter, an earlier step or the current loop item.";

            return null;
        }

        if ($root === References::PARAM && count($path) !== 1) {
            $this->problems[] = "{$where}: {{{$reference}}} must name one parameter: {{param.<name>}}.";

            return null;
        }

        $schema = Schema::at($scope[$root], $path);

        if ($schema === null) {
            $available = array_keys(Schema::properties(Schema::at($scope[$root], array_slice($path, 0, -1)) ?? $scope[$root]));
            $this->problems[] = "{$where}: {{{$reference}}} is not in what [{$root}] returns".($available !== [] ? '; it has '.implode(', ', $available) : '').'.';
        }

        return $schema;
    }

    /**
     * @param  array<string, array<string, mixed>>  $scope
     */
    private function condition(mixed $condition, array $scope, string $where): void
    {
        $errors = Conditions::shapeErrors($condition, $where);
        $this->problems = [...$this->problems, ...$errors];

        if ($errors === []) {
            foreach (Conditions::references($condition) as $reference) {
                $this->reference($reference, $scope, $where);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, array<string, mixed>>  $scope
     * @return array<string, mixed>
     */
    private function foreach(array $node, array $scope, string $where, int $depth): array
    {
        $item = Schema::any();
        $source = is_string($node['foreach']) ? References::whole($node['foreach']) : null;

        if ($source === null) {
            $this->problems[] = "{$where}: \"foreach\" takes one reference to a list, like \"{{buscar.messages}}\".";
        } else {
            $schema = $this->reference($source, $scope, "{$where}.foreach");

            if ($schema !== null) {
                $types = Schema::types($schema);

                if ($types !== [] && ! in_array('array', $types, true) && $schema !== Schema::any()) {
                    $this->problems[] = "{$where}: {{{$source}}} is not a list.";
                } elseif (is_array($schema['items'] ?? null)) {
                    $item = $schema['items'];
                }
            }
        }

        $as = $node['as'] ?? null;

        if (! is_string($as) || preg_match(self::ID, $as) !== 1 || isset($this->ids[$as]) || isset($scope[$as])) {
            $this->problems[] = "{$where}: \"as\" must be a new name for the current item, like \"m\".";
            $as = '_item';
        }

        $this->cap($node['max'] ?? null, "{$where}.max");
        $inner = $this->body($node, [...$scope, $as => $item], $where, $depth);

        return Schema::object(['items' => Schema::list(Schema::object($inner, []))]);
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, array<string, mixed>>  $scope
     * @return array<string, mixed>
     */
    private function repeat(array $node, array $scope, string $where, int $depth): array
    {
        $repeat = $node['repeat'];

        if (! is_array($repeat) || ! array_key_exists('until', $repeat)) {
            $this->problems[] = "{$where}: \"repeat\" takes {\"max\": N, \"until\": condition}.";
            $repeat = [];
        }

        $this->cap($repeat['max'] ?? null, "{$where}.repeat.max");

        $innerScope = $scope;
        $inner = $this->body($node, $innerScope, $where, $depth, $innerScope);

        if (array_key_exists('until', $repeat)) {
            $this->condition($repeat['until'], $innerScope, "{$where}.repeat.until");
        }

        return Schema::object(['iterations' => Schema::integer(), 'last' => Schema::object($inner, [])]);
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function stop(array $node, string $where): null
    {
        if (! is_string($node['stop']) || trim($node['stop']) === '') {
            $this->problems[] = "{$where}: \"stop\" takes the message for the user.";
        }

        return null;
    }

    /**
     * Validates a loop body and returns the schemas of its steps.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, array<string, mixed>>  $scope
     * @param  array<string, array<string, mixed>>  $after  receives the scope after the body
     * @return array<string, array<string, mixed>>
     */
    private function body(array $node, array $scope, string $where, int $depth, array &$after = []): array
    {
        $maxDepth = (int) config('workflows.max_depth', 2);

        if ($depth >= $maxDepth) {
            $this->problems[] = "{$where}: loops can be nested at most ".($maxDepth - 1).' deep.';
        }

        $steps = $node['steps'] ?? null;

        if (! is_array($steps) || ! array_is_list($steps) || $steps === []) {
            $this->problems[] = "{$where}: a loop needs a non-empty \"steps\" list.";
            $after = $scope;

            return [];
        }

        $after = $this->nodes($steps, $scope, $depth + 1);

        return array_diff_key($after, $scope);
    }

    private function cap(mixed $max, string $where): void
    {
        $limit = (int) config('workflows.max_loop_iterations', 20);

        if (! is_int($max) || $max < 1 || $max > $limit) {
            $this->problems[] = "{$where}: a loop needs \"max\" between 1 and {$limit}.";
        }
    }
}
