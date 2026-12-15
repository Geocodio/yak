<?php

namespace App\Jobs\Push;

use App\Enums\DeviceKind;
use App\Events\DesktopNotificationBroadcast;
use App\Models\Device;
use App\Models\User;
use App\Services\Threads\NeedsYouCount;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One notification to every Mac of one person. It runs after the surrounding transaction commits, so the needs-you number it reads is the committed one. A Mac whose broadcast fails is reported and the others still get theirs. The retries only cover a failing count: broadcasts are caught inside.
 */
class SendDesktopNotificationJob implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /**
     * @param  array{title: string, body: string, url: string, tag: string, event: string, kind: 'thread'|'account', id: ?string}  $push
     */
    public function __construct(public readonly int $userId, public readonly array $push)
    {
        $this->onQueue('default');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        $macs = Device::query()->where('user_id', $user->id)->where('kind', DeviceKind::Mac->value)->whereNull('revoked_at')->get();

        if ($macs->isEmpty()) {
            return;
        }

        $needsYouCount = NeedsYouCount::for($user);

        foreach ($macs as $mac) {
            try {
                event(new DesktopNotificationBroadcast($mac, $this->push, $needsYouCount));
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }
}
