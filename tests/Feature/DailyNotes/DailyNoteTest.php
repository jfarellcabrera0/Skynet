<?php

use App\DailyNotes\DailyNoteWriter;
use App\Models\NoteIndex;
use App\Models\Place;
use App\Models\Trip;
use App\Models\User;
use App\Models\Visit;
use App\Observations\ObservationData;
use App\Observations\ObservationStore;
use App\Services\Brain\ChatModel;
use App\Services\Ollama\EmbeddingProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeEmbeddingProvider;

beforeEach(function () {
    config(['app.assistant_timezone' => 'Europe/Madrid', 'daily_notes.summary' => false]);
    app()->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    $this->vault = storage_path('framework/testing/skynet_vault_'.uniqid());
    config(['notes.skynet_vault_path' => $this->vault]);
    $this->user = User::factory()->create();
    $this->day = CarbonImmutable::parse('2026-12-01', 'Europe/Madrid');

    $store = app(ObservationStore::class);
    $store->record($this->user, new ObservationData('calendar', 'event', 'gcal:1',
        CarbonImmutable::parse('2026-12-01 18:00', 'Europe/Madrid'),
        ['title' => 'Dentista', 'start' => '2026-12-01T18:00:00+01:00', 'all_day' => false, 'location' => 'Clínica Sol']));
    $store->record($this->user, new ObservationData('calendar', 'event', 'gcal:2',
        CarbonImmutable::parse('2026-12-02 10:00', 'Europe/Madrid'), ['title' => 'Mañana no']));
    $store->record($this->user, new ObservationData('conversations', 'user_message', 'message:1',
        CarbonImmutable::parse('2026-12-01 09:15', 'Europe/Madrid'), ['role' => 'user', 'content' => "¿Qué tengo\nhoy?"]));
    $store->record($this->user, new ObservationData('conversations', 'assistant_message', 'message:2',
        CarbonImmutable::parse('2026-12-01 09:16', 'Europe/Madrid'),
        ['role' => 'assistant', 'content' => 'Dentista a las 18:00', 'tool_trace' => [['name' => 'listar_eventos_calendario']]]));

    $place = fn (string $name, float $lat): Place => Place::create([
        'user_id' => $this->user->id, 'lat' => $lat, 'lon' => 2.17, 'radius_m' => 120, 'name' => $name,
        'name_source' => 'owner', 'first_seen_at' => now(), 'last_seen_at' => now(), 'visit_count' => 1, 'total_seconds' => 3600,
    ]);
    $home = $place('Casa', 41.38);
    $office = $place('Oficina', 41.40);
    $at = fn (string $time): CarbonImmutable => CarbonImmutable::parse('2026-12-01 '.$time, 'Europe/Madrid')->utc();
    $v1 = Visit::create(['user_id' => $this->user->id, 'place_id' => $home->id, 'arrived_at' => $at('07:00'), 'departed_at' => $at('08:30'), 'duration_seconds' => 5400, 'point_count' => 40]);
    $v2 = Visit::create(['user_id' => $this->user->id, 'place_id' => $office->id, 'arrived_at' => $at('09:00'), 'departed_at' => $at('13:00'), 'duration_seconds' => 14400, 'point_count' => 100]);
    Trip::create(['user_id' => $this->user->id, 'from_visit_id' => $v1->id, 'to_visit_id' => $v2->id, 'from_place_id' => $home->id,
        'to_place_id' => $office->id, 'departed_at' => $at('08:30'), 'arrived_at' => $at('09:00'), 'duration_seconds' => 1800, 'distance_m' => 2400]);
});

afterEach(function () {
    File::deleteDirectory($this->vault);
});

it('writes the day into Skynet\'s vault with traceable frontmatter, and indexes it', function () {
    $result = app(DailyNoteWriter::class)->write($this->user, $this->day);
    $note = File::get($this->vault.'/Daily/2026-12-01.md');

    expect($result['path'])->toBe('Daily/2026-12-01.md')
        ->and($result['places'])->toBe(2)
        ->and($note)->toContain("type: daily\ndate: 2026-12-01")
        ->and($note)->toContain('visits: [')
        ->and($note)->toContain('# Martes 1 de diciembre de 2026')
        ->and($note)->toContain('- 18:00 Dentista (Clínica Sol)')
        ->and($note)->not->toContain('Mañana no')
        ->and($note)->toContain('- 09:00–13:00 [[Oficina]] (4 h 00 min)')
        ->and($note)->toContain('- 08:30 [[Casa]] → 09:00 [[Oficina]] (30 min, 2.4 km)')
        ->and($note)->toContain('- 09:15 ¿Qué tengo hoy?')
        ->and($note)->toContain('Herramientas usadas: listar_eventos_calendario')
        ->and(File::get($this->vault.'/Lugares/Oficina.md'))->toContain('[[2026-12-01]] 09:00–13:00')
        ->and(NoteIndex::query()->where('vault', 'skynet')->where('path', 'Daily/2026-12-01.md')->exists())->toBeTrue();
});

it('commits every rewrite to the vault\'s local git history', function () {
    app(DailyNoteWriter::class)->write($this->user, $this->day);
    $second = app(DailyNoteWriter::class)->write($this->user, $this->day->addDay());

    $log = Process::path($this->vault)->run(['git', 'log', '--oneline'])->output();

    expect($second['committed'])->toBeTrue()
        ->and($log)->toContain('Daily note 2026-12-01')
        ->and($log)->toContain('Daily note 2026-12-02');
});

it('adds a summary from the local brain, and writes the note without it when the brain fails', function () {
    config(['daily_notes.summary' => true, 'notes.skynet_vault_git' => false]);
    $model = new class implements ChatModel
    {
        public bool $down = false;

        public function chat(array $messages, array $tools = []): array
        {
            if ($this->down) {
                throw new RuntimeException('down');
            }

            return ['content' => '<think>x</think>Fuiste a la oficina y luego al dentista.', 'tool_calls' => []];
        }
    };
    app()->instance(ChatModel::class, $model);

    app(DailyNoteWriter::class)->write($this->user, $this->day);
    expect(File::get($this->vault.'/Daily/2026-12-01.md'))->toContain("\nFuiste a la oficina y luego al dentista.\n");

    $model->down = true;
    app(DailyNoteWriter::class)->write($this->user, $this->day);
    expect(File::get($this->vault.'/Daily/2026-12-01.md'))->not->toContain('Fuiste a la oficina')
        ->toContain('## Agenda');
});

it('writes a placeholder for an empty day and runs from the command', function () {
    $this->artisan('daily-note:write', ['date' => '2026-11-20'])->assertSuccessful();

    expect(File::get($this->vault.'/Daily/2026-11-20.md'))->toContain('_Sin datos para este día._');
});
