<?php

namespace App\Services\Push\Desktop;

use App\Enums\DeviceKind;
use App\Events\NeedsYouChangedBroadcast;
use App\Jobs\Push\NudgeNeedsYouJob;
use App\Models\Device;
use App\Models\User;
use App\Services\Threads\NeedsYouCount;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Nudges a person's Macs when their needs-you number changes. Many changes within a few seconds make one check, and a person whose number did not change gets nothing. Toggles do not apply: the menu bar number is always kept fresh.
 */
final class NeedsYouNudges
{
    private const int CHECK_DELAY_SECONDS = 3;

    private const string CHECK_KEY = 'needs-you-nudges:check';

    public function somethingChanged(): void
    {
        if (! Cache::add(self::CHECK_KEY, true, 60)) {
            return;
        }

        if (! Device::query()->where('kind', DeviceKind::Mac->value)->whereNull('revoked_at')->exists()) {
            Cache::forget(self::CHECK_KEY);

            return;
        }

        NudgeNeedsYouJob::dispatch()->delay(now()->addSeconds(self::CHECK_DELAY_SECONDS));
    }

    public function run(): void
    {
        // A change after this point schedules the next check.
        Cache::forget(self::CHECK_KEY);

        User::query()
            ->whereHas('devices', fn ($devices) => $devices->where('kind', DeviceKind::Mac->value)->whereNull('revoked_at'))
            ->each(function (User $user): void {
                try {
                    $count = NeedsYouCount::for($user);
                    $key = "needs-you-nudges:count:{$user->id}";

                    if (Cache::get($key) === $count) {
                        return;
                    }

                    Cache::put($key, $count, now()->addDays(7));

                    foreach ($user->devices()->where('kind', DeviceKind::Mac->value)->whereNull('revoked_at')->get() as $mac) {
                        event(new NeedsYouChangedBroadcast($mac));
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
    }
}
