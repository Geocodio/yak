<?php

namespace App\Services\Stacks;

use App\Exceptions\StackRuleViolation;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadCloser;

/**
 * What a person may do with a sub-thread that went wrong. The caller has
 * already checked that the person may drive the stack.
 */
class ChildOverrides
{
    public function __construct(
        private readonly StackMessenger $messenger,
        private readonly ThreadCloser $closer,
        private readonly ChildCardPublisher $cards,
        private readonly ThreadActions $actions,
    ) {}

    /**
     * The person drives the child from now on: its results and failures no
     * longer go to the parent, and results still waiting are dropped.
     */
    public function takeOver(Thread $child, User $user): void
    {
        $child->forceFill(['taken_over_at' => $child->taken_over_at ?? now(), 'taken_over_by_user_id' => $child->taken_over_by_user_id ?? $user->id])->save();

        StackThreadMessage::query()
            ->where('from_thread_id', $child->id)
            ->whereNull('delivered_at')
            ->whereNull('from_user_id')
            ->update(['delivered_at' => now()]);

        $this->cards->publish($child);
        $this->actions->record($child->rootThread(), 'stack.taken_over', $user, ['text' => $child->shortName()]);
    }

    public function split(Thread $child, User $user): void
    {
        $this->messenger->sendFromPerson($child, $this->parentOf($child), "{$user->name} asked you to split the work of sub-thread \"{$child->name}\" into smaller sub-threads or steps.", $user);
        $this->actions->record($child->rootThread(), 'stack.split', $user, ['text' => $child->shortName()]);
    }

    public function drop(Thread $child, User $user): void
    {
        $this->closer->close($child, 'dropped');
        $this->cards->publish($child);
        $this->actions->record($child->rootThread(), 'stack.dropped', $user, ['text' => $child->shortName()]);

        try {
            $this->messenger->sendFromPerson($child, $this->parentOf($child), "{$user->name} dropped sub-thread \"{$child->name}\". Do not wait for its result.", $user);
        } catch (StackRuleViolation) {
            // A closed parent needs no note.
        }
    }

    private function parentOf(Thread $child): Thread
    {
        return Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id);
    }
}
