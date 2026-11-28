<?php

use App\DailyNotes\DailyNoteWriter;
use App\Models\Observation;
use App\Models\User;
use App\Observations\CollectorRegistry;
use App\Observations\CollectorRunner;
use App\Services\Gmail\GmailMessagesReader;
use App\Services\Ollama\EmbeddingProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeEmbeddingProvider;
use Tests\Support\FakeGmailMessagesReader;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->gmail = new FakeGmailMessagesReader;
    $this->gmail->searchHandler = fn (): array => [
        ['id' => 'm1', 'from' => 'Ana <ana@example.com>', 'subject' => 'Cena el viernes', 'snippet' => str_repeat('x', 500), 'date' => 'Tue, 01 Dec 2026 10:15:00 +0100'],
        ['id' => 'm2', 'from' => 'Banco', 'subject' => 'Extracto', 'snippet' => 'Su extracto', 'date' => null],
    ];
    app()->instance(GmailMessagesReader::class, $this->gmail);
});

it('records sender, subject and a short snippet of new mail, never the body, once', function () {
    $collector = app(CollectorRegistry::class)->get('gmail');

    $first = app(CollectorRunner::class)->run($collector, $this->user);
    $second = app(CollectorRunner::class)->run($collector, $this->user);

    $email = Observation::query()->where('subject_key', 'gmail:m1')->sole();

    expect($first->created)->toBe(2)
        ->and($second->created)->toBe(0)
        ->and($this->gmail->calls[0]['query'])->toContain('-in:spam')
        ->and(array_keys($email->payload))->toBe(['id', 'from', 'subject', 'snippet'])
        ->and(mb_strlen($email->payload['snippet']))->toBe(200)
        ->and($email->occurred_at->utc()->format('Y-m-d H:i'))->toBe('2026-12-01 09:15')
        ->and(collect($this->gmail->calls)->pluck('op')->unique()->all())->toBe(['search']);
});

it('lists the day\'s mail in the daily note', function () {
    config(['app.assistant_timezone' => 'Europe/Madrid', 'daily_notes.summary' => false, 'notes.skynet_vault_git' => false,
        'notes.skynet_vault_path' => $vault = storage_path('framework/testing/gm_vault_'.uniqid())]);
    app()->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    app(CollectorRunner::class)->run(app(CollectorRegistry::class)->get('gmail'), $this->user);

    app(DailyNoteWriter::class)->write($this->user, CarbonImmutable::parse('2026-12-01', 'Europe/Madrid'));

    expect(File::get($vault.'/Daily/2026-12-01.md'))->toContain("## Correo\n\n- 10:15 Ana <ana@example.com> — Cena el viernes");

    File::deleteDirectory($vault);
});
