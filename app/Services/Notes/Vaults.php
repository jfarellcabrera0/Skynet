<?php

namespace App\Services\Notes;

/**
 * The Obsidian vaults Skynet knows about.
 *
 * - "skynet": Skynet's own memory vault, the only one it writes to
 *   (guardar_nota, daily notes). Created on first write.
 * - "main": the owner's personal vault (notes.vault_path), read-only.
 * - any extra read-only vaults from NOTES_EXTRA_VAULTS ("name=path;…").
 *
 * Read-only is enforced by design: only writablePath() is ever written, and
 * every write is checked to stay inside it. In Docker the personal vault is
 * also mounted :ro.
 */
final class Vaults
{
    public const SKYNET = 'skynet';

    public const MAIN = 'main';

    /**
     * @return list<array{name: string, path: string, writable: bool}>
     */
    public static function all(): array
    {
        $vaults = [
            ['name' => self::SKYNET, 'path' => self::writablePath(), 'writable' => true],
            ['name' => self::MAIN, 'path' => (string) config('notes.vault_path'), 'writable' => false],
        ];

        foreach (explode(';', (string) config('notes.extra_vaults', '')) as $entry) {
            [$name, $path] = array_pad(explode('=', $entry, 2), 2, '');
            $name = trim($name);
            $path = trim($path);

            if ($name === '' || $path === '' || in_array($name, [self::SKYNET, self::MAIN], true)) {
                continue;
            }

            $vaults[] = ['name' => mb_substr($name, 0, 32), 'path' => $path, 'writable' => false];
        }

        return $vaults;
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_map(fn (array $v): string => $v['name'], self::all());
    }

    public static function writablePath(): string
    {
        return (string) config('notes.skynet_vault_path');
    }

    /**
     * The vault an absolute (real) path lives in.
     *
     * @return array{name: string, path: string, writable: bool}|null
     */
    public static function containing(string $absolute): ?array
    {
        foreach (self::all() as $vault) {
            $root = realpath($vault['path']);

            if ($root === false) {
                continue;
            }

            $root = rtrim(str_replace('\\', '/', $root), '/');
            $candidate = str_replace('\\', '/', $absolute);

            if ($candidate === $root || str_starts_with($candidate, $root.'/')) {
                return [...$vault, 'path' => $root];
            }
        }

        return null;
    }
}
