<?php

namespace App\Services\Push;

/**
 * Seam for delivering notifications to the phone. Bound in AppServiceProvider
 * by `push.driver`; tests bind Tests\Support\FakePushChannel.
 */
interface PushChannel
{
    /**
     * @throws PushDeliveryException the push server is unreachable or refused the message
     */
    public function send(PushMessage $message): void;
}
