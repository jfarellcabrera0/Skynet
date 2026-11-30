<?php

use App\Routing\RoutingTree;
use App\Routing\ToolRouter;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Tools\ToolRegistry;

/**
 * Guard rails for the routing tree (docs/tool-routing.md). The first two
 * tests are the ones a new tool trips: it must implement Routable and its
 * routes must name a domain and leaf that config/routing.php defines.
 */
function routedTool(string $name, array $routes): Tool
{
    return new class($name, $routes) implements Routable, Tool
    {
        public function __construct(private string $toolName, private array $toolRoutes) {}

        public function name(): string
        {
            return $this->toolName;
        }

        public function routes(): array
        {
            return $this->toolRoutes;
        }

        public function description(): string
        {
            return 'Descripción de '.$this->toolName;
        }

        public function schema(): array
        {
            return ['type' => 'object', 'properties' => (object) []];
        }

        public function execute(array $args): array
        {
            return [];
        }
    };
}

/** @param list<Tool> $tools */
function treeOf(array $tools, array $overrides = []): RoutingTree
{
    $registry = new ToolRegistry;
    foreach ($tools as $tool) {
        $registry->register($tool);
    }

    return new RoutingTree($registry, array_replace_recursive((array) config('routing'), $overrides));
}

it('routes every registered tool', function () {
    $unrouted = array_map(
        fn (Tool $tool): string => $tool->name(),
        array_filter(app(ToolRegistry::class)->all(), fn (Tool $tool): bool => ! $tool instanceof Routable || $tool->routes() === []),
    );

    expect(array_values($unrouted))->toBe([]);
});

it('has no problems in the shipped tree', function () {
    expect(RoutingTree::fromConfig(app(ToolRegistry::class))->problems(ToolRouter::AUTO_CONDITIONS))->toBe([]);
});

it('offers the real domains and hides dev by default', function () {
    $domains = array_keys(RoutingTree::fromConfig(app(ToolRegistry::class))->domains());

    expect($domains)->toContain('agenda', 'correo', 'lugares', 'conocimiento', 'memoria', 'sistema')
        ->not->toContain('dev', 'auto');
});

it('reports a route to an unknown domain or leaf', function () {
    $problems = treeOf([
        routedTool('a', ['salud']),
        routedTool('b', ['agenda.borrar']),
        routedTool('c', ['agenda']),
        routedTool('d', ['auto.nunca']),
    ])->problems(ToolRouter::AUTO_CONDITIONS);

    expect(implode("\n", $problems))
        ->toContain('names domain [salud]')
        ->toContain('names leaf [borrar]')
        ->toContain('must name a leaf of [agenda]')
        ->toContain('unknown auto condition');
});

it('reports a tool without Routable', function () {
    $plain = new class implements Tool
    {
        public function name(): string
        {
            return 'sin_ruta';
        }

        public function description(): string
        {
            return '';
        }

        public function schema(): array
        {
            return ['type' => 'object'];
        }

        public function execute(array $args): array
        {
            return [];
        }
    };

    $tree = treeOf([$plain]);

    expect($tree->unrouted())->toBe(['sin_ruta'])
        ->and($tree->problems([]))->toContain('Tool [sin_ruta] does not implement Routable, so it is sent on every turn.');
});

it('reports a leaf holding too many tools', function () {
    $tools = array_map(fn (int $i): Tool => routedTool("t{$i}", ['memoria']), range(1, 5));

    expect(implode("\n", treeOf($tools)->problems([])))->toContain('holds 5 tools (max 4)');
});

it('drops leaves and domains with no tools', function () {
    $tree = treeOf([routedTool('crear', ['agenda.crear'])]);

    expect(array_keys($tree->domains()))->toBe(['agenda'])
        ->and(array_keys($tree->leaves('agenda')))->toBe(['crear']);
});

it('builds dynamic leaves from the tools themselves', function () {
    $tree = treeOf([routedTool('flujo_resumen', ['flujo.flujo_resumen'])]);

    expect($tree->leaves('flujo'))->toBe(['flujo_resumen' => 'Descripción de flujo_resumen'])
        ->and($tree->domains()['flujo'])->toContain('Descripción de flujo_resumen');
});

it('resolves tools for leaves and whole domains', function () {
    $tree = treeOf([
        routedTool('buscar', ['correo.leer', 'correo.pedidos']),
        routedTool('leer', ['correo.leer']),
        routedTool('tracking', ['correo.pedidos']),
    ]);

    expect($tree->toolsFor(['correo.leer']))->toBe(['buscar', 'leer'])
        ->and($tree->toolsFor(['correo']))->toBe(['buscar', 'leer', 'tracking']);
});
