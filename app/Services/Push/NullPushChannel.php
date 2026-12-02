<?php

namespace App\Services\Push;

/**
 * Push disabled (PUSH_DRIVER=null): notifications stay in-app only.
 */
class NullPushChannel implements PushChannel
{
    public function send(PushMessage $message): void {}
}
