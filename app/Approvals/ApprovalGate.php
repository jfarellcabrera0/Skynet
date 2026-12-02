<?php

namespace App\Approvals;

use App\Models\ActionAudit;
use App\Models\PendingAction;
use App\Models\User;
use App\Services\Push\PushChannel;
use App\Services\Push\PushMessage;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\Tool;
use App\Tools\ToolRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Every tool call from the orchestrator runs through here.
 *
 * Read and internal tools run straight away. An external tool runs only if
 * a settings pre-approval covers the call; otherwise it becomes a pending
 * action, the phone gets an approval request (with Approve / Reject buttons
 * when the approval URL is reachable), and the model is told to ask the
 * owner. The owner decides in chat (confirmar_accion, in a later turn) or
 * from the notification. Every external action is written to the audit log.
 */
class ApprovalGate
{
    private ?CarbonImmutable $turnStartedAt = null;

    private ?string $userMessage = null;

    private ?string $sessionId = null;

    // The registry is looked up lazily: it holds confirmar_accion, which
    // depends on this gate.
    public function __construct(private readonly PushChannel $push) {}

    /**
     * Marks the start of a chat turn. Approvals asked earlier can be decided
     * in it, but only on the strength of what the owner typed: the raw user
     * message of this turn, never text the model read from a tool.
     */
    public function beginTurn(?string $userMessage = null, ?string $sessionId = null): void
    {
        $this->turnStartedAt = CarbonImmutable::now();
        $this->userMessage = $userMessage;
        $this->sessionId = $sessionId;
    }

    public function userMessage(): ?string
    {
        return $this->userMessage;
    }

    public function sessionId(): ?string
    {
        return $this->sessionId;
    }

    public function turnStartedAt(): ?CarbonImmutable
    {
        return $this->turnStartedAt;
    }

    public static function effectOf(Tool $tool): Effect
    {
        return $tool instanceof DeclaresEffect ? $tool->effect() : Effect::Read;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function run(Tool $tool, array $args): array
    {
        if (self::effectOf($tool) !== Effect::External) {
            return $tool->execute($args);
        }

        $user = User::query()->firstOrFail();

        if (Preapprovals::allows($tool->name(), $args)) {
            return $this->execute($user, $tool, $args, 'preapproved', null);
        }

        return $this->ask($user, $tool, $args);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function ask(User $user, Tool $tool, array $args): array
    {
        // Refuse bad arguments before asking, rather than after approval.
        if (method_exists($tool, 'validate')) {
            $tool->validate($args);
        }

        $summary = $tool instanceof DeclaresEffect ? $tool->describe($args) : $tool->name();

        $action = PendingAction::create([
            'user_id' => $user->id,
            'tool' => $tool->name(),
            'arguments' => $args,
            'summary' => mb_substr($summary, 0, 500),
            'token' => Str::random(48),
            'session_id' => $this->sessionId,
            'status' => PendingAction::PENDING,
            'expires_at' => CarbonImmutable::now()->addMinutes((int) config('approvals.ttl_minutes', 120)),
        ]);

        $this->notify($action);

        return [
            'status' => 'pending_approval',
            'accion_id' => $action->id,
            'resumen' => $action->summary,
            'instrucciones' => 'Esta acción necesita la aprobación del usuario y NO se ha hecho todavía. '
                .'Explícale qué vas a hacer y pregúntale si lo confirma. Cuando responda, llama a confirmar_accion '
                .'con este accion_id. También puede aprobarla desde la notificación del móvil.',
        ];
    }

    /**
     * Decide a pending action. $via is chat or push.
     *
     * @return array<string, mixed>
     */
    public function decide(PendingAction $action, bool $approve, string $via): array
    {
        if ($action->status !== PendingAction::PENDING) {
            return ['error' => 'ya_decidida', 'estado' => $action->status];
        }

        $user = User::query()->findOrFail($action->user_id);
        $now = CarbonImmutable::now();

        if ($action->expires_at->lessThan($now)) {
            $action->update(['status' => 'expired', 'decided_at' => $now]);
            $this->audit($user, $action->tool, $action->arguments, 'expired', null, $action->id);

            return ['error' => 'caducada'];
        }

        if (! $approve) {
            $action->update(['status' => 'rejected', 'decided_via' => $via, 'decided_at' => $now]);
            $this->audit($user, $action->tool, $action->arguments, 'rejected_'.$via, null, $action->id);

            return ['status' => 'rechazada', 'resumen' => $action->summary];
        }

        $registry = app(ToolRegistry::class);

        if (! $registry->has($action->tool)) {
            $action->update(['status' => 'failed', 'decided_via' => $via, 'decided_at' => $now, 'result' => ['error' => 'unknown_tool']]);

            return ['error' => 'unknown_tool'];
        }

        $result = $this->execute($user, $registry->get($action->tool), $action->arguments, 'approved_'.$via, $action);

        if ($via === 'push') {
            $failed = isset($result['error']);

            try {
                $this->push->send(new PushMessage(
                    title: $failed ? 'No se pudo hacer' : 'Hecho',
                    body: $action->summary.($failed ? ' — '.json_encode($result['error'], JSON_UNESCAPED_UNICODE) : ''),
                    tags: [$failed ? 'warning' : 'white_check_mark'],
                ));
            } catch (\Throwable) {
                // The result is already in the audit log.
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    private function execute(User $user, Tool $tool, array $args, string $decision, ?PendingAction $action): array
    {
        try {
            $result = $tool->execute($args);
        } catch (\Throwable $e) {
            $result = ['error' => 'execution_failed', 'message' => mb_substr($e->getMessage(), 0, 300)];
        }

        $action?->update([
            'status' => isset($result['error']) ? 'failed' : 'done',
            'decided_via' => str_replace('approved_', '', $decision),
            'decided_at' => CarbonImmutable::now(),
            'result' => $result,
        ]);

        $this->audit($user, $tool->name(), $args, $decision, $result, $action?->id);

        return $result;
    }

    /**
     * @param  array<string, mixed>  $args
     * @param  array<string, mixed>|null  $result
     */
    private function audit(User $user, string $tool, array $args, string $decision, ?array $result, ?int $actionId): void
    {
        ActionAudit::create([
            'user_id' => $user->id,
            'pending_action_id' => $actionId,
            'tool' => $tool,
            'effect' => Effect::External->value,
            'arguments' => $args,
            'decision' => $decision,
            'result' => $result,
        ]);
    }

    private function notify(PendingAction $action): void
    {
        $base = rtrim((string) config('approvals.public_url', ''), '/');
        $actions = $base === '' ? [] : [
            ['label' => 'Aprobar', 'url' => "{$base}/approvals/{$action->token}/approve"],
            ['label' => 'Rechazar', 'url' => "{$base}/approvals/{$action->token}/reject"],
        ];

        try {
            $this->push->send(new PushMessage(
                title: '¿Lo hago?',
                body: $action->summary,
                priority: PushMessage::PRIORITY_HIGH,
                tags: ['question'],
                actions: $actions,
            ));
        } catch (\Throwable) {
            // Approving in chat still works without the push.
        }
    }
}
