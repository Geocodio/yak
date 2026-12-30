<?php

namespace App\Jobs;

use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadState;
use App\Events\ThreadListChanged;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSnooze;
use App\Models\ThreadView;
use App\Models\ThreadViewerState;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadStateRule;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Works out the state of a root thread for each person involved and keeps the change record. When a person's state or
 * dust flag differs from the record, their open sidebars are told and the push the new state calls for goes out. The
 * first time a person is seen only records, so nothing pushes for a state that was already there. A thread that newly
 * needs a person also ends their snooze.
 */
class RecordThreadStatesJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $uniqueFor = 5;

    public function __construct(public readonly int $rootThreadId) {}

    public function uniqueId(): string
    {
        return (string) $this->rootThreadId;
    }

    /**
     * Queues a pass for the family of any thread in it once the open transaction commits. The unique lock is taken
     * at dispatch, so the dispatch itself waits for the commit: a lock row written inside the caller's transaction
     * can conflict with another request and roll that whole transaction back.
     */
    public static function dispatchFor(?int $threadId): void
    {
        $thread = $threadId === null ? null : Thread::query()->withoutGlobalScopes()->find($threadId, ['id', 'parent_thread_id']);

        if ($thread !== null) {
            $rootThreadId = $thread->parent_thread_id ?? $thread->id;
            DB::afterCommit(fn () => rescue(fn () => self::dispatch($rootThreadId)));
        }
    }

    public function handle(ThreadPush $push): void
    {
        $root = Thread::query()->withoutGlobalScopes()->find($this->rootThreadId);

        if ($root === null) {
            return;
        }

        foreach ($this->people($root) as $user) {
            $row = ThreadList::rowFor($user, $root);
            $record = ThreadViewerState::query()->where('thread_id', $root->id)->where('user_id', $user->id)->first();

            if ($row === null) {
                if ($record !== null) {
                    $record->delete();
                    rescue(fn () => ThreadListChanged::dispatch($user->id, $root->public_id, null));
                }

                continue;
            }

            $state = ThreadState::from($row['viewerState']);
            $isDusty = (bool) $row['isDusty'];

            // A question never hides behind a computer, so one that shows after the trip is new. A review may only be back.
            $isOldReview = $state === ThreadState::ReviewForYou && $record !== null && $this->isOnlyBackFromComputer($root, $record);

            if ($state->countsTowardBadge() && $record?->state !== $state && ! $isOldReview) {
                ThreadSnooze::wake($user, $root->id);
            }

            if ($record === null) {
                ThreadViewerState::query()->create(['thread_id' => $root->id, 'user_id' => $user->id, 'state' => $state, 'is_dusty' => $isDusty, 'state_since' => now()]);
                // A person first seen because a fresh pull request event asks them for a review still hears about it; a
                // record made for an old thread, as after a deploy, stays quiet.
                $isFresh = $root->last_pull_request_event_at !== null && $root->last_pull_request_event_at->greaterThan(now()->subMinutes(10));
                $this->pushFor($push, $user, $root, $state, $isFresh && $state === ThreadState::ReviewForYou, false, 0);
                $this->broadcast($user, $root, $state);

                continue;
            }

            if ($record->state === $state && $record->is_dusty === $isDusty) {
                $this->broadcast($user, $root, $state);

                continue;
            }

            $isNewState = $record->state !== $state;
            $isNewlyDusty = $isDusty && ! $record->is_dusty;
            $isNews = $isNewState && ! $this->isOnlyBackFromComputer($root, $record) && ($state !== ThreadState::Merged || $this->isMergeNews($user, $root));
            $record->update(['state' => $state, 'is_dusty' => $isDusty] + ($isNewState ? ['state_since' => now()] : []));
            $this->pushFor($push, $user, $root, $state, $isNews, $isNewlyDusty, (int) ($row['idleDays'] ?? 0));
            $this->broadcast($user, $root, $state);
        }
    }

    /**
     * Whether the thread came back from a computer since the recorded state began, and no pull request in the family moved
     * in the meantime. It then goes back to the state it left, which the person already heard about.
     */
    private function isOnlyBackFromComputer(Thread $root, ThreadViewerState $record): bool
    {
        return $root->owner_side === ThreadOwnerSide::Yak
            && $root->owner_changed_at !== null
            && $root->owner_changed_at->greaterThanOrEqualTo($record->state_since)
            && ! Thread::query()->withoutGlobalScopes()
                ->where(fn ($query) => $query->whereKey($root->id)->orWhere('parent_thread_id', $root->id))
                ->where('last_pull_request_event_at', '>', $record->state_since)
                ->exists();
    }

    /**
     * Whether the person still has to hear about the last merge. A thread can reach Merged long after it, and more than
     * once, because a turn, a later reply or work that is left comes first. So a merge is told once, only while a merged
     * thread stays listed, and not to a person who opened the thread since.
     */
    private function isMergeNews(User $user, Thread $root): bool
    {
        $mergedAt = ThreadRepository::query()
            ->whereIn('thread_id', $this->familyIds($root))
            ->where('pull_request_state', 'merged')
            ->latest('pull_request_closed_at')
            ->value('pull_request_closed_at');

        return $mergedAt !== null
            && $mergedAt->greaterThan(now()->subHours(ThreadStateRule::MERGED_HOURS))
            && ! ThreadView::query()->where('user_id', $user->id)->where('thread_id', $root->id)->where('last_seen_at', '>=', $mergedAt)->exists()
            && Cache::add("merge-told:{$root->id}:{$user->id}:{$mergedAt->getTimestamp()}", true, now()->addHours(ThreadStateRule::MERGED_HOURS));
    }

    /**
     * @return Collection<int, int>
     */
    private function familyIds(Thread $root): Collection
    {
        return Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $root->id)->pluck('id')->push($root->id);
    }

    /**
     * Every pass follows a change to the thread, so each sidebar that lists it reloads, even when the state stays.
     * A broadcast outage never loses a push or fails the pass.
     */
    private function broadcast(User $user, Thread $root, ThreadState $state): void
    {
        rescue(fn () => ThreadListChanged::dispatch($user->id, $root->public_id, $state->value));
    }

    /**
     * The owners, the people a pull request in the family asks for a review, and anyone already on record.
     *
     * @return iterable<User>
     */
    private function people(Thread $root): iterable
    {
        $reviewerLogins = ThreadRepository::query()
            ->whereIn('thread_id', $this->familyIds($root))
            ->where('pull_request_state', 'open')
            ->whereNotNull('pull_request_requested_reviewers')
            ->pluck('pull_request_requested_reviewers')
            ->flatten()
            ->map(fn (mixed $login): string => strtolower((string) $login))
            ->unique()
            ->values();

        $recorded = ThreadViewerState::query()->where('thread_id', $root->id)->pluck('user_id');

        return User::query()
            ->whereIn('id', [...ThreadList::ownerIds($root), ...$recorded])
            ->when($reviewerLogins->isNotEmpty(), fn ($query) => $query->orWhereIn(DB::raw('lower(github_login)'), $reviewerLogins->all()))
            ->get();
    }

    private function pushFor(ThreadPush $push, User $user, Thread $root, ThreadState $state, bool $isNews, bool $isNewlyDusty, int $idleDays): void
    {
        if ($isNews) {
            $number = $this->pullRequestNumber($root, $state);
            $body = $number === null ? $root->title : "#{$number} {$root->title}";

            $event = match ($state) {
                ThreadState::ReviewForYou => [PushEvent::ReviewForYou, 'Ready for your review'],
                ThreadState::ReadyToMerge => [PushEvent::ReadyToMerge, 'Ready to merge'],
                ThreadState::Merged => [PushEvent::Merged, 'Merged'],
                default => null,
            };

            if ($event !== null) {
                $push->send($event[0], $root, [$user], $body, "thread-{$root->id}-{$event[0]->value}", null, $event[1]);
            }
        }

        // An idea may stay quiet for weeks, and a snoozed thread is quiet on purpose, so their dust is no news.
        if ($isNewlyDusty && ! $root->is_idea && ! ThreadSnooze::isAsleepFor($user, $root->id)) {
            $push->send(PushEvent::CollectingDust, $root, [$user], "{$root->title} · idle {$idleDays} days", "thread-{$root->id}-collecting_dust", null, 'Collecting dust');
        }
    }

    private function pullRequestNumber(Thread $root, ThreadState $state): ?int
    {
        return ThreadRepository::query()
            ->whereIn('thread_id', $this->familyIds($root))
            ->whereNotNull('pull_request_number')
            ->when($state === ThreadState::Merged, fn ($query) => $query->where('pull_request_state', 'merged'), fn ($query) => $query->whereIn('pull_request_state', ['open', 'draft']))
            ->orderBy('id')
            ->value('pull_request_number');
    }
}
