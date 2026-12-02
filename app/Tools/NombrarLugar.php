<?php

namespace App\Tools;

use App\Approvals\Effect;
use App\Location\Geo;
use App\Models\LocationPoint;
use App\Models\Place;
use App\Models\User;
use App\Models\Visit;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use InvalidArgumentException;

/**
 * Names a place in the place graph ("esto es el gimnasio"). Without a
 * lugar_id it names where the owner is now, or the last place visited.
 * Internal effect: only Skynet's own memory changes.
 */
class NombrarLugar implements DeclaresEffect, DescribesOutput, HasExampleArguments, Routable, Tool
{
    public function name(): string
    {
        return 'nombrar_lugar';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['lugares.nombrar'];
    }

    public function outputSchema(): array
    {
        return Schema::object([
            'status' => Schema::string(),
            'lugar_id' => Schema::integer(),
            'nombre' => Schema::string(),
            'nombre_anterior' => Schema::string(nullable: true),
        ]);
    }

    public function description(): string
    {
        return 'Pone nombre a un lugar del historial de ubicaciones (p. ej. "esto es mi casa", "llama a este sitio Gimnasio"). '
            .'Sin lugar_id, nombra el lugar donde está el usuario ahora o el último que visitó. '
            .'lugar_id viene de donde_estuve.';
    }

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function describe(array $args): string
    {
        return 'Llamar «'.(is_string($args['nombre'] ?? null) ? $args['nombre'] : '').'» a un lugar';
    }

    public function exampleArguments(): array
    {
        return ['nombre' => 'Lugar de prueba'];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'nombre' => ['type' => 'string', 'description' => 'Nombre del lugar, p. ej. "Casa" o "Gimnasio"'],
                'lugar_id' => ['type' => 'integer', 'description' => 'Id del lugar, de donde_estuve; opcional'],
            ],
            'required' => ['nombre'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        $name = is_string($args['nombre'] ?? null) ? trim($args['nombre']) : '';

        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('nombrar_lugar requires a nombre of 1 to 100 characters.');
        }

        $user = User::query()->firstOrFail();
        $place = isset($args['lugar_id'])
            ? Place::query()->where('user_id', $user->id)->find((int) $args['lugar_id'])
            : $this->currentOrLast($user);

        if ($place === null) {
            return ['error' => 'lugar_no_encontrado'];
        }

        $previous = $place->name;
        $place->name = $name;
        $place->name_source = 'owner';
        $place->save();

        return ['status' => 'saved', 'lugar_id' => $place->id, 'nombre' => $name, 'nombre_anterior' => $previous];
    }

    private function currentOrLast(User $user): ?Place
    {
        $point = LocationPoint::query()->where('user_id', $user->id)->orderByDesc('recorded_at')->first();

        if ($point !== null) {
            $here = Place::query()->where('user_id', $user->id)->get()
                ->first(fn (Place $p): bool => Geo::distance($point->lat, $point->lon, $p->lat, $p->lon) <= $p->radius_m);

            if ($here !== null) {
                return $here;
            }
        }

        $visit = Visit::query()->where('user_id', $user->id)->orderByDesc('departed_at')->first();

        return $visit === null ? null : Place::query()->find($visit->place_id);
    }
}
