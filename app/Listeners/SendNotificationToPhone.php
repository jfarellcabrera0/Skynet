<?php

namespace App\Listeners;

use App\Events\NotificationCreated;
use App\Models\Notification;
use App\Services\Push\PushChannel;
use App\Services\Push\PushDeliveryException;
use App\Services\Push\PushMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Mirrors every in-app notification to the phone. Queued, so a slow or down
 * ntfy server never holds up the notification rules; a failed push is retried
 * a couple of times and then logged, never thrown back into the sweep.
 */
class SendNotificationToPhone implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 3;

    /** Seconds before each retry. */
    private const BACKOFF = [30, 120];

    public function __construct(private readonly PushChannel $push) {}

    /**
     * Skip the queue entirely when push is off.
     */
    public function shouldQueue(NotificationCreated $event): bool
    {
        return config('push.driver') !== 'null';
    }

    public function handle(NotificationCreated $event): void
    {
        $type = Notification::query()->whereKey($event->payload['id'])->value('type');

        $message = new PushMessage(
            title: $event->payload['title'],
            body: $event->payload['body'],
            priority: in_array($type, ['calendar_event', 'leave_alert'], true) ? PushMessage::PRIORITY_HIGH : PushMessage::PRIORITY_DEFAULT,
            tags: match ($type) {
                'calendar_event' => ['calendar'],
                'package_update' => ['package'],
                'event_reminder' => ['bell'],
                'leave_alert' => ['runner'],
                default => [],
            },
        );

        try {
            $this->push->send($message);
        } catch (PushDeliveryException $e) {
            $attempt = $this->attempts();

            if ($attempt < $this->tries) {
                $this->release(self::BACKOFF[$attempt - 1] ?? 120);

                return;
            }

            Log::warning('Push to phone failed', [
                'notification_id' => $event->payload['id'],
                'error' => $e->getMessage(),
            ]);
        }
    }
}
