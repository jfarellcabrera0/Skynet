<?php

namespace App\Console\Commands;

use App\Routing\DecisionEngine;
use App\Routing\ToolRouter;
use Illuminate\Console\Command;

/**
 * Routes one message against the live decision engine and prints what the
 * brain would get. For tuning criteria in config/routing.php: --raw shows
 * every question and Laya's probabilities.
 */
class RoutingTry extends Command
{
    protected $signature = 'routing:try {mensaje : The user message to route} {--raw : Print each Laya question and answer}';

    protected $description = 'Route a message with Laya and show the chosen leaves and tools';

    public function handle(): int
    {
        config(['routing.enabled' => true]);

        $recorder = new class(app(DecisionEngine::class)) implements DecisionEngine
        {
            /** @var list<array{answers: array<string, array<string, mixed>>}> */
            public array $log = [];

            public function __construct(private DecisionEngine $inner) {}

            public function decide(array $state, array $questions): array
            {
                $answers = $this->inner->decide($state, $questions);
                $this->log[] = ['answers' => $answers];

                return $answers;
            }
        };
        app()->instance(DecisionEngine::class, $recorder);

        $route = app(ToolRouter::class)->route((string) $this->argument('mensaje'));

        if ($this->option('raw')) {
            foreach ($recorder->log as $i => $call) {
                $this->line('<comment>call '.($i + 1).'</comment>');
                foreach ($call['answers'] as $question => $answer) {
                    $detail = isset($answer['probabilities']) && is_array($answer['probabilities'])
                        ? implode(' ', array_map(fn ($k, $v) => $k.'='.round((float) $v, 3), array_keys($answer['probabilities']), $answer['probabilities']))
                        : 'p(yes)='.round((float) ($answer['noul'] ?? 0), 3);
                    $this->line("  {$question}: ".($answer['choice'] ?? '').' '.$detail);
                }
            }
        }

        $this->line('<info>reason</info>   '.$route->reason);
        $this->line('<info>leaves</info>   '.($route->leaves === [] ? '—' : implode(', ', $route->leaves)));
        $this->line('<info>tools</info>    '.($route->tools === null ? '(all)' : ($route->tools === [] ? '(none)' : implode(', ', $route->tools))));

        if ($route->requests !== []) {
            $this->line('<info>requests</info> '.implode(' | ', $route->requests));
        }

        $this->line(sprintf('<info>laya</info>     %d call(s), %.0f ms', $route->decisionCalls, $route->decisionMs));

        return self::SUCCESS;
    }
}
