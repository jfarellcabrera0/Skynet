<?php

namespace App\Workflows\Graph;

/**
 * The outcome of running (or dry-running) a workflow graph.
 *
 * status: done | stopped (a stop step ended it on purpose) | waiting_approval
 * (an external step that uses run-time data asked the user) | failed.
 * steps: one entry per executed or skipped tool call, in order, with its
 * path ("cada[2].leer" inside a loop), arguments, result and mode.
 */
final class RunResult
{
    public const DONE = 'done';

    public const STOPPED = 'stopped';

    public const FAILED = 'failed';

    public const WAITING = 'waiting_approval';

    /**
     * @param  list<array{path: string, id: string, tool: string, arguments: array<string, mixed>, result: array<string, mixed>, mode: string, description: string}>  $steps
     * @param  array{path: string, id: string, tool: string|null, error: string, message: string}|null  $failure
     * @param  array<string, mixed>  $outputs  step id => result (top level)
     */
    public function __construct(
        public readonly string $status,
        public readonly array $steps = [],
        public readonly ?string $message = null,
        public readonly ?array $failure = null,
        public readonly array $outputs = [],
    ) {}

    public function ok(): bool
    {
        return $this->status !== self::FAILED;
    }

    /**
     * When the run waits for a step's own approval, that step's pending
     * approval (status, accion_id, resumen, instrucciones), so the model asks
     * the user and calls confirmar_accion; else empty.
     *
     * @return array<string, mixed>
     */
    public function pendingApproval(): array
    {
        if ($this->status !== self::WAITING || $this->steps === []) {
            return [];
        }

        return array_intersect_key($this->steps[array_key_last($this->steps)]['result'], array_flip(['status', 'accion_id', 'resumen', 'instrucciones']));
    }

    /**
     * Compact form for the model: step results without the arguments.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'estado' => match ($this->status) {
                self::DONE => 'hecho',
                self::STOPPED => 'detenido',
                self::WAITING => 'esperando_aprobacion',
                default => 'fallido',
            },
            'mensaje' => $this->message,
            'pasos' => array_map(fn (array $s): array => array_filter([
                'paso' => $s['path'],
                'herramienta' => $s['tool'],
                'resultado' => $s['result'],
                'modo' => $s['mode'] === 'run' ? null : $s['mode'],
            ], fn (mixed $v): bool => $v !== null), $this->steps),
            'fallo' => $this->failure,
        ], fn (mixed $v): bool => $v !== null);
    }
}
