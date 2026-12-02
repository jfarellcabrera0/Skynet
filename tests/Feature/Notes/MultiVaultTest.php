<?php

use App\Models\NoteIndex;
use App\Models\User;
use App\Services\Notes\NotesIndexerService;
use App\Services\Notes\Vaults;
use App\Services\Ollama\EmbeddingProvider;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeEmbeddingProvider;

beforeEach(function () {
    app()->bind(EmbeddingProvider::class, FakeEmbeddingProvider::class);
    User::factory()->create();

    $base = storage_path('framework/testing/vaults_'.uniqid());
    $this->main = $base.'/main';
    $this->skynet = $base.'/skynet';
    $this->work = $base.'/work';
    $this->base = $base;

    File::ensureDirectoryExists($this->main);
    File::ensureDirectoryExists($this->work);
    File::put($this->main.'/colas.md', "## Colas\nRedis y colas de trabajo");
    File::put($this->work.'/okr.md', "## Colas\nObjetivos del trimestre para colas");

    config([
        'notes.vault_path' => $this->main,
        'notes.skynet_vault_path' => $this->skynet,
        'notes.extra_vaults' => 'trabajo='.$this->work.';skynet=/ignored;bad',
    ]);
});

afterEach(function () {
    File::deleteDirectory($this->base);
});

it('lists skynet (writable), main and extra vaults (read-only), ignoring bad entries', function () {
    expect(Vaults::all())->toBe([
        ['name' => 'skynet', 'path' => $this->skynet, 'writable' => true],
        ['name' => 'main', 'path' => $this->main, 'writable' => false],
        ['name' => 'trabajo', 'path' => $this->work, 'writable' => false],
    ]);
});

it('indexes every existing vault, tagging each chunk with its vault', function () {
    app(NotesIndexerService::class)->index();

    expect(NoteIndex::query()->orderBy('vault')->pluck('vault', 'path')->all())
        ->toBe(['colas.md' => 'main', 'okr.md' => 'trabajo']);
});

it('writes guardar_nota only into the Skynet vault and indexes it there', function () {
    $result = app(ToolRegistry::class)->get('guardar_nota')->execute(['title' => 'Lo aprendido', 'body' => '## Colas\nUsar Horizon']);

    expect($result)->toBe(['status' => 'saved', 'path' => 'lo-aprendido.md'])
        ->and(File::exists($this->skynet.'/lo-aprendido.md'))->toBeTrue()
        ->and(File::exists($this->main.'/lo-aprendido.md'))->toBeFalse()
        ->and(NoteIndex::query()->where('path', 'lo-aprendido.md')->value('vault'))->toBe('skynet');
});

it('filters buscar_notas by vault and rejects unknown vaults', function () {
    app(NotesIndexerService::class)->index();
    $tool = app(ToolRegistry::class)->get('buscar_notas');

    $all = $tool->execute(['tema' => 'colas']);
    $work = $tool->execute(['tema' => 'colas', 'vault' => 'trabajo']);

    expect(collect($all['results'])->pluck('vault')->unique()->sort()->values()->all())->toBe(['main', 'trabajo'])
        ->and(collect($work['results'])->pluck('vault')->unique()->all())->toBe(['trabajo'])
        ->and($tool->execute(['tema' => 'colas', 'vault' => 'otro']))->toBe(['error' => 'unknown_vault']);
});

it('gitignores the Skynet vault', function () {
    exec('git check-ignore skynet_memory/Daily/2026-12-01.md', $output, $status);

    expect($status)->toBe(0);
});
