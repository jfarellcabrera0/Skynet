<?php

namespace App\Tools;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\PendingAction;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\Tool;
use InvalidArgumentException;

/**
 * Records the owner's answer to an approval request made in an earlier turn.
 *
 * Only actions asked for before the current turn can be decided, so the
 * model can never approve an action in the same turn it proposed it: the
 * owner must have answered in a message of their own.
 */
class ConfirmarAccion implements DeclaresEffect, Tool
{
    public function __construct(private readonly ApprovalGate $gate) {}

    public function name(): string
    {
        return 'confirmar_accion';
    }

    public function description(): string
    {
        return 'Registra la respuesta del usuario a una acción pendiente de aprobación (status pending_approval). '
            .'Llámala SOLO cuando el usuario haya respondido claramente sí o no a esa acción en su último mensaje. '
            .'aprobar=true si dijo que sí, false si dijo que no.';
    }

    public function effect(): Effect
    {
        return Effect::Internal;
    }

    public function describe(array $args): string
    {
        return 'Registrar la respuesta a una acción pendiente';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'accion_id' => ['type' => 'integer', 'description' => 'El accion_id devuelto con pending_approval'],
                'aprobar' => ['type' => 'boolean', 'description' => 'true si el usuario aprueba, false si la rechaza'],
            ],
            'required' => ['accion_id', 'aprobar'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        if (! is_int($args['accion_id'] ?? null) || ! is_bool($args['aprobar'] ?? null)) {
            throw new InvalidArgumentException('confirmar_accion requires an integer accion_id and a boolean aprobar.');
        }

        $action = PendingAction::query()->find($args['accion_id']);

        if ($action === null) {
            return ['error' => 'accion_no_encontrada'];
        }

        $turn = $this->gate->turnStartedAt();

        if ($turn === null || $action->created_at === null || ! $action->created_at->lessThan($turn)) {
            return ['error' => 'esperando_respuesta_del_usuario',
                'instrucciones' => 'Pregunta al usuario y espera su respuesta antes de confirmar.'];
        }

        return $this->gate->decide($action, $args['aprobar'], 'chat');
    }
}
