<?php

namespace App\Http\Controllers\Api\App\Push;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateDevice;
use App\Http\Requests\Api\App\Push\UpdateLiveActivitiesRequest;
use App\Models\Device;
use App\Models\DeviceLiveActivity;
use App\Models\Thread;
use App\Services\Devices\ShortLockWait;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class LiveActivityController extends Controller
{
    /**
     * Replaces the set of threads this phone shows a Live Activity for. Ids the device's user cannot see add nothing, so every input answers 204.
     */
    public function update(UpdateLiveActivitiesRequest $request, ThreadAccess $access): Response
    {
        $device = AuthenticateDevice::device($request);
        $user = $device->user;

        $reported = Thread::query()->withoutGlobalScopes()->whereIn('public_id', $request->validated('threads'))->get();
        $threadIds = $reported
            ->filter(fn (Thread $thread): bool => $access->canSee($user, $thread))
            ->pluck('id');

        ShortLockWait::transaction(function () use ($device, $reported, $threadIds): void {
            // The device row serializes concurrent reports from one phone.
            Device::query()->whereKey($device->id)->lockForUpdate()->first();

            // The phone still shows a reported thread that its person can no longer see. That row stays, so the next update ends it.
            DeviceLiveActivity::query()->where('device_id', $device->id)->whereNotIn('thread_id', $reported->pluck('id'))->delete();

            // Rows the server started for the same thread keep their source and started_at: a duplicate is skipped, not an error.
            DeviceLiveActivity::query()->insertOrIgnore($threadIds->map(fn (int $threadId): array => [
                'device_id' => $device->id,
                'thread_id' => $threadId,
                'source' => 'app',
                'started_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());
        }, fn (): Throwable => new HttpException(503, 'Yak is busy with another request for this device. Try again in a few seconds.'));

        return response()->noContent();
    }
}
