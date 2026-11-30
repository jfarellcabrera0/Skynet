<?php

namespace App\Tools;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\User;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use App\Workflows\WorkflowRecorder;
use InvalidArgumentException;

/**
 * Saves the last multi-tool turn as a reusable workflow, after the owner
 * said yes to "¿Quieres que lo guarde como flujo…?".
 */
class GuardarFlujo implements DeclaresEffect, DescribesOutput, Routable, Tool
{
    public function __construct(
        private readonly WorkflowRecorder $recorder,
        private readonly ApprovalGate $gate,
    ) {}

    public function name(): string
    {
        return 'guardar_flujo';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['auto.oferta_flujo_pendiente'];
    }

    public function outputSchema(): array
    {
        return Schema::any();
    }

    public function description(): string
    {
        return 'Guarda como flujo reutilizable las herramientas usadas en el último turno. Llámala SOLO si el usuario '
            .'acaba de aceptar "¿Quieres que lo guarde como flujo…?". nombre: corto, p. ej. "tiempo_a_oficina". '
            .'parametros: los valores concretos del turno que deben poder cambiar, con su nombre, '
            .'p. ej. {"destino": "Oficina"}; vacío si siempre es igual.';
    }

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function describe(array $args): string
    {
        return 'Guardar el flujo «'.(is_string($args['nombre'] ?? null) ? $args['nombre'] : '').'»';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'nombre' => ['type' => 'string', 'description' => 'Nombre corto del flujo'],
                'descripcion' => ['type' => 'string', 'description' => 'Qué hace, en una frase'],
                'parametros' => ['type' => 'object', 'description' => 'nombre del parámetro => valor concreto usado en el turno'],
            ],
            'required' => ['nombre', 'descripcion'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        if (! is_string($args['nombre'] ?? null) || trim($args['nombre']) === '') {
            throw new InvalidArgumentException('guardar_flujo requires a nombre.');
        }

        $parameters = is_array($args['parametros'] ?? null) ? $args['parametros'] : [];

        return $this->recorder->save(
            User::query()->firstOrFail(),
            $this->gate->sessionId(),
            $args['nombre'],
            is_string($args['descripcion'] ?? null) ? $args['descripcion'] : '',
            $parameters,
        );
    }
}
