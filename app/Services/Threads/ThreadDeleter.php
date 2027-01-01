<?php

namespace App\Services\Threads;

use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ThreadSandboxNotDestroyed;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Push\LiveActivities\LiveActivities;
use App\Services\Push\Widgets\WidgetReloads;
use App\Services\Sandboxes\LostServers;
use App\Services\SessionStore\SessionStore;
use App\Services\Threads\Contracts\BrokerStreams;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Removes a thread and its sub-threads from Yak: sandboxes, runs, tasks and
 * attachments go, and the session files, events and diffs follow by cascade.
 * The GitHub branch and any pull request are never touched.
 */
class ThreadDeleter
{
    public function __construct(
        private readonly ThreadSandbox $sandbox,
        private readonly BrokerStreams $streams,
    ) {}

    /**
     * @throws ThreadSandboxNotDestroyed when a sandbox could not be destroyed, so no row is removed while a container would be left behind
     */
    public function delete(Thread $thread): void
    {
        // Research sub-threads go first: they borrow the parent's sandbox.
        $threads = Thread::query()->withoutGlobalScopes()
            ->where('parent_thread_id', $thread->id)
            ->get()
            ->sortBy(fn (Thread $child): string => ($child->kind === ThreadKind::Research ? '0' : '1') . str_pad((string) $child->id, 12, '0', STR_PAD_LEFT))
            ->push($thread);

        // A sub-thread that waits for a place would start in the one a deleted sandbox frees.
        $waitingSince = $threads->whereNotNull('queued_for_slot_at')->pluck('queued_for_slot_at', 'id');
        Thread::query()->withoutGlobalScopes()->whereKey($waitingSince->keys())->update(['queued_for_slot_at' => null]);

        // Named before the sandboxes go, because a thread forgets its server with its sandbox.
        $channels = $threads->map(fn (Thread $member): string => ThreadChannel::for($member));

        try {
            foreach ($threads as $member) {
                app(ThreadTurns::class)->endForRemoval($member);

                // A server that never comes back must not keep the thread. A job deletes the container if it does.
                app(LostServers::class)->isLost($member) && ! $member->sharesParentSandbox()
                    ? $this->sandbox->abandon($member, isRemoval: true)
                    : $this->sandbox->destroy($member, preserveWork: false);

                if (! in_array($member->refresh()->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroyed], true)) {
                    throw new ThreadSandboxNotDestroyed;
                }
            }
        } catch (Throwable $exception) {
            // The thread stays, so its sub-threads wait for a place again.
            $waitingSince->each(fn ($since, int $id) => Thread::query()->withoutGlobalScopes()->whereKey($id)->update(['queued_for_slot_at' => $since]));

            throw $exception;
        }

        $threads->each(fn (Thread $member) => rescue(fn () => app(LiveActivities::class)->threadClosed($member)));

        app(AutomationOutcomes::class)->threadGoesAway($thread);
        $ids = $threads->pluck('id')->all();

        DB::transaction(function () use ($thread, $ids): void {
            $this->markHistoryUnknown($thread);

            $taskIds = YakTask::query()->whereIn('thread_id', $ids)->pluck('id');

            TaskAttachment::query()->whereIn('yak_task_id', $taskIds)->get()->each->delete();
            TaskRun::query()->whereIn('thread_id', $ids)->delete();
            YakTask::query()->whereIn('id', $taskIds)->delete();
            Thread::query()->withoutGlobalScopes()->whereIn('id', $ids)->delete();
        });

        // The rows of the session files went by cascade; their folders on disk do not.
        $threads->each(function (Thread $member): void {
            rescue(fn () => app(SessionStore::class)->deleteThread($member));
            rescue(fn () => app(StepImages::class)->deleteThread($member));
        });

        // The mass deletes above fire no model events.
        app(WidgetReloads::class)->somethingChanged();

        foreach ($channels as $channel) {
            $this->streams->unregister($channel);
            $this->streams->delete($channel);
        }
    }

    /**
     * What is deleted takes its people and its links with it, so every thread it may have shaped no longer knows its
     * whole history. A thread it only followed is not one: a follow-up only reads it. A thread started by a deleted
     * one needs no mark: its request still names the missing thread.
     */
    private function markHistoryUnknown(Thread $thread): void
    {
        $family = app(ThreadRequesters::class)->familyIds($thread);
        $movedTo = Thread::query()->withoutGlobalScopes()->whereKey($family)->whereNotNull('moved_to_thread_id')->pluck('moved_to_thread_id')->all();

        // Read without a lock first: the links have no index, and an update through them would lock every row it scans.
        $ids = Thread::query()->withoutGlobalScopes()
            ->where(fn (Builder $query) => $query->whereKey([...$family, ...$movedTo])->orWhereIn('follows_thread_id', $family)->orWhereIn('moved_to_thread_id', $family))
            ->pluck('id')->all();

        if ($ids !== []) {
            Thread::query()->withoutGlobalScopes()->whereKey($ids)->where('has_known_history', true)
                ->toBase()->update(['has_known_history' => false]);
        }
    }
}
