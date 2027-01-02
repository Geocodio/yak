<?php

namespace App\Services\Push;

use App\Enums\TurnMessageKind;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadPlan;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Threads\ActiveRequester;

/**
 * Who a push is addressed to, per event. Visibility is checked later by
 * ThreadPush, so these only answer "who cares".
 */
class PushRecipients
{
    /**
     * The driver first, then everyone who steered the turn in the order of their
     * first steer message, then the authors of the notes in the turn's note sets, each once. A steer without an author
     * user adds nobody.
     *
     * @return list<User>
     */
    public function forTurn(TaskRun $run): array
    {
        $rows = ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where(fn ($query) => $query->where(fn ($steer) => $steer->where('kind', TurnMessageKind::Steer)->whereNotNull('author_user_id'))->orWhereNotNull('note_set'))
            ->orderBy('id')
            ->get(['kind', 'author_user_id', 'note_set']);

        $steererIds = $rows->where('kind', TurnMessageKind::Steer)->pluck('author_user_id')->all();
        $noteAuthorIds = $rows->flatMap(fn (ThreadTurnMessage $message): array => array_column($message->note_set['notes'] ?? [], 'authorUserId'))->all();

        $orderedIds = array_values(array_unique(array_filter(array_map(fn (?int $id): ?int => $run->thread?->standInFor($id) ?? $id, [$run->driver_user_id, ...$steererIds, ...$noteAuthorIds]))));
        $usersById = collect($this->users($orderedIds))->keyBy('id');

        return array_values(array_filter(array_map(fn (int $id): ?User => $usersById->get($id), $orderedIds)));
    }

    /**
     * The person who last drove the thread answers its clarification questions.
     *
     * @return list<User>
     */
    public function forClarification(Thread $thread): array
    {
        // In a stack each question goes to the person whose request it belongs to.
        $asker = $this->isInStack($thread) ? app(ActiveRequester::class)->for($thread)?->id : null;

        return $this->users([$thread->standInFor($asker) ?? $this->latestDriverId($thread)]);
    }

    /**
     * @return list<User>
     */
    public function forBlockedThread(Thread $thread): array
    {
        return $this->users([$this->latestDriverId($thread), $thread->effectiveOwnerUserId()]);
    }

    /**
     * @return list<User>
     */
    public function forHeldEvent(Thread $thread): array
    {
        return $this->users([$thread->effectiveOwnerUserId()]);
    }

    /**
     * The person who asked for the sub-thread when known, else the parent's latest driver, otherwise the root owner.
     *
     * @param  User|null  $asker  who asked for the turn that failed, when that is known
     * @return list<User>
     */
    public function forChildEscalation(Thread $child, ?User $asker = null): array
    {
        $parent = $child->parent;
        $driverId = $parent === null ? null : $this->latestDriverId($parent);

        return $this->users([$child->standInFor(($asker ?? app(ActiveRequester::class)->for($child))?->id) ?? $driverId ?? $child->effectiveOwnerUserId()]);
    }

    private function isInStack(Thread $thread): bool
    {
        return $thread->parent_thread_id !== null || Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $thread->id)->exists();
    }

    /**
     * @return list<User>
     */
    public function forPullRequest(Thread $thread): array
    {
        return $this->users([$thread->effectiveOwnerUserId()]);
    }

    /**
     * @return list<User>
     */
    public function forStack(Thread $root): array
    {
        return $this->users([$root->rootThread()->owner_user_id]);
    }

    /**
     * The person who asked for the plan, else the owner of the stack.
     *
     * @return list<User>
     */
    public function forPlan(ThreadPlan $plan): array
    {
        return $this->users([$plan->thread->standInFor($plan->requested_by_user_id)]) ?: $this->forStack($plan->thread);
    }

    private function latestDriverId(Thread $thread): ?int
    {
        return $thread->standInFor($thread->runs()->whereNotNull('driver_user_id')->latest('id')->value('driver_user_id'));
    }

    /**
     * @param  array<int|null>  $ids
     * @return list<User>
     */
    private function users(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === [] ? [] : array_values(User::whereKey($ids)->get()->all());
    }
}
