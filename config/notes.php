<?php

$path = function (mixed $value, string $default): string {
    $value = is_string($value) && $value !== '' ? $value : $default;

    // Relative paths are relative to the project root.
    return preg_match('#^([A-Za-z]:)?[/\\\\]#', $value) === 1 ? $value : base_path($value);
};

return [

    // The owner's personal Obsidian vault: read-only for Skynet (indexed for
    // buscar_notas, never written). Gitignored for privacy.
    'vault_path' => $path(env('NOTES_VAULT_PATH'), 'main_obsidian'),

    // Skynet's own memory vault: the only vault it writes to (guardar_nota,
    // daily notes). Gitignored too; created on first write.
    'skynet_vault_path' => $path(env('SKYNET_VAULT_PATH'), 'skynet_memory'),

    // Keep Skynet's vault under local git (no remote), so regenerated notes
    // never lose their previous text.
    'skynet_vault_git' => (bool) env('SKYNET_VAULT_GIT', true),

    // More read-only vaults, as "name=/path;other=/path".
    'extra_vaults' => env('NOTES_EXTRA_VAULTS', ''),

    // Chunk budget for a note with no ## headers (fits embed + num_ctx, D3).
    'chunk_chars' => (int) env('NOTES_CHUNK_CHARS', 1500),

    // Recall bounds for the read-only buscar_notas tool (Slice 2).
    'top_k' => (int) env('NOTES_TOP_K', 3),
    'char_cap' => (int) env('NOTES_CHAR_CAP', 500),

];
