<?php

namespace App\Services\Threads;

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Jobs\SyncSandboxKeysJob;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Changes who may see a thread. Only the root thread's owner may share (or
 * any driver of a team thread nobody owns, who becomes its owner), a
 * child resolves to its root, and every change runs in one transaction on the
 * locked root row so a failure leaves visibility and share rows untouched.
 */
class ThreadSharing
{
    /**
     * @param  list<int>  $userIds
     *
     * @throws AuthorizationException
     */
    public function apply(Thread $thread, User $actor, ThreadShareMode $mode, array $userIds = []): void
    {
        $root = DB::transaction(function () use ($thread, $actor, $mode, $userIds): Thread {
            $root = $this->lockedRoot($thread);

            if (! app(ThreadAccess::class)->canShare($actor, $root)) {
                throw new AuthorizationException('Only the owner can share a thread.');
            }

            $root->owner_user_id = $actor->id;

            $root->visibility = $mode === ThreadShareMode::Everyone ? ThreadVisibility::Team : ThreadVisibility::Private;
            $root->save();

            $wanted = $mode === ThreadShareMode::People
                ? array_values(User::query()->whereKey($userIds)->whereKeyNot($actor->id)->pluck('id')->all())
                : [];

            ThreadShare::query()->where('thread_id', $root->id)->whereNotIn('user_id', $wanted)->get()->each->delete();

            foreach ($wanted as $userId) {
                ThreadShare::query()->firstOrCreate(['thread_id' => $root->id, 'user_id' => $userId]);
            }

            return $root;
        });

        $this->syncSandboxKeys($root);
    }

    /**
     * @return array{mode: ThreadShareMode, userIds: list<int>}
     */
    public function current(Thread $thread): array
    {
        $root = Thread::query()->withoutGlobalScopes()->findOrFail($thread->root_thread_id ?? $thread->id);

        if ($root->visibility === ThreadVisibility::Team) {
            return ['mode' => ThreadShareMode::Everyone, 'userIds' => []];
        }

        $userIds = array_values(ThreadShare::query()->where('thread_id', $root->id)->orderBy('user_id')->pluck('user_id')
            ->map(fn ($id): int => (int) $id)->all());

        return ['mode' => $userIds === [] ? ThreadShareMode::OnlyMe : ThreadShareMode::People, 'userIds' => $userIds];
    }

    /**
     * Queues a key rewrite for the root and each sub-thread whose sandbox is running. A sandbox that is not running
     * is rewritten when an SSH connection wakes it. A queue that cannot take the job is reported and does not undo
     * the saved sharing change; new connections are refused for a removed person either way.
     */
    private function syncSandboxKeys(Thread $root): void
    {
        Thread::query()->withoutGlobalScopes()
            ->where('sandbox_state', ThreadSandboxState::Running->value)
            ->where(fn ($query) => $query->whereKey($root->id)->orWhere('root_thread_id', $root->id))
            ->get()
            ->each(function (Thread $thread): void {
                try {
                    SyncSandboxKeysJob::dispatch($thread);
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });
    }

    private function lockedRoot(Thread $thread): Thread
    {
        return Thread::query()->withoutGlobalScopes()->lockForUpdate()
            ->findOrFail($thread->root_thread_id ?? $thread->id);
    }
}
