<?php

namespace App\Tools;

use App\Approvals\ApprovalGate;
use App\Approvals\Effect;
use App\Models\PendingAction;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use InvalidArgumentException;

/**
 * Records the owner's answer to an approval request made in an earlier turn.
 *
 * The model's call alone is never the approval. An approval only counts
 * when, in this turn:
 *  - the action was asked for in an earlier turn of the same session;
 *  - the owner's own message is a clear yes ("sí", "vale", "adelante"…),
 *    so text the model read from an email or web page can't approve it;
 *  - it is the latest pending action of the session, so a bare "sí" can't
 *    approve an older request the owner isn't looking at.
 * Rejecting is always allowed. The phone buttons are the other way to approve.
 */
class ConfirmarAccion implements DeclaresEffect, DescribesOutput, Routable, Tool
{
    public function __construct(private readonly ApprovalGate $gate) {}

    public function name(): string
    {
        return 'confirmar_accion';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['auto.aprobacion_pendiente'];
    }

    public function outputSchema(): array
    {
        return Schema::any('El resultado de la acción aprobada, o su estado');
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

        if ($action->status !== PendingAction::PENDING) {
            return ['error' => 'ya_decidida', 'estado' => $action->status];
        }

        if ($args['aprobar'] && ! $this->ownerApproved($action)) {
            return ['error' => 'aprobacion_no_valida',
                'instrucciones' => 'No se ha aprobado. Pide al usuario que confirme con un "sí" claro a esta acción '
                    .'(«'.$action->summary.'»), o que use el botón Aprobar de la notificación del móvil.'];
        }

        return $this->gate->decide($action, $args['aprobar'], 'chat');
    }

    private function ownerApproved(PendingAction $action): bool
    {
        $session = $this->gate->sessionId();

        if ($action->session_id !== null && $action->session_id !== $session) {
            return false;
        }

        $latest = PendingAction::query()
            ->where('user_id', $action->user_id)
            ->where('status', PendingAction::PENDING)
            ->when($action->session_id === null,
                fn ($query) => $query->whereNull('session_id'),
                fn ($query) => $query->where('session_id', $action->session_id))
            ->orderByDesc('id')
            ->value('id');

        return $latest === $action->id && self::isAffirmative((string) $this->gate->userMessage());
    }

    /**
     * A short, unambiguous yes typed by the owner.
     */
    public static function isAffirmative(string $message): bool
    {
        $text = mb_strtolower(trim(preg_replace('/[¡!¿?.,;:]+/u', ' ', $message) ?? ''));
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        if ($text === '' || mb_strlen($text) > 40 || preg_match('/\b(no|nada|espera|cancela)\b/u', $text) === 1) {
            return false;
        }

        return preg_match('/^(s[ií]|vale|ok|okay|adelante|hazlo|confirmo|confirmado|de acuerdo|claro|perfecto|yes|dale|venga)(\b.*)?$/u', $text) === 1;
    }
}
