<?php

namespace App\DailyNotes;

use App\Models\Observation;
use App\Models\Place;
use App\Models\Reminder;
use App\Models\Trip;
use App\Models\User;
use App\Models\Visit;
use App\Observations\Collectors\CalendarCollector;
use App\Observations\Collectors\ConversationCollector;
use App\Observations\Collectors\GmailCollector;
use App\Services\Brain\ChatModel;
use App\Services\Notes\SkynetVault;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Nightly consolidation: turns one day of the life log into notes in
 * Skynet's vault.
 *
 * - Daily/YYYY-MM-DD.md: events, places and trips, reminders sent, what was
 *   asked in chat, and (optionally) a short summary by the local brain.
 * - Lugares/<name>.md for each place visited that day, with its totals.
 *
 * Every note lists the ids of the rows it came from in its frontmatter, so
 * a wrong line can be traced back. Rewriting a day is safe: the vault's git
 * history keeps the previous text.
 */
class DailyNoteWriter
{
    public function __construct(
        private readonly SkynetVault $vault,
        private readonly ChatModel $model,
    ) {}

    /**
     * @return array{path: string, places: int, committed: bool}
     */
    public function write(User $user, CarbonImmutable $day): array
    {
        $timezone = (string) config('app.assistant_timezone');
        $day = $day->setTimezone($timezone)->startOfDay();
        $start = $day->utc();
        $end = $day->endOfDay()->utc();

        $events = $this->events($user, $start, $end);
        $visits = Visit::query()->with('place')->where('user_id', $user->id)
            ->where('arrived_at', '<=', $end)->where('departed_at', '>=', $start)
            ->orderBy('arrived_at')->get();
        $trips = Trip::query()->with(['fromPlace', 'toPlace'])->where('user_id', $user->id)
            ->whereBetween('departed_at', [$start, $end])->orderBy('departed_at')->get();
        $messages = Observation::query()->where('user_id', $user->id)
            ->where('source', ConversationCollector::NAME)
            ->where('kind', 'user_message')
            ->whereBetween('occurred_at', [$start, $end])
            ->orderBy('occurred_at')->get();
        $emails = Observation::query()->where('user_id', $user->id)
            ->where('source', GmailCollector::NAME)
            ->whereBetween('occurred_at', [$start, $end])
            ->orderBy('occurred_at')->get();
        $tools = $this->toolsUsed($user, $start, $end);
        $reminders = Reminder::query()->where('user_id', $user->id)->where('status', Reminder::SENT)
            ->whereBetween('sent_at', [$start, $end])->orderBy('sent_at')->get();

        $sections = [
            'Agenda' => $events->map(fn (Observation $e): string => '- '.self::eventLine($e, $timezone))->all(),
            'Dónde estuve' => $visits->map(fn (Visit $v): string => sprintf(
                '- %s–%s [[%s]] (%s)',
                $v->arrived_at->setTimezone($timezone)->format('H:i'),
                $v->departed_at->setTimezone($timezone)->format('H:i'),
                self::placeNoteName($v->place),
                self::duration($v->duration_seconds),
            ))->all(),
            'Trayectos' => $trips->map(fn (Trip $t): string => sprintf(
                '- %s [[%s]] → %s [[%s]] (%s, %.1f km)',
                $t->departed_at->setTimezone($timezone)->format('H:i'),
                self::placeNoteName($t->fromPlace),
                $t->arrived_at->setTimezone($timezone)->format('H:i'),
                self::placeNoteName($t->toPlace),
                self::duration($t->duration_seconds),
                $t->distance_m / 1000,
            ))->all(),
            'Avisos enviados' => $reminders->map(fn (Reminder $r): string => '- '.$r->title.': '.$r->body)->all(),
            'Correo' => $emails->take((int) config('daily_notes.max_emails', 15))
                ->map(fn (Observation $e): string => sprintf(
                    '- %s %s — %s',
                    $e->occurred_at->setTimezone($timezone)->format('H:i'),
                    Str::limit(self::oneLine((string) ($e->payload['from'] ?? '')), 60),
                    Str::limit(self::oneLine((string) ($e->payload['subject'] ?? '')), 100),
                ))->all(),
            'Conversaciones' => $messages->take((int) config('daily_notes.max_messages', 15))
                ->map(fn (Observation $m): string => sprintf(
                    '- %s %s',
                    $m->occurred_at->setTimezone($timezone)->format('H:i'),
                    Str::limit(self::oneLine((string) ($m->payload['content'] ?? '')), 140),
                ))->all(),
        ];

        if ($tools !== []) {
            $sections['Conversaciones'][] = '- Herramientas usadas: '.implode(', ', $tools);
        }

        $summary = $this->summary($day, $sections);

        $frontmatter = [
            'type' => 'daily',
            'date' => $day->toDateString(),
            'generated_by' => 'skynet',
            'observations' => $events->pluck('id')->merge($emails->pluck('id'))->merge($messages->pluck('id'))->values()->all(),
            'visits' => $visits->pluck('id')->all(),
            'trips' => $trips->pluck('id')->all(),
        ];

        $localized = $day->locale('es');
        assert($localized instanceof CarbonImmutable);
        $body = '# '.ucfirst($localized->isoFormat('dddd D [de] MMMM [de] YYYY'))."\n\n";

        if ($summary !== null) {
            $body .= $summary."\n\n";
        }

        foreach ($sections as $title => $lines) {
            if ($lines !== []) {
                $body .= "## {$title}\n\n".implode("\n", $lines)."\n\n";
            }
        }

        if (collect($sections)->flatten()->isEmpty()) {
            $body .= "_Sin datos para este día._\n";
        }

        $path = 'Daily/'.$day->toDateString().'.md';
        $this->vault->put($path, self::frontmatter($frontmatter).rtrim($body)."\n");

        $places = $visits->pluck('place')->merge($trips->pluck('fromPlace'))->merge($trips->pluck('toPlace'))
            ->unique('id')->values();

        foreach ($places as $place) {
            $this->writePlace($user, $place, $timezone);
        }

        $committed = $this->vault->commit('Daily note '.$day->toDateString());

        return ['path' => $path, 'places' => $places->count(), 'committed' => $committed];
    }

    /**
     * Calendar events on the day: the latest version of each subject, not
     * retracted or cancelled.
     *
     * @return Collection<int, Observation>
     */
    private function events(User $user, CarbonImmutable $start, CarbonImmutable $end): Collection
    {
        $latest = Observation::query()->selectRaw('max(id)')->where('user_id', $user->id)
            ->where('source', CalendarCollector::NAME)->groupBy('subject_key');

        return Observation::query()->whereIn('id', $latest)
            ->where('kind', 'event')
            ->whereNull('retracted_at')
            ->whereBetween('occurred_at', [$start, $end])
            ->orderBy('occurred_at')
            ->get();
    }

    /**
     * @return list<string>
     */
    private function toolsUsed(User $user, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $names = [];

        $replies = Observation::query()->where('user_id', $user->id)
            ->where('source', ConversationCollector::NAME)->where('kind', 'assistant_message')
            ->whereBetween('occurred_at', [$start, $end])->get();

        foreach ($replies as $reply) {
            foreach ((array) ($reply->payload['tool_trace'] ?? []) as $call) {
                $name = is_array($call) ? ($call['name'] ?? $call['tool'] ?? null) : null;

                if (is_string($name)) {
                    $names[$name] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * One short paragraph by the local brain, or null when off or failing.
     *
     * @param  array<string, array<int, string>>  $sections
     */
    private function summary(CarbonImmutable $day, array $sections): ?string
    {
        if (! (bool) config('daily_notes.summary', true) || collect($sections)->flatten()->isEmpty()) {
            return null;
        }

        $facts = collect($sections)
            ->filter(fn (array $lines): bool => $lines !== [])
            ->map(fn (array $lines, string $title): string => $title.":\n".implode("\n", $lines))
            ->implode("\n\n");

        try {
            $reply = $this->model->chat([
                [
                    'role' => 'system',
                    'content' => 'Escribe un resumen de 2 o 3 frases, en español y en segunda persona, del día descrito. '
                        .'Usa solo los datos dados; no inventes nada. Sin listas ni títulos.',
                ],
                ['role' => 'user', 'content' => Str::limit($day->toDateString()."\n\n".$facts, 3000)],
            ]);
        } catch (\Throwable) {
            return null;
        }

        $text = trim(preg_replace('/<think>.*?<\/think>/s', '', $reply['content']) ?? '');

        return $text === '' ? null : Str::limit($text, 800);
    }

    private function writePlace(User $user, Place $place, string $timezone): void
    {
        $recent = Visit::query()->where('user_id', $user->id)->where('place_id', $place->id)
            ->orderByDesc('arrived_at')->limit(10)->get();

        $lines = [
            '# '.$place->label(),
            '',
            '- Visitas: '.$place->visit_count,
            '- Tiempo total: '.self::duration($place->total_seconds),
            '- Primera vez: '.$place->first_seen_at->setTimezone($timezone)->format('Y-m-d'),
            '- Última vez: '.$place->last_seen_at->setTimezone($timezone)->format('Y-m-d'),
        ];

        if ($place->address !== null) {
            $lines[] = '- Dirección: '.$place->address;
        }

        $lines[] = sprintf('- Coordenadas: %.5f, %.5f', $place->lat, $place->lon);
        $lines[] = '';
        $lines[] = '## Visitas recientes';
        $lines[] = '';

        foreach ($recent as $visit) {
            $date = $visit->arrived_at->setTimezone($timezone)->format('Y-m-d');
            $lines[] = sprintf('- [[%s]] %s–%s', $date, $visit->arrived_at->setTimezone($timezone)->format('H:i'),
                $visit->departed_at->setTimezone($timezone)->format('H:i'));
        }

        $this->vault->put('Lugares/'.self::placeNoteName($place).'.md', self::frontmatter([
            'type' => 'place',
            'place_id' => $place->id,
            'generated_by' => 'skynet',
        ]).implode("\n", $lines)."\n");
    }

    public static function placeNoteName(Place $place): string
    {
        $name = $place->name !== null ? $place->name : 'Lugar '.$place->id;

        // Two places can share a geocoded name: keep their notes apart.
        if ($place->name !== null && Place::query()->where('user_id', $place->user_id)->where('name', $place->name)->count() > 1) {
            $name .= ' ('.$place->id.')';
        }

        // Obsidian file names can't contain these.
        return trim(preg_replace('/[\\\\\/:*?"<>|#^\[\]]+/', ' ', $name) ?? 'Lugar '.$place->id) ?: 'Lugar '.$place->id;
    }

    private static function eventLine(Observation $event, string $timezone): string
    {
        $title = (string) ($event->payload['title'] ?? 'Evento');
        $time = (bool) ($event->payload['all_day'] ?? false) ? 'Todo el día' : $event->occurred_at->setTimezone($timezone)->format('H:i');
        $location = $event->payload['location'] ?? null;

        return $time.' '.$title.(is_string($location) && $location !== '' ? ' ('.$location.')' : '');
    }

    private static function duration(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);

        return $minutes < 60 ? "{$minutes} min" : sprintf('%d h %02d min', intdiv($minutes, 60), $minutes % 60);
    }

    private static function oneLine(string $text): string
    {
        return trim(preg_replace('/\s+/', ' ', $text) ?? '');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function frontmatter(array $data): string
    {
        $lines = ['---'];

        foreach ($data as $key => $value) {
            $lines[] = $key.': '.(is_array($value) ? '['.implode(', ', $value).']' : $value);
        }

        return implode("\n", $lines)."\n---\n\n";
    }
}
