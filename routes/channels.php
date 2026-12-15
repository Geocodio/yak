<?php

use App\Http\Resources\PersonRefData;
use App\Models\Repository;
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

Broadcast::channel('thread-presence.{threadPublicId}', function (User $user, string $threadPublicId): array|false {
    $thread = Thread::withoutGlobalScopes()->where('public_id', $threadPublicId)->first();

    if ($thread === null || ! app(ThreadAccess::class)->canSee($user, $thread)) {
        return false;
    }

    return PersonRefData::for($thread, $user) ?? ['id' => $user->id, 'name' => $user->name];
});

/*
 * Outside-data changes: a person hears only about their own data, and a repository's channel is open to
 * every signed-in person, the same as the repository pages.
 */
Broadcast::channel('user.{userId}', fn (User $user, string $userId): bool => (string) $user->id === $userId);

Broadcast::channel('repository.{repositoryId}', fn (User $user, string $repositoryId): bool => ctype_digit($repositoryId) && Repository::query()->whereKey((int) $repositoryId)->exists());
