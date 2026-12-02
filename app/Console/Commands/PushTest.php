<?php

namespace App\Console\Commands;

use App\Services\Push\PushChannel;
use App\Services\Push\PushDeliveryException;
use App\Services\Push\PushMessage;
use Illuminate\Console\Command;

/**
 * Sends one test notification, to check the phone setup end to end.
 */
class PushTest extends Command
{
    protected $signature = 'push:test {message? : Body of the test notification}';

    protected $description = 'Send a test notification to the phone';

    public function handle(PushChannel $push): int
    {
        if (config('push.driver') === 'null') {
            $this->warn('Push is off (PUSH_DRIVER=null). Set PUSH_DRIVER=ntfy to send to the phone.');

            return self::FAILURE;
        }

        $body = $this->argument('message');

        try {
            $push->send(new PushMessage(
                title: 'Skynet',
                body: is_string($body) && $body !== '' ? $body : 'Notificación de prueba. Si la ves, el aviso al móvil funciona.',
                tags: ['white_check_mark'],
            ));
        } catch (PushDeliveryException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Sent to topic "'.config('push.ntfy.topic').'".');

        return self::SUCCESS;
    }
}
