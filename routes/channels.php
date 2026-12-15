<?php

use App\Http\Resources\PersonRefData;
use App\Models\Thread;
use App\Models\User;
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
 * A person's desktop channel is theirs alone. The request refuses a device
 * that is not a Mac before this runs.
 */
Broadcast::channel('desktop.{userId}', fn (User $user, string $userId): bool => $user->id === (int) $userId);

Broadcast::channel('thread-presence.{threadPublicId}', function (User $user, string $threadPublicId): array|false {
    $thread = Thread::withoutGlobalScopes()->where('public_id', $threadPublicId)->first();

    if ($thread === null || ! app(ThreadAccess::class)->canSee($user, $thread)) {
        return false;
    }

    return PersonRefData::for($thread, $user) ?? ['id' => $user->id, 'name' => $user->name];
});
