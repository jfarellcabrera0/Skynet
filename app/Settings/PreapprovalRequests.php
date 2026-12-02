<?php

namespace App\Settings;

use App\Services\Push\PushChannel;
use App\Services\Push\PushDeliveryException;
use App\Services\Push\PushMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Turning on a pre-approval lets an external tool act on others without
 * asking, so the phone can't do it with its device token alone: a leaked
 * token must not be able to switch the approval gate off. The request waits
 * for a second confirmation, either the Approve button of a push (a one-time
 * token, like action approvals) or `php artisan tool:preapprove` on the PC.
 * Turning a pre-approval off needs no confirmation.
 */
class PreapprovalRequests
{
    private const TTL_MINUTES = 15;

    public function __construct(
        private readonly ToolSettings $settings,
        private readonly PushChannel $push,
    ) {}

    /**
     * Ask for confirmation of pre-approving $tool.
     *
     * @return 'push'|'pc' where the owner can confirm it
     */
    public function request(string $tool): string
    {
        $token = Str::random(48);
        Cache::put(self::key($token), $tool, now()->addMinutes(self::TTL_MINUTES));

        $base = rtrim((string) config('approvals.public_url'), '/');
        if ($base === '' || config('push.driver') === 'null') {
            return 'pc';
        }

        try {
            $this->push->send(new PushMessage(
                title: 'Permitir sin preguntar',
                body: "¿Dejar que Skynet use «{$tool}» sin pedirte permiso? Lo has pedido desde el móvil.",
                priority: PushMessage::PRIORITY_HIGH,
                tags: ['warning'],
                actions: [
                    ['label' => 'Permitir', 'url' => "{$base}/approvals/preapproval/{$token}/approve"],
                    ['label' => 'No', 'url' => "{$base}/approvals/preapproval/{$token}/reject"],
                ],
            ));
        } catch (PushDeliveryException $e) {
            Log::warning('Pre-approval push failed; confirm on the PC.', ['error' => $e->getMessage()]);

            return 'pc';
        }

        return 'push';
    }

    /** Settle a request from its push button. Null when the token is unknown, used or expired. */
    public function decide(string $token, bool $approve): ?string
    {
        $tool = Cache::pull(self::key($token));
        if (! is_string($tool)) {
            return null;
        }

        if ($approve) {
            $this->settings->setPreapproved($tool, true);
        }

        return $tool;
    }

    private static function key(string $token): string
    {
        return 'preapproval-request:'.hash('sha256', $token);
    }
}
