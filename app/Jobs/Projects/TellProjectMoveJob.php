<?php

namespace App\Jobs\Projects;

use App\Enums\ProjectMoveState;
use App\Mail\ProjectMoveMail;
use App\Models\ProjectMove;
use App\Models\User;
use App\Services\PersonMessages;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the owner of a private thread the message about its move to a project, or the question whether it may move.
 */
class TellProjectMoveJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $moveId)
    {
        $this->onQueue('default');
    }

    public function handle(PersonMessages $messages): void
    {
        $move = ProjectMove::query()->with('toProject')->find($this->moveId);
        $thread = $move?->thread;
        $owner = $thread?->owner_user_id === null ? null : User::query()->find($thread->owner_user_id);

        // Answered or undone before the message went out.
        if ($move === null || $thread === null || $owner === null || ! in_array($move->state, [ProjectMoveState::Asking, ProjectMoveState::Done], true)) {
            return;
        }

        $mail = new ProjectMoveMail(
            $move->toProject->name ?? $move->linear_project['name'] ?? 'a project',
            $move->issue_identifier ?? 'Its issue',
            route('threads.show', $thread),
            $move->state === ProjectMoveState::Asking,
        );
        $messages->send([$owner], "{$mail->headline()}\n{$mail->sentence()}\n{$mail->threadUrl}", $mail, 'Project move');
    }
}
