<?php

namespace App\Console\Commands;

use App\Models\Device;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Revokes a paired phone's token. The row stays, marked revoked.
 */
class DeviceRevoke extends Command
{
    protected $signature = 'device:revoke {id : Device id from device:list}';

    protected $description = 'Revoke a paired phone; its token stops working at once';

    public function handle(): int
    {
        $device = Device::query()->find($this->argument('id'));

        if ($device === null) {
            $this->error('No device with id '.$this->argument('id').'.');

            return self::FAILURE;
        }

        if ($device->isRevoked()) {
            $this->info('"'.$device->name.'" was already revoked.');

            return self::SUCCESS;
        }

        $device->update(['revoked_at' => CarbonImmutable::now()]);
        $this->info('Revoked "'.$device->name.'". Pair it again with `php artisan device:pair` to restore access.');

        return self::SUCCESS;
    }
}
