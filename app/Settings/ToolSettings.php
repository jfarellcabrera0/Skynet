<?php

namespace App\Settings;

use App\Models\Setting;
use Illuminate\Support\Facades\Schema;

/**
 * Tool settings the owner changes from the phone (Ajustes → Herramientas):
 *
 * - Switched-off tools are never offered to the brain, and a call to one is
 *   refused, in every chat (web, phone, voice).
 * - Pre-approved tools skip the approval question for external actions,
 *   like a bare "tool" entry in APPROVALS_PREAPPROVED. The .env entries
 *   still apply; these only add to them.
 */
class ToolSettings
{
    private const DISABLED = 'tools.disabled';

    private const PREAPPROVED = 'approvals.preapproved';

    /** @return list<string> */
    public function disabled(): array
    {
        return $this->list(self::DISABLED);
    }

    public function isDisabled(string $tool): bool
    {
        return in_array($tool, $this->disabled(), true);
    }

    public function setEnabled(string $tool, bool $enabled): void
    {
        $this->toggle(self::DISABLED, $tool, ! $enabled);
    }

    /** @return list<string> */
    public function preapproved(): array
    {
        return $this->list(self::PREAPPROVED);
    }

    public function setPreapproved(string $tool, bool $preapproved): void
    {
        $this->toggle(self::PREAPPROVED, $tool, $preapproved);
    }

    /** @return list<string> */
    private function list(string $key): array
    {
        // Before the migration (or in a bare unit test) there are no settings.
        if (! Schema::hasTable('settings')) {
            return [];
        }

        $value = Setting::query()->where('key', $key)->value('value');
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        return is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [];
    }

    private function toggle(string $key, string $tool, bool $present): void
    {
        $items = array_values(array_diff($this->list($key), [$tool]));
        if ($present) {
            $items[] = $tool;
            sort($items);
        }

        Setting::query()->updateOrCreate(['key' => $key], ['value' => $items]);
    }
}
