<?php

namespace App\Console\Commands;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Settings\ToolSettings;
use App\Tools\ToolRegistry;
use Illuminate\Console\Command;

/**
 * Pre-approves an external tool from the PC (the confirmation for a request
 * made in the Android app), or takes a pre-approval back with --revoke.
 */
class ToolPreapprove extends Command
{
    protected $signature = 'tool:preapprove {tool : Tool name, e.g. crear_evento} {--revoke : Ask again before every call}';

    protected $description = 'Let an external tool run without asking each time (or ask again with --revoke)';

    public function handle(ToolRegistry $registry, ToolSettings $settings): int
    {
        $name = (string) $this->argument('tool');

        if (! $registry->has($name)) {
            $this->error("No tool named {$name}.");

            return self::FAILURE;
        }

        if (ApprovalGate::effectOf($registry->get($name)) !== Effect::External) {
            $this->error("{$name} doesn't affect others, so it never asks for approval.");

            return self::FAILURE;
        }

        $revoke = (bool) $this->option('revoke');
        $settings->setPreapproved($name, ! $revoke);
        $this->info($revoke ? "{$name} will ask for approval again." : "{$name} now runs without asking.");

        return self::SUCCESS;
    }
}
