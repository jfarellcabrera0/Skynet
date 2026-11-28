<?php

namespace App\Services\Notes;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;

/**
 * Writes generated notes into Skynet's own vault, and keeps the vault under
 * local git (no remote) so a regenerated note never loses its previous text.
 */
class SkynetVault
{
    public function __construct(private readonly NotesIndexerService $indexer) {}

    /**
     * Write (or overwrite) a note at a vault-relative path and re-index it.
     *
     * @return string the absolute path written
     */
    public function put(string $relative, string $content): string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');

        if ($relative === '' || str_contains($relative, '..') || ! str_ends_with($relative, '.md')
            || str_starts_with($relative, '.obsidian/') || str_starts_with($relative, '.git/')) {
            throw new InvalidArgumentException("Refusing to write {$relative} into the Skynet vault.");
        }

        $root = $this->root();
        $absolute = $root.'/'.$relative;

        File::ensureDirectoryExists(dirname($absolute));

        $real = realpath(dirname($absolute));

        if ($real === false || ! str_starts_with(str_replace('\\', '/', $real).'/', $root.'/')) {
            throw new InvalidArgumentException("{$relative} resolves outside the Skynet vault.");
        }

        File::put($absolute, $content);
        $this->indexer->indexFile($absolute);

        return $absolute;
    }

    /**
     * Commit everything that changed in the vault. Skipped (false) when git
     * isn't available or turned off; never throws.
     */
    public function commit(string $message): bool
    {
        if (! (bool) config('notes.skynet_vault_git', true)) {
            return false;
        }

        $root = $this->root();

        try {
            if (! File::isDirectory($root.'/.git')) {
                $init = Process::path($root)->run(['git', 'init', '--quiet']);

                if ($init->failed()) {
                    return false;
                }
            }

            Process::path($root)->run(['git', 'add', '--all']);

            $commit = Process::path($root)->run([
                'git', '-c', 'user.name=Skynet', '-c', 'user.email=skynet@localhost',
                'commit', '--quiet', '--no-gpg-sign', '-m', $message,
            ]);

            return $commit->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    private function root(): string
    {
        $path = Vaults::writablePath();
        File::ensureDirectoryExists($path);

        return rtrim(str_replace('\\', '/', (string) realpath($path)), '/');
    }
}
