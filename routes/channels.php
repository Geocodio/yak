<?php

use App\Enums\DeviceKind;
use App\Http\Resources\PersonRefData;
use App\Models\Device;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Broadcast;

/*
 * A thread's channels are open to whoever may see the thread. A missing
 * thread and a hidden thread answer the same way: no.
 */
Broadcast::channel('thread.{threadPublicId}', function (User $user, string $threadPublicId): bool {
    $thread = Thread::withoutGlobalScopes()->where('public_id', $threadPublicId)->first();

    return $thread !== null && app(ThreadAccess::class)->canSee($user, $thread);
});

/*
 * A Mac's desktop channel is its own: the request's device token must be that
 * non-revoked Mac, and it must belong to the signed-in person. A browser
 * session on /broadcasting/auth carries no device and is refused.
 */
Broadcast::channel('desktop.{deviceId}', function (User $user, string $deviceId): bool {
    $device = request()->attributes->get('device');

    return $device instanceof Device
        && $device->kind === DeviceKind::Mac
        && ! $device->isRevoked()
        && $device->user_id === $user->id
        && (string) $device->id === $deviceId;
});

/**
 * Who has the thread on screen right now: a page joins while it is shown and leaves after a minute hidden. The push
 * check reads this channel, so several tabs count while any is shown and a closed tab drops at once.
 */
Broadcast::channel('thread-viewing.{threadPublicId}', function (User $user, string $threadPublicId): array|false {
    $thread = Thread::withoutGlobalScopes()->where('public_id', $threadPublicId)->first();

    if ($thread === null || ! app(ThreadAccess::class)->canSee($user, $thread)) {
        return false;
    }

    return ['id' => $user->id];
});

Broadcast::channel('thread-presence.{threadPublicId}', function (User $user, string $threadPublicId): array|false {
    $thread = Thread::withoutGlobalScopes()->where('public_id', $threadPublicId)->first();

    if ($thread === null || ! app(ThreadAccess::class)->canSee($user, $thread)) {
        return false;
    }

    return PersonRefData::for($thread, $user) ?? ['id' => $user->id, 'name' => $user->name];
});

/*
 * Outside-data changes: a person hears only about their own data, and a repository's channel is open to
 * whoever can open the repository, the same as its pages.
 */
Broadcast::channel('user.{userId}', fn (User $user, string $userId): bool => (string) $user->id === $userId);

Broadcast::channel('repository.{repositoryId}', function (User $user, string $repositoryId): bool {
    $repository = ctype_digit($repositoryId) ? Repository::query()->withoutVisibilityScope()->find((int) $repositoryId) : null;

    return $repository !== null && app(RepositoryPeople::class)->canSee($user, $repository);
});
