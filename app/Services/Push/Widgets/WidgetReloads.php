<?php

namespace App\Services\Push\Widgets;

use App\Enums\DeviceKind;
use App\Enums\PushTokenKind;
use App\Events\NeedsYouChangedBroadcast;
use App\Jobs\Push\CheckWidgetReloadsJob;
use App\Jobs\Push\SendWidgetReloadJob;
use App\Models\Device;
use App\Models\DevicePushToken;
use App\Services\Push\Apns\ApnsConfig;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Sends a widget reload push when what a person's widgets show has changed, at most once a minute per device, and nudges a person's Macs when their needs-you rows change.
 * A change inside a minute that already sent is covered by one delayed send at the minute's end.
 */
final class WidgetReloads
{
    private const int WINDOW_SECONDS = 60;

    private const int CHECK_DELAY_SECONDS = 10;

    public function __construct(private readonly ApnsConfig $config) {}

    /**
     * Many changes within 10 seconds make one check.
     */
    public function somethingChanged(): void
    {
        // An installation without a widget token or a Mac never queues a check. The query runs only while no check is pending.
        if (Cache::has('widget-reloads:check') || ! (DevicePushToken::query()->where('kind', PushTokenKind::Widget)->exists() || $this->liveMacs()->exists())) {
            return;
        }

        if (Cache::add('widget-reloads:check', true, self::CHECK_DELAY_SECONDS)) {
            CheckWidgetReloadsJob::dispatch()->delay(now()->addSeconds(self::CHECK_DELAY_SECONDS));
        }
    }

    /**
     * Compares what each widget-holding or Mac-holding person shows with what was last sent. A changed widget view starts widget reloads, and a changed set of needs-you rows nudges the person's Macs.
     */
    public function check(): void
    {
        $tokens = $this->config->isConfigured()
            ? DevicePushToken::query()->deliverable()->where('kind', PushTokenKind::Widget)->with('device.user')->get()
                ->groupBy(fn (DevicePushToken $token): int => (int) $token->device?->user_id)
            : collect();
        $macs = $this->liveMacs()->with('user')->get()->groupBy('user_id');

        foreach ($tokens->keys()->merge($macs->keys())->unique() as $userId) {
            $user = $tokens->get($userId)?->first()?->device?->user ?? $macs->get($userId)?->first()?->user;

            if ($user === null) {
                continue;
            }

            $snapshot = WidgetFingerprint::snapshot($user);

            if ($tokens->has($userId) && $this->isNew("widget-reloads:state:{$user->id}", $snapshot['widget'])) {
                foreach ($tokens->get($userId) as $token) {
                    $this->send($token);
                }
            }

            if ($macs->has($userId) && $this->isNew("needs-you-nudges:state:{$user->id}", $snapshot['needsYou'])) {
                foreach ($macs->get($userId) as $mac) {
                    $this->nudge($mac);
                }
            }
        }
    }

    /**
     * Whether the fingerprint differs from the one last seen under the key. It stores the new one.
     */
    private function isNew(string $key, string $fingerprint): bool
    {
        if (Cache::get($key) === $fingerprint) {
            return false;
        }

        Cache::put($key, $fingerprint, now()->addDays(7));

        return true;
    }

    /**
     * A failing broadcast is reported and never stops the check of the next person.
     */
    private function nudge(Device $mac): void
    {
        try {
            event(new NeedsYouChangedBroadcast($mac));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @return Builder<Device>
     */
    private function liveMacs(): Builder
    {
        return Device::query()->where('kind', DeviceKind::Mac->value)->whereNull('revoked_at');
    }

    public function send(DevicePushToken $token): void
    {
        $device = $token->device_id;
        $now = now()->getTimestamp();

        if (Cache::add("widget-reloads:window:{$device}", $now, self::WINDOW_SECONDS)) {
            Cache::put("widget-reloads:sent:{$device}", $now, now()->addDay());
            SendWidgetReloadJob::dispatch($token->id, false);

            return;
        }

        $secondsLeft = max(1, self::WINDOW_SECONDS - ($now - (int) Cache::get("widget-reloads:window:{$device}", $now)));

        if (Cache::add("widget-reloads:pending:{$device}", true, $secondsLeft)) {
            SendWidgetReloadJob::dispatch($token->id, true, $now)->delay(now()->addSeconds($secondsLeft));
        }
    }

    /**
     * A delayed send that ran late, after a newer send already went out, has nothing left to say.
     */
    public function isDelayedSendStale(DevicePushToken $token, int $queuedAt): bool
    {
        return (int) Cache::get("widget-reloads:sent:{$token->device_id}", 0) > $queuedAt;
    }

    public function openWindowForDelayedSend(DevicePushToken $token): void
    {
        Cache::put("widget-reloads:sent:{$token->device_id}", now()->getTimestamp(), now()->addDay());
        Cache::put("widget-reloads:window:{$token->device_id}", now()->getTimestamp(), self::WINDOW_SECONDS);
        Cache::forget("widget-reloads:pending:{$token->device_id}");
    }
}
