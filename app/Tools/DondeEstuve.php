<?php

namespace App\Tools;

use App\Location\Geo;
use App\Models\LocationPoint;
use App\Models\Place;
use App\Models\Trip;
use App\Models\User;
use App\Models\Visit;
use App\Tools\Contracts\DescribesCall;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Answers "¿dónde estuve el martes?" from the place graph: the visits and
 * trips between two local dates, plus where the phone is now when the range
 * includes today.
 */
class DondeEstuve implements DescribesCall, DescribesOutput, HasExampleArguments, Routable, Tool
{
    public function name(): string
    {
        return 'donde_estuve';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['lugares.historial', 'lugares.nombrar'];
    }

    public function outputSchema(): array
    {
        return Schema::object([
            'visitas' => Schema::list(Schema::object([
                'lugar' => Schema::string(),
                'lugar_id' => Schema::integer('Id del lugar, para nombrar_lugar'),
                'llegada' => Schema::string(),
                'salida' => Schema::string(),
                'minutos' => Schema::integer(),
            ])),
            'trayectos' => Schema::list(Schema::object([
                'de' => Schema::string(),
                'a' => Schema::string(),
                'salida' => Schema::string(),
                'llegada' => Schema::string(),
                'minutos' => Schema::integer(),
            ])),
            'ahora' => Schema::any('Dónde está ahora, si el periodo llega a hoy'),
            'nota' => Schema::string(),
        ], ['visitas', 'trayectos']);
    }

    public function describe(array $args): string
    {
        return 'Ver dónde estuviste del '.(is_string($args['desde'] ?? null) ? $args['desde'] : '').' al '.(is_string($args['hasta'] ?? null) ? $args['hasta'] : (is_string($args['desde'] ?? null) ? $args['desde'] : ''));
    }

    public function description(): string
    {
        return 'Consulta dónde estuvo el usuario (lugares, horas de llegada y salida, trayectos) entre dos fechas, '
            .'y dónde está ahora si el rango incluye hoy. Úsala para "¿dónde estuve el martes?", '
            .'"¿cuánto tardé en llegar a la oficina?" o "¿dónde estoy?". Fechas en formato YYYY-MM-DD.';
    }

    public function exampleArguments(): array
    {
        return ['desde' => CarbonImmutable::now((string) config('app.assistant_timezone'))->subDay()->toDateString(), 'hasta' => CarbonImmutable::now((string) config('app.assistant_timezone'))->toDateString()];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'desde' => ['type' => 'string', 'description' => 'Primer día, YYYY-MM-DD'],
                'hasta' => ['type' => 'string', 'description' => 'Último día incluido, YYYY-MM-DD; por defecto el mismo que desde'],
            ],
            'required' => ['desde'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        $timezone = (string) config('app.assistant_timezone');
        $from = self::date($args['desde'] ?? null, $timezone, 'desde');
        $to = isset($args['hasta']) && $args['hasta'] !== '' ? self::date($args['hasta'], $timezone, 'hasta') : $from;

        if ($to->lessThan($from)) {
            [$from, $to] = [$to, $from];
        }

        $start = $from->startOfDay();
        $end = $to->endOfDay();
        $user = User::query()->firstOrFail();
        $max = (int) config('location.tool_max_items', 40);

        $visits = Visit::query()
            ->with('place')
            ->where('user_id', $user->id)
            ->where('arrived_at', '<=', $end->utc())
            ->where('departed_at', '>=', $start->utc())
            ->orderBy('arrived_at')
            ->limit($max)
            ->get()
            ->map(fn (Visit $visit): array => [
                'lugar' => $visit->place->label(),
                'lugar_id' => $visit->place_id,
                'llegada' => $visit->arrived_at->setTimezone($timezone)->format('Y-m-d H:i'),
                'salida' => $visit->departed_at->setTimezone($timezone)->format('Y-m-d H:i'),
                'minutos' => intdiv($visit->duration_seconds, 60),
            ])
            ->all();

        $trips = Trip::query()
            ->with(['fromPlace', 'toPlace'])
            ->where('user_id', $user->id)
            ->whereBetween('departed_at', [$start->utc(), $end->utc()])
            ->orderBy('departed_at')
            ->limit($max)
            ->get()
            ->map(fn (Trip $trip): array => [
                'de' => $trip->fromPlace->label(),
                'a' => $trip->toPlace->label(),
                'salida' => $trip->departed_at->setTimezone($timezone)->format('Y-m-d H:i'),
                'llegada' => $trip->arrived_at->setTimezone($timezone)->format('Y-m-d H:i'),
                'minutos' => intdiv($trip->duration_seconds, 60),
            ])
            ->all();

        $result = ['visitas' => $visits, 'trayectos' => $trips];

        if ($end->greaterThanOrEqualTo(CarbonImmutable::now($timezone))) {
            $result['ahora'] = self::current($user, $timezone);
        }

        if ($visits === [] && $trips === [] && ! isset($result['ahora'])) {
            $result['nota'] = 'No hay datos de ubicación para esas fechas.';
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function current(User $user, string $timezone): ?array
    {
        $point = LocationPoint::query()->where('user_id', $user->id)->orderByDesc('recorded_at')->first();

        if ($point === null) {
            return null;
        }

        $place = Place::query()->where('user_id', $user->id)->get()
            ->first(fn (Place $p): bool => Geo::distance($point->lat, $point->lon, $p->lat, $p->lon) <= $p->radius_m);

        return [
            'lugar' => $place?->label(),
            'lugar_id' => $place?->id,
            'coordenadas' => [round($point->lat, 5), round($point->lon, 5)],
            'ultima_posicion' => $point->recorded_at->setTimezone($timezone)->format('Y-m-d H:i'),
        ];
    }

    private static function date(mixed $value, string $timezone, string $field): CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            throw new InvalidArgumentException("donde_estuve requires {$field} as YYYY-MM-DD.");
        }

        return CarbonImmutable::createFromFormat('Y-m-d', $value, $timezone) ?: throw new InvalidArgumentException("Invalid {$field}.");
    }
}
