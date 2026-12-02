<?php

namespace Tests\Support;

use App\Services\Push\PushChannel;
use App\Services\Push\PushDeliveryException;
use App\Services\Push\PushMessage;

class FakePushChannel implements PushChannel
{
    /** @var list<PushMessage> */
    public array $sent = [];

    public function __construct(public bool $unavailable = false) {}

    public function send(PushMessage $message): void
    {
        if ($this->unavailable) {
            throw new PushDeliveryException('ntfy unreachable: connection refused');
        }

        $this->sent[] = $message;
    }
}
