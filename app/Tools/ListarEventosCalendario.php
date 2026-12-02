<?php

namespace App\Tools;

use App\Services\Google\CalendarEventsReader;
use App\Services\Google\GoogleTokenRefreshException;
use App\Tools\Contracts\DescribesCall;
use App\Tools\Contracts\DescribesOutput;
use App\Tools\Contracts\HasExampleArguments;
use App\Tools\Contracts\Routable;
use App\Tools\Contracts\Tool;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * First real tool (spec §6 contract {desde, hasta}): reads Google Calendar
 * through the CalendarEventsReader seam. A failed token refresh becomes a
 * structured google_not_connected error so the model can ask for a reconnect.
 */
class ListarEventosCalendario implements DescribesCall, DescribesOutput, HasExampleArguments, Routable, Tool
{
    private const MAX_EVENTS = 10;

    public function __construct(private readonly CalendarEventsReader $reader) {}

    public function name(): string
    {
        return 'listar_eventos_calendario';
    }

    /** Routing tree position (config/routing.php, docs/tool-routing.md). */
    public function routes(): array
    {
        return ['agenda.consultar', 'agenda.crear'];
    }

    public function outputSchema(): array
    {
        return Schema::object(['events' => Schema::list(Schema::object([
            'title' => Schema::string(),
            'start' => Schema::string(nullable: true),
            'end' => Schema::string(nullable: true),
            'all_day' => Schema::boolean(),
            'location' => Schema::string(nullable: true),
        ]))]);
    }

    public function describe(array $args): string
    {
        return 'Ver tu calendario del '.mb_substr(is_string($args['desde'] ?? null) ? $args['desde'] : '', 0, 16).' al '.mb_substr(is_string($args['hasta'] ?? null) ? $args['hasta'] : '', 0, 16);
    }

    public function description(): string
    {
        return 'Lists Google Calendar events between two datetimes. Use whenever the user asks about events, meetings or agenda for any period.';
    }

    public function exampleArguments(): array
    {
        $today = CarbonImmutable::now((string) config('app.assistant_timezone'))->startOfDay();

        return [
            'desde' => $today->toIso8601String(),
            'hasta' => $today->addDays(7)->toIso8601String(),
        ];
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'desde' => ['type' => 'string', 'description' => 'Range start, ISO8601 datetime'],
                'hasta' => ['type' => 'string', 'description' => 'Range end, ISO8601 datetime'],
            ],
            'required' => ['desde', 'hasta'],
        ];
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{events?: list<array{title: string, start: string|null, end: string|null, all_day: bool, location: string|null}>, error?: string}
     */
    public function execute(array $args): array
    {
        foreach (['desde', 'hasta'] as $key) {
            if (! isset($args[$key]) || ! is_string($args[$key])) {
                throw new InvalidArgumentException('listar_eventos_calendario requires datetime arguments desde and hasta.');
            }
        }

        $timezone = config('app.assistant_timezone');
        $from = CarbonImmutable::parse($args['desde'], $timezone);
        $to = CarbonImmutable::parse($args['hasta'], $timezone);

        try {
            $events = $this->reader->eventsBetween(
                $from->format(DATE_ATOM),
                $to->format(DATE_ATOM),
                self::MAX_EVENTS,
            );
        } catch (GoogleTokenRefreshException) {
            return ['error' => 'google_not_connected'];
        }

        // The Google id is for the life log, not the model: drop it to save context.
        $events = array_slice($events, 0, self::MAX_EVENTS);

        foreach ($events as $index => $event) {
            unset($event['id']);
            $events[$index] = $event;
        }

        return ['events' => $events];
    }
}
