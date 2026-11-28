<?php

namespace App\Tools;

use App\Approvals\Effect;
use App\Services\Google\CalendarEventsWriter;
use App\Services\Google\GoogleApiException;
use App\Services\Google\GoogleTokenRefreshException;
use App\Tools\Contracts\DeclaresEffect;
use App\Tools\Contracts\Tool;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Creates an event in Google Calendar. External effect: the approval gate
 * asks the owner first unless a pre-approval covers the call.
 */
class CrearEvento implements DeclaresEffect, Tool
{
    public function __construct(private readonly CalendarEventsWriter $writer) {}

    public function name(): string
    {
        return 'crear_evento';
    }

    public function description(): string
    {
        return 'Crea un evento en el Google Calendar del usuario. Úsala cuando pida apuntar, añadir o crear un evento o cita '
            .'("apúntame cena con Ana el viernes a las 21"). inicio y fin en hora local, formato YYYY-MM-DDTHH:MM, '
            .'o YYYY-MM-DD para un evento de todo el día. Necesita la aprobación del usuario: si devuelve pending_approval, pídesela.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'titulo' => ['type' => 'string', 'description' => 'Título del evento'],
                'inicio' => ['type' => 'string', 'description' => 'Inicio, YYYY-MM-DDTHH:MM (hora local) o YYYY-MM-DD'],
                'fin' => ['type' => 'string', 'description' => 'Fin, mismo formato; por defecto una hora después (o el mismo día)'],
                'ubicacion' => ['type' => 'string', 'description' => 'Lugar, opcional'],
                'descripcion' => ['type' => 'string', 'description' => 'Notas, opcional'],
                'calendario' => ['type' => 'string', 'description' => 'Id del calendario; por defecto "primary"'],
            ],
            'required' => ['titulo', 'inicio'],
        ];
    }

    public function effect(): Effect
    {
        return Effect::External;
    }

    public function describe(array $args): string
    {
        try {
            $event = $this->normalise($args);
        } catch (InvalidArgumentException) {
            return 'Crear un evento en el calendario: '.mb_substr((string) json_encode($args, JSON_UNESCAPED_UNICODE), 0, 200);
        }

        $start = CarbonImmutable::parse($event['start'], $event['timezone'])->locale('es');
        assert($start instanceof CarbonImmutable);
        $when = $event['all_day'] ? $start->isoFormat('dddd D [de] MMMM') : $start->isoFormat('dddd D [de] MMMM [a las] HH:mm');
        $where = $event['location'] !== null ? ' en '.$event['location'] : '';

        return "Crear el evento «{$event['title']}» el {$when}{$where}";
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function execute(array $args): array
    {
        $event = $this->normalise($args);

        try {
            $created = $this->writer->create($event);
        } catch (GoogleTokenRefreshException) {
            return ['error' => 'google_not_connected'];
        } catch (GoogleApiException $e) {
            return str_contains($e->getMessage(), 'insufficient') || str_contains($e->getMessage(), '403')
                ? ['error' => 'calendar_write_not_granted', 'instrucciones' => 'El usuario debe volver a conectar Google en /connect para permitir crear eventos.']
                : ['error' => 'google_api_error'];
        }

        return ['status' => 'created', 'titulo' => $event['title'], 'inicio' => $event['start'], 'fin' => $event['end'], 'enlace' => $created['link']];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{title: string, start: string, end: string, all_day: bool, location: string|null, description: string|null, calendar: string, timezone: string}
     */
    private function normalise(array $args): array
    {
        $timezone = (string) config('app.assistant_timezone');
        $title = is_string($args['titulo'] ?? null) ? trim($args['titulo']) : '';

        if ($title === '') {
            throw new InvalidArgumentException('crear_evento requires a titulo.');
        }

        $startRaw = is_string($args['inicio'] ?? null) ? trim($args['inicio']) : '';
        $allDay = preg_match('/^\d{4}-\d{2}-\d{2}$/', $startRaw) === 1;

        if (! $allDay && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $startRaw) !== 1) {
            throw new InvalidArgumentException('crear_evento: inicio must be YYYY-MM-DDTHH:MM or YYYY-MM-DD.');
        }

        $start = CarbonImmutable::parse(str_replace(' ', 'T', $startRaw), $timezone);
        $endRaw = is_string($args['fin'] ?? null) ? trim($args['fin']) : '';
        $end = $endRaw !== '' ? CarbonImmutable::parse(str_replace(' ', 'T', $endRaw), $timezone) : null;

        if ($allDay) {
            // Google's all-day end date is exclusive.
            $end = ($end ?? $start)->startOfDay()->addDay();
        } else {
            $end ??= $start->addHour();
        }

        if (! $end->greaterThan($start)) {
            throw new InvalidArgumentException('crear_evento: fin must be after inicio.');
        }

        $text = fn (string $key, int $max): ?string => is_string($args[$key] ?? null) && trim($args[$key]) !== ''
            ? mb_substr(trim($args[$key]), 0, $max) : null;

        return [
            'title' => mb_substr($title, 0, 200),
            'start' => $allDay ? $start->toDateString() : $start->format('Y-m-d\TH:i:s'),
            'end' => $allDay ? $end->toDateString() : $end->format('Y-m-d\TH:i:s'),
            'all_day' => $allDay,
            'location' => $text('ubicacion', 200),
            'description' => $text('descripcion', 1000),
            'calendar' => $text('calendario', 200) ?? 'primary',
            'timezone' => $timezone,
        ];
    }
}
