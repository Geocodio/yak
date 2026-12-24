<?php

namespace App\Services\Threads;

use App\Enums\IdeaState;
use App\Models\Thread;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Lists the ideas a person may see, lets one rest until a day, lets one go and brings it back. The setting belongs to
 * the idea, so everybody who can write in it can change it.
 */
class ThreadIdeas
{
    /**
     * The main threads that are ideas and that the person may see.
     *
     * @return Builder<Thread>
     */
    public function visibleTo(User $viewer): Builder
    {
        return Thread::query()->withoutVisibilityScope()->visibleTo($viewer)->listed()->whereNull('threads.parent_thread_id')->where('threads.is_idea', true);
    }

    /**
     * Whether the day came that this person asked for, for one of the ideas they still may see.
     *
     * @param  Thread|null  $opened  the thread they open now, which ends its rest a moment after its page is built
     */
    public function hasAwakeFor(User $person, ?Thread $opened = null): bool
    {
        return $this->visibleTo($person)->ideaIn(IdeaState::Awake)->where('threads.idea_rested_by_user_id', $person->id)->whereKeyNot($opened?->id)->exists();
    }

    /**
     * @param  string|null  $day  `YYYY-MM-DD` in the person's time zone; null rests until they open it
     */
    public function rest(Thread $idea, User $by, ?string $day, string $timezone): void
    {
        $idea->forceFill([
            'idea_let_go_at' => null,
            'idea_rested_at' => now(),
            'idea_rested_by_user_id' => $by->id,
            'idea_rests_until' => $day,
            'idea_wakes_at' => $day === null ? null : CarbonImmutable::parse($day, $timezone)->startOfDay()->setTimezone((string) config('app.timezone')),
        ])->save();
    }

    /** Takes the idea off the page and deletes nothing. The rest it had stays, so bringing it back undoes this. */
    public function letGo(Thread $idea): void
    {
        $idea->forceFill(['idea_let_go_at' => now()])->save();
    }

    public function bringBack(Thread $idea): void
    {
        $idea->forceFill(['idea_let_go_at' => null])->save();
    }

    /** Somebody works on the idea again, in its main thread or in a sub-thread: it neither rests nor is let go. */
    public function growAgain(Thread $thread): void
    {
        $thread = $thread->rootThread();

        if (! $thread->is_idea || ($thread->idea_rested_at === null && $thread->idea_let_go_at === null)) {
            return;
        }

        $thread->forceFill(['idea_let_go_at' => null, 'idea_rested_at' => null, 'idea_rested_by_user_id' => null, 'idea_rests_until' => null, 'idea_wakes_at' => null])->save();
    }

    /**
     * The person who asked for the rest opened the thread. That ends a rest without a day and one whose day has come. A
     * look at an idea before its day, or by somebody else, leaves it alone.
     */
    public function openedBy(Thread $thread, User $person): void
    {
        $isForThem = $thread->idea_rested_by_user_id === null || $thread->idea_rested_by_user_id === $person->id;

        // A look at a sub-thread is no look at the idea.
        if ($thread->isRoot() && $isForThem && $thread->idea_let_go_at === null && ($thread->idea_wakes_at === null || $thread->idea_wakes_at->isNowOrPast())) {
            $this->growAgain($thread);
        }
    }
}
