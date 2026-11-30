<?php

namespace App\Console\Commands;

use App\Models\Device;
use Illuminate\Console\Command;

/**
 * Lists the phones paired with Skynet.
 */
class DeviceList extends Command
{
    protected $signature = 'device:list {--all : Include revoked devices}';

    protected $description = 'List the phones paired with Skynet';

    public function handle(): int
    {
        $devices = Device::query()
            ->when(! $this->option('all'), fn ($query) => $query->whereNull('revoked_at'))
            ->orderBy('id')
            ->get();

        if ($devices->isEmpty()) {
            $this->info('No paired devices. Pair one with `php artisan device:pair`.');

            return self::SUCCESS;
        }

        $tz = (string) config('app.assistant_timezone');
        $this->table(
            ['ID', 'Name', 'Scopes', 'Paired', 'Last seen', 'Revoked'],
            $devices->map(fn (Device $device): array => [
                $device->id,
                $device->name,
                implode(', ', $device->scopes),
                $device->created_at?->setTimezone($tz)->format('Y-m-d H:i') ?? '',
                $device->last_seen_at?->setTimezone($tz)->format('Y-m-d H:i') ?? 'never',
                $device->revoked_at?->setTimezone($tz)->format('Y-m-d H:i') ?? '',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
