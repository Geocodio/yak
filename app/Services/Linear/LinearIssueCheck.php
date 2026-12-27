<?php

namespace App\Services\Linear;

use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Compares a linked ticket with what Yak is about to do to it. A ticket that looks off is held until a person says
 * whether Yak may move it.
 */
class LinearIssueCheck
{
    /**
     * A ticket that started the thread is never held: the person started the thread from it on purpose.
     */
    public function looksOff(ThreadLinearIssue $row, Thread $thread): bool
    {
        if ($row->origin === 'started_thread') {
            return false;
        }

        $root = $thread->rootThread();

        if (in_array($row->state_type, ['completed', 'canceled'], true) && $root->isOpen()) {
            return true;
        }

        return $row->assignee_email !== null && ! $this->participantEmails($root)->contains(mb_strtolower($row->assignee_email));
    }

    /**
     * Moving it releases the hold and brings the ticket to where the family's work is now; leaving it keeps Yak from
     * moving its status or assignee.
     */
    public function answer(ThreadLinearIssue $row, bool $moveIt): void
    {
        if (! $moveIt) {
            $row->update(['check_state' => 'left']);
            app(LinearIssueSync::class)->attach($row);

            return;
        }

        $row->update(['check_state' => null]);
        app(LinearIssueSync::class)->attach($row);
        app(LinearIssueSync::class)->catchUp($row);
    }

    /**
     * @return Collection<int, lowercase-string&non-falsy-string>
     */
    private function participantEmails(Thread $root): Collection
    {
        return $root->participants()->with('user')->get()
            ->map(fn ($participant): ?User => $participant->user)
            ->push($root->creator)
            ->filter()
            ->flatMap(fn (User $person): array => [(string) $person->email, $person->linearEmail()])
            ->filter()
            ->map(fn (string $email): string => mb_strtolower($email))
            ->values();
    }
}
