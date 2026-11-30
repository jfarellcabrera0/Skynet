<?php

namespace App\Tools;

use App\Models\User;
use App\Tools\Contracts\DescribesCall;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Transit\DestinationResolver;
use App\Transit\TravelEstimator;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * "¿Cuánto tardo a la oficina?" / "¿A qué hora salgo para llegar a las 9?".
 * Uses the owner's own trip history first, then the local trip planner.
 */
class PlanificarRuta implements DescribesCall, DescribesOutput, HasExampleArguments, Routable, Tool
{
    public function __construct(
        private readonly DestinationResolver $resolver,
        private readonly TravelEstimator $estimator,
    ) {}

    public function name(): string
    {
        return 'planificar_ruta';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['lugares.ruta'];
    }

    public function outputSchema(): array
    {
        return Schema::object([
            'origen' => Schema::string(),
            'destino' => Schema::string(),
            'minutos' => Schema::number(),
            'fuente' => Schema::string(),
            'detalle' => [],
            'llegar_a' => Schema::string(),
            'salir_a' => Schema::string('Hora a la que salir, si se pidió una hora de llegada'),
            'margen_minutos' => Schema::integer(),
        ], ['origen', 'destino', 'minutos', 'fuente']);
    }

    public function describe(array $args): string
    {
        $arrive = is_string($args['llegar_a'] ?? null) ? $args['llegar_a'] : null;
        $when = match (true) {
            $arrive === null => '',
            preg_match('/\d{2}:\d{2}$/', $arrive) === 1 => ' para llegar a las '.substr($arrive, -5),
            default => ' para llegar a tiempo ('.$arrive.')',
        };

        return 'Calcular cuánto se tarda en llegar a '.(is_string($args['destino'] ?? null) ? $args['destino'] : '').$when;
    }

    public function description(): string
    {
        return 'Calcula cuánto se tarda en llegar a un sitio y a qué hora hay que salir. '
            .'Úsala para "¿cuánto tardo a la oficina?", "¿a qué hora salgo para llegar al dentista a las 18:00?". '
            .'destino: un lugar conocido (casa, oficina…), una dirección o "lat,lon". origen: por defecto donde está el usuario. '
            .'llegar_a: hora local YYYY-MM-DDTHH:MM, opcional.';
    }

    public function exampleArguments(): array
    {
        return ['destino' => 'casa', 'llegar_a' => CarbonImmutable::now((string) config('app.assistant_timezone'))->addDay()->setTime(9, 0)->format('Y-m-d\TH:i')];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'destino' => ['type' => 'string', 'description' => 'Lugar, dirección o "lat,lon"'],
                'origen' => ['type' => 'string', 'description' => 'Opcional; por defecto la ubicación actual'],
                'llegar_a' => ['type' => 'string', 'description' => 'Hora de llegada deseada, YYYY-MM-DDTHH:MM; opcional'],
            ],
            'required' => ['destino'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        if (! is_string($args['destino'] ?? null) || trim($args['destino']) === '') {
            throw new InvalidArgumentException('planificar_ruta requires a destino.');
        }

        $timezone = (string) config('app.assistant_timezone');
        $user = User::query()->firstOrFail();

        $arriveBy = null;

        if (is_string($args['llegar_a'] ?? null) && trim($args['llegar_a']) !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', trim($args['llegar_a'])) !== 1) {
                throw new InvalidArgumentException('llegar_a must be YYYY-MM-DDTHH:MM.');
            }

            $arriveBy = CarbonImmutable::parse(str_replace(' ', 'T', trim($args['llegar_a'])), $timezone);
        }

        $to = $this->resolver->resolve($user, $args['destino']);

        if ($to === null) {
            return ['error' => 'destino_desconocido',
                'instrucciones' => 'No conozco ese sitio. Pide una dirección, o que el usuario lo nombre con nombrar_lugar cuando esté allí.'];
        }

        $from = is_string($args['origen'] ?? null) && trim($args['origen']) !== ''
            ? $this->resolver->resolve($user, $args['origen'])
            : $this->resolver->current($user);

        if ($from === null) {
            return ['error' => 'origen_desconocido', 'instrucciones' => 'No sé dónde está el usuario; pregúntale el origen.'];
        }

        $estimate = $this->estimator->estimate($user, $from['lat'], $from['lon'], $to['lat'], $to['lon'], $arriveBy);
        $buffer = (int) config('transit.leave_buffer_minutes', 5);

        $result = [
            'origen' => $from['name'],
            'destino' => $to['name'],
            'minutos' => $estimate['minutes'],
            'fuente' => match ($estimate['source']) {
                'learned' => 'tus trayectos anteriores',
                'planner' => 'planificador de transporte',
                default => 'estimación aproximada',
            },
            'detalle' => $estimate['detail'],
        ];

        if ($arriveBy !== null) {
            $depart = ($estimate['depart_at'] ?? $arriveBy->subMinutes($estimate['minutes']))->subMinutes($buffer);
            $result['llegar_a'] = $arriveBy->format('Y-m-d H:i');
            $result['salir_a'] = $depart->setTimezone($timezone)->format('Y-m-d H:i');
            $result['margen_minutos'] = $buffer;
        }

        return $result;
    }
}
