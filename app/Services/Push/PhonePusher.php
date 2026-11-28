<?php

namespace App\Services\Push;

use App\Jobs\DeliverDeferredPush;
use App\Models\Notification;
use App\Models\PushLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Sends an in-app notification to the phone within the notification budget:
 *
 * - urgent kinds (an event starting within the hour, "time to leave") always
 *   go out at once;
 * - everything else waits for the end of quiet hours, and is dropped from the
 *   phone (it stays in the app) once the daily cap is reached;
 * - each "No me sirve" tap on a kind in the last 30 days lowers its priority
 *   by one, down to ntfy's silent "min".
 */
class PhonePusher
{
    public function __construct(private readonly PushChannel $push) {}

    /**
     * @return string sent | deferred | dropped_cap
     *
     * @throws PushDeliveryException the push server failed (the caller retries)
     */
    public function deliver(int $notificationId, string $title, string $body, bool $deferred = false): string
    {
        $notification = Notification::query()->find($notificationId);
        $type = $notification !== null ? $notification->type : 'other';
        $userId = $notification !== null ? $notification->user_id : null;
        $now = CarbonImmutable::now();
        $urgent = in_array($type, self::listConfig('push.urgent_types'), true);
        $priority = $this->priority($type, $urgent);

        if (! $urgent && ! $deferred && ($until = self::quietUntil($now)) !== null) {
            $this->log($userId, $notificationId, $type, $title, 'deferred', $priority);
            DeliverDeferredPush::dispatch($notificationId, $title, $body)->delay($until);

            return 'deferred';
        }

        if (! $urgent && $this->sentToday($now) >= (int) config('push.daily_cap', 20)) {
            $this->log($userId, $notificationId, $type, $title, 'dropped_cap', $priority);

            return 'dropped_cap';
        }

        $token = Str::random(48);
        $base = rtrim((string) config('approvals.public_url', ''), '/');

        $this->push->send(new PushMessage(
            title: $title,
            body: $body,
            priority: $priority,
            tags: self::tags($type),
            actions: $base === '' ? [] : [['label' => 'No me sirve', 'url' => "{$base}/approvals/feedback/{$token}"]],
        ));

        $this->log($userId, $notificationId, $type, $title, 'sent', $priority, $token);

        return 'sent';
    }

    private function priority(string $type, bool $urgent): int
    {
        $base = $urgent ? PushMessage::PRIORITY_HIGH : PushMessage::PRIORITY_DEFAULT;

        $notUseful = PushLog::query()
            ->where('type', $type)
            ->where('feedback', PushLog::NOT_USEFUL)
            ->where('feedback_at', '>=', CarbonImmutable::now()->subDays(30))
            ->count();

        return max(1, $base - $notUseful);
    }

    private function sentToday(CarbonImmutable $now): int
    {
        $timezone = (string) config('app.assistant_timezone');

        return PushLog::query()
            ->where('status', 'sent')
            ->where('created_at', '>=', $now->setTimezone($timezone)->startOfDay()->utc())
            ->count();
    }

    /**
     * End of the current quiet window, or null outside it. "23:00-08:00"
     * spans midnight; an empty setting means no quiet hours.
     */
    public static function quietUntil(CarbonImmutable $now): ?CarbonImmutable
    {
        $window = trim((string) config('push.quiet_hours', ''));

        if (preg_match('/^(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})$/', $window, $m) !== 1) {
            return null;
        }

        $local = $now->setTimezone((string) config('app.assistant_timezone'));
        $start = $local->setTime((int) $m[1], (int) $m[2]);
        $end = $local->setTime((int) $m[3], (int) $m[4]);

        if ($start->equalTo($end)) {
            return null;
        }

        if ($start->lessThan($end)) {
            // Same-day window, e.g. 13:00-15:00.
            return $local->greaterThanOrEqualTo($start) && $local->lessThan($end) ? $end : null;
        }

        // Across midnight, e.g. 23:00-08:00.
        if ($local->greaterThanOrEqualTo($start)) {
            return $end->addDay();
        }

        return $local->lessThan($end) ? $end : null;
    }

    /**
     * @return list<string>
     */
    private static function tags(string $type): array
    {
        return match ($type) {
            'calendar_event' => ['calendar'],
            'package_update' => ['package'],
            'event_reminder' => ['bell'],
            'leave_alert' => ['runner'],
            default => [],
        };
    }

    /**
     * @return list<string>
     */
    private static function listConfig(string $key): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) config($key, '')))));
    }

    private function log(?int $userId, int $notificationId, string $type, string $title, string $status, int $priority, ?string $token = null): void
    {
        if ($userId === null) {
            return;
        }

        PushLog::create([
            'user_id' => $userId,
            'notification_id' => $notificationId,
            'type' => mb_substr($type, 0, 32),
            'title' => mb_substr($title, 0, 255),
            'status' => $status,
            'priority' => $priority,
            'token' => $token,
        ]);
    }
}
