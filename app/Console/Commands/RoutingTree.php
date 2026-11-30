<?php

namespace App\Console\Commands;

use App\Routing\RoutingTree as Tree;
use App\Routing\ToolRouter;
use App\Tools\ToolRegistry;
use Illuminate\Console\Command;

/**
 * Prints the routing tree with the tools in each leaf and checks it. Run it
 * after adding a tool (docs/tool-routing.md); it fails when the tree has a
 * problem, the same check RoutingTreeTest runs.
 */
class RoutingTree extends Command
{
    protected $signature = 'routing:tree';

    protected $description = 'Show the tool routing tree and check it for problems';

    public function handle(ToolRegistry $registry): int
    {
        $tree = Tree::fromConfig($registry);

        foreach ($tree->describe() as $domain => $node) {
            $this->line(sprintf('<info>%s</info>%s  <comment>%s</comment>', $domain, $node['disabled'] ? ' (disabled)' : '', $node['criteria']));

            if ($node['leaves'] === []) {
                $this->line('  └─ '.($node['tools'] === [] ? '(no tools)' : implode(', ', $node['tools'])));

                continue;
            }

            $last = array_key_last($node['leaves']);
            foreach ($node['leaves'] as $leaf => $leafNode) {
                $this->line(sprintf('  %s %s → %s  <comment>%s</comment>', $leaf === $last ? '└─' : '├─', $leaf, implode(', ', $leafNode['tools']), $leafNode['criteria']));
            }
        }

        $problems = $tree->problems(ToolRouter::AUTO_CONDITIONS);

        if ($problems === []) {
            $this->newLine();
            $this->info('No problems.');

            return self::SUCCESS;
        }

        $this->newLine();
        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }
}
