<?php

namespace App\Routing;

use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Tools\ToolRegistry;

/**
 * The routing tree: the criteria text in config/routing.php joined with the
 * routes each registered tool declares (Contracts\Routable). Built per turn,
 * so saved workflows registered at boot show up as `flujo` leaves.
 *
 * Paths are "domain" (single-leaf domain) or "domain.leaf". The reserved
 * "auto" domain is never asked to Laya: ToolRouter injects its tools when a
 * state condition holds.
 */
final class RoutingTree
{
    public const AUTO = 'auto';

    /** @var array<string, list<string>> path => tool names */
    private array $index = [];

    /** @var list<string> tools that don't implement Routable */
    private array $unrouted = [];

    /** @var array<string, string> tool name => description, for dynamic leaves */
    private array $descriptions = [];

    /**
     * @param  array<string, mixed>  $config  the `routing` config array
     */
    public function __construct(ToolRegistry $registry, private readonly array $config)
    {
        foreach ($registry->all() as $tool) {
            $this->add($tool);
        }
    }

    public static function fromConfig(ToolRegistry $registry): self
    {
        /** @var array<string, mixed> $config */
        $config = (array) config('routing');

        return new self($registry, $config);
    }

    /**
     * Domains Laya can pick: configured, enabled, and holding at least one
     * tool. For a dynamic domain, the criteria lists its leaves.
     *
     * @return array<string, string> domain => criteria
     */
    public function domains(): array
    {
        $domains = [];

        foreach ($this->domainConfig() as $domain => $definition) {
            if ($this->isDisabled($domain) || $this->toolsInDomain($domain) === []) {
                continue;
            }

            $criteria = (string) ($definition['criteria'] ?? '');

            if (($definition['dynamic'] ?? false) === true) {
                $criteria .= ': '.implode('; ', $this->leaves($domain));
            }

            $domains[$domain] = mb_substr($criteria, 0, 600);
        }

        return $domains;
    }

    /**
     * The leaves of a domain that hold tools. Empty for single-leaf domains.
     *
     * @return array<string, string> leaf => criteria
     */
    public function leaves(string $domain): array
    {
        $definition = $this->domainConfig()[$domain] ?? [];
        $leaves = [];

        if (($definition['dynamic'] ?? false) === true) {
            foreach ($this->index as $path => $tools) {
                if (str_starts_with($path, $domain.'.')) {
                    $leaves[substr($path, strlen($domain) + 1)] = mb_substr($this->descriptions[$tools[0]] ?? $tools[0], 0, 200);
                }
            }

            return $leaves;
        }

        foreach ((array) ($definition['leaves'] ?? []) as $leaf => $criteria) {
            if (($this->index[$domain.'.'.$leaf] ?? []) !== []) {
                $leaves[(string) $leaf] = (string) $criteria;
            }
        }

        return $leaves;
    }

    /**
     * Tools for a set of paths. A bare domain path means every tool in it.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public function toolsFor(array $paths): array
    {
        $tools = [];

        foreach ($paths as $path) {
            $tools = [...$tools, ...(str_contains($path, '.') ? ($this->index[$path] ?? []) : $this->toolsInDomain($path))];
        }

        return array_values(array_unique($tools));
    }

    /**
     * Everything the fallback offers: tools in enabled domains plus unrouted
     * ones. Auto tools are left to their conditions.
     *
     * @return list<string>
     */
    public function routableTools(): array
    {
        return array_values(array_unique([...$this->toolsFor(array_keys($this->domains())), ...$this->unrouted]));
    }

    /** @return list<string> */
    public function unrouted(): array
    {
        return $this->unrouted;
    }

    /** @return list<string> tools injected when the named condition holds */
    public function autoTools(string $condition): array
    {
        return $this->index[self::AUTO.'.'.$condition] ?? [];
    }

    /**
     * What's wrong with the tree, for RoutingTreeTest and `routing:tree`.
     *
     * @param  list<string>  $autoConditions  conditions the router knows
     * @return list<string>
     */
    public function problems(array $autoConditions): array
    {
        $problems = [];
        $domains = $this->domainConfig();
        $maxOptions = (int) ($this->config['max_options_per_question'] ?? 7);
        $maxTools = (int) ($this->config['max_tools_per_leaf'] ?? 4);

        foreach ($this->unrouted as $tool) {
            $problems[] = "Tool [{$tool}] does not implement Routable, so it is sent on every turn.";
        }

        foreach ($this->index as $path => $tools) {
            [$domain, $leaf] = array_pad(explode('.', $path, 2), 2, null);
            $who = implode(', ', $tools);

            if ($domain === self::AUTO) {
                if ($leaf === null || ! in_array($leaf, $autoConditions, true)) {
                    $problems[] = "Route [{$path}] ({$who}) names an unknown auto condition; known: ".implode(', ', $autoConditions).'.';
                }

                continue;
            }

            if (! isset($domains[$domain])) {
                $problems[] = "Route [{$path}] ({$who}) names domain [{$domain}], which is not in config/routing.php.";

                continue;
            }

            $definition = $domains[$domain];
            $dynamic = ($definition['dynamic'] ?? false) === true;
            $configuredLeaves = (array) ($definition['leaves'] ?? []);

            if ($leaf === null && ($dynamic || $configuredLeaves !== [])) {
                $problems[] = "Route [{$path}] ({$who}) must name a leaf of [{$domain}]: ".($dynamic ? 'any name' : implode(', ', array_keys($configuredLeaves))).'.';
            } elseif ($leaf !== null && ! $dynamic && ! isset($configuredLeaves[$leaf])) {
                $problems[] = "Route [{$path}] ({$who}) names leaf [{$leaf}], which [{$domain}] does not define.";
            }

            if (count($tools) > $maxTools) {
                $problems[] = "Route [{$path}] holds ".count($tools)." tools (max {$maxTools}); split it into more leaves.";
            }
        }

        foreach ($domains as $domain => $definition) {
            if (trim((string) ($definition['criteria'] ?? '')) === '') {
                $problems[] = "Domain [{$domain}] has no criteria.";
            }

            foreach ((array) ($definition['leaves'] ?? []) as $leaf => $criteria) {
                if (! is_string($criteria) || trim($criteria) === '') {
                    $problems[] = "Leaf [{$domain}.{$leaf}] has no criteria.";
                }
            }

            if (count($this->leaves($domain)) > $maxOptions) {
                $problems[] = "Domain [{$domain}] offers ".count($this->leaves($domain))." leaves (max {$maxOptions}); add a level or split the domain.";
            }
        }

        // +1: the "ninguna" option.
        if (count($this->domains()) + 1 > $maxOptions) {
            $problems[] = 'The first question offers '.(count($this->domains()) + 1)." options (max {$maxOptions}); group domains.";
        }

        return $problems;
    }

    /**
     * The whole tree with its tools, for `routing:tree` and docs.
     *
     * @return array<string, array{criteria: string, disabled: bool, tools: list<string>, leaves: array<string, array{criteria: string, tools: list<string>}>}>
     */
    public function describe(): array
    {
        $tree = [];

        foreach ($this->domainConfig() as $domain => $definition) {
            $leaves = [];

            foreach ($this->leaves($domain) as $leaf => $criteria) {
                $leaves[$leaf] = ['criteria' => $criteria, 'tools' => $this->index[$domain.'.'.$leaf] ?? []];
            }

            $tree[$domain] = [
                'criteria' => (string) ($definition['criteria'] ?? ''),
                'disabled' => $this->isDisabled($domain),
                'tools' => $this->toolsInDomain($domain),
                'leaves' => $leaves,
            ];
        }

        $auto = [];
        foreach ($this->index as $path => $tools) {
            if (str_starts_with($path, self::AUTO.'.')) {
                $auto[substr($path, strlen(self::AUTO) + 1)] = ['criteria' => '(state condition)', 'tools' => $tools];
            }
        }

        if ($auto !== []) {
            $tree[self::AUTO] = ['criteria' => 'injected by the router, never asked', 'disabled' => false, 'tools' => array_values(array_unique(array_merge(...array_column($auto, 'tools')))), 'leaves' => $auto];
        }

        return $tree;
    }

    private function add(Tool $tool): void
    {
        $name = $tool->name();
        $this->descriptions[$name] = $tool->description();

        if (! $tool instanceof Routable || $tool->routes() === []) {
            $this->unrouted[] = $name;

            return;
        }

        foreach ($tool->routes() as $path) {
            $this->index[$path][] = $name;
        }
    }

    /** @return list<string> */
    private function toolsInDomain(string $domain): array
    {
        $tools = [];

        foreach ($this->index as $path => $names) {
            if ($path === $domain || str_starts_with($path, $domain.'.')) {
                $tools = [...$tools, ...$names];
            }
        }

        return array_values(array_unique($tools));
    }

    private function isDisabled(string $domain): bool
    {
        return in_array($domain, (array) ($this->config['disabled_domains'] ?? []), true);
    }

    /** @return array<string, array<string, mixed>> */
    private function domainConfig(): array
    {
        /** @var array<string, array<string, mixed>> */
        return (array) ($this->config['domains'] ?? []);
    }
}
