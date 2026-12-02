<?php

namespace App\Jobs;

use App\Services\Push\PhonePusher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * A push held back by quiet hours, delivered when they end (still subject
 * to the daily cap).
 */
class DeliverDeferredPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(
        public readonly int $notificationId,
        public readonly string $title,
        public readonly string $body,
    ) {}

    public function handle(PhonePusher $pusher): void
    {
        $pusher->deliver($this->notificationId, $this->title, $this->body, deferred: true);
    }
}
