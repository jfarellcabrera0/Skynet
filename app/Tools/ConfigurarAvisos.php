<?php

namespace App\Tools;

use App\Approvals\Effect;
use App\Models\ReminderRule;
use App\Models\User;
use App\Reminders\EventCategory;
use App\Reminders\ReminderPlanner;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use InvalidArgumentException;

/**
 * Stores the owner's correction to reminder lead times ("avísame de las bodas
 * un mes antes") as a rule, then re-plans so upcoming events follow it.
 * Internal effect: it only changes Skynet's own schedule.
 */
class ConfigurarAvisos implements DeclaresEffect, DescribesOutput, HasExampleArguments, Routable, Tool
{
    public function __construct(private readonly ReminderPlanner $planner) {}

    public function name(): string
    {
        return 'configurar_avisos';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['agenda.avisos'];
    }

    public function outputSchema(): array
    {
        return Schema::object([
            'status' => Schema::string(),
            'patron' => Schema::string(),
            'dias_antes' => Schema::list(Schema::integer()),
            'avisos_reprogramados' => Schema::integer(),
        ]);
    }

    public function description(): string
    {
        $categories = implode(', ', array_map(fn (EventCategory $c): string => $c->value, EventCategory::cases()));

        return 'Cambia con cuántos días de antelación se avisa de eventos del calendario. '
            .'Úsala cuando el usuario pida avisos antes o después para un tipo de evento o un evento concreto '
            .'(p. ej. "avísame de las bodas un mes antes", "recuérdame el dentista dos días antes"). '
            ."patron es una categoría ({$categories}) o una palabra del título del evento. "
            .'dias_antes vacío desactiva los avisos de ese patrón.';
    }

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function describe(array $args): string
    {
        return 'Cambiar los avisos de «'.(is_string($args['patron'] ?? null) ? $args['patron'] : '').'»';
    }

    public function exampleArguments(): array
    {
        return ['patron' => 'dentista', 'dias_antes' => [7, 1]];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'patron' => [
                    'type' => 'string',
                    'description' => 'Categoría o palabra del título, p. ej. "boda" o "dentista"',
                ],
                'dias_antes' => [
                    'type' => 'array',
                    'items' => ['type' => 'integer'],
                    'description' => 'Días antes del evento en que avisar, p. ej. [30, 7, 1]; 0 = el mismo día',
                ],
            ],
            'required' => ['patron', 'dias_antes'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        $pattern = is_string($args['patron'] ?? null) ? trim($args['patron']) : '';

        if ($pattern === '' || mb_strlen($pattern) > 100) {
            throw new InvalidArgumentException('configurar_avisos requires a patron of 1 to 100 characters.');
        }

        $days = $args['dias_antes'] ?? null;

        if (! is_array($days)) {
            throw new InvalidArgumentException('configurar_avisos requires dias_antes as a list of integers.');
        }

        $max = (int) config('reminders.max_days_before', 365);
        $clean = [];

        foreach ($days as $day) {
            if (! is_int($day) && ! (is_string($day) && ctype_digit($day))) {
                throw new InvalidArgumentException('dias_antes must contain whole numbers of days.');
            }

            $day = (int) $day;

            if ($day < 0 || $day > $max) {
                throw new InvalidArgumentException("dias_antes must be between 0 and {$max}.");
            }

            $clean[] = $day;
        }

        $clean = array_values(array_unique($clean));
        rsort($clean);

        if (count($clean) > (int) config('reminders.max_reminders_per_rule', 5)) {
            throw new InvalidArgumentException('Too many reminders for one rule.');
        }

        $user = User::query()->firstOrFail();

        ReminderRule::create(['user_id' => $user->id, 'pattern' => $pattern, 'days_before' => $clean]);
        $planned = $this->planner->plan($user);

        return [
            'status' => 'saved',
            'patron' => $pattern,
            'dias_antes' => $clean,
            'avisos_reprogramados' => $planned['created'],
        ];
    }
}
