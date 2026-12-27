<?php

namespace App\Services\Linear;

use App\Channels\Linear\LinearIssueClient;
use App\Channels\Linear\NotificationDriver;
use App\Channels\Linear\SessionPlanStage;
use App\Channels\Linear\WorkflowStateResolver;
use App\Enums\NotificationType;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\ResponsiblePersonResolver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Keeps every Linear ticket of a thread family in step with the family's work: status moves, the assignee, the thread
 * link, and progress in the ticket's agent session. A failed call is logged and never stops the work.
 */
class LinearIssueSync
{
    private const CONFIGURED_STATE_KEYS = [
        'started' => 'started_state_id',
        'review' => 'in_review_state_id',
        'done' => 'done_state_id',
    ];

    public function __construct(
        private readonly ThreadLinearIssues $issues,
        private readonly LinearIssueClient $client,
        private readonly WorkflowStateResolver $states,
        private readonly NotificationDriver $driver,
        private readonly LinearIssueCheck $check,
    ) {}

    /**
     * Adds the thread link to a newly linked ticket unless it is held, then runs the check. A ticket that passes gets an assignee
     * when it has none; one that looks off, or that Linear could not be read for, is held and nothing moves.
     */
    public function linked(ThreadLinearIssue $row): void
    {
        $this->each([$row], function (ThreadLinearIssue $row): void {
            $thread = $row->threadOrFail();

            if ($this->isHeld($row)) {
                return;
            }

            $this->attach($row);

            $isReadable = $row->state_type !== null || $this->refresh($row);

            if ((! $isReadable && $row->origin !== 'started_thread') || $this->check->looksOff($row, $thread)) {
                $row->update(['check_state' => 'asking']);

                return;
            }

            $this->bringCurrent($row, $thread);
        });
    }

    /**
     * Adds the thread link to the ticket once; a row that has it keeps it.
     */
    public function attach(ThreadLinearIssue $row): void
    {
        if ($row->attachment_id !== null) {
            return;
        }

        $this->each([$row], function (ThreadLinearIssue $row): void {
            $thread = $row->threadOrFail();
            $attachmentId = $this->client->addThreadAttachment($row->linear_issue_id, $thread->isPrivate() ? 'Yak thread' : 'Yak thread: ' . $thread->shortName(), route('threads.show', ['thread' => $thread->public_id]));
            $row->update(['attachment_id' => $attachmentId]);
        });
    }

    /**
     * Retries the thread link of a ticket whose first attempt failed, unless the ticket is held.
     */
    public function retryMissingAttachment(ThreadLinearIssue $row): void
    {
        if ($row->attachment_id === null && ! $this->isHeld($row)) {
            $this->attach($row);
        }
    }

    /**
     * Brings a ticket whose hold was released to where the family's work is.
     */
    public function catchUp(ThreadLinearIssue $row): void
    {
        $this->each([$row], fn (ThreadLinearIssue $row) => $this->bringCurrent($row, $row->threadOrFail()));
    }

    /**
     * In review while a pull request is open, else started once the thread has begun work; then the assignee.
     */
    private function bringCurrent(ThreadLinearIssue $row, Thread $thread): void
    {
        if ($this->hasOpenPullRequest($thread)) {
            $this->moveState($row, 'review');
        } elseif ($thread->hasStartedWork()) {
            $this->moveState($row, 'started');
        }

        $this->assignWhenEmpty($row, $thread);
    }

    public function workStarted(YakTask $task): void
    {
        $this->each($this->issues->forTask($task), fn (ThreadLinearIssue $row) => $this->moveState($row, 'started'));
    }

    /**
     * The pull request goes to each ticket's agent session unless the thread is private, and each ticket moves to
     * its team's in-review state.
     */
    public function pullRequestOpened(YakTask $task, string $pullRequestUrl): void
    {
        $isPrivate = $this->isPrivate($task);
        $isFollowUp = $task->parent_task_id !== null;

        $this->each($this->issues->forTask($task), function (ThreadLinearIssue $row) use ($task, $pullRequestUrl, $isPrivate, $isFollowUp): void {
            $sessionId = $isPrivate ? null : $this->sessionFor($row);

            if ($sessionId !== null) {
                if ($pullRequestUrl !== '') {
                    $this->driver->postAction($sessionId, $isFollowUp ? 'Pushed changes' : 'Opened pull request', $pullRequestUrl);

                    if (! $isFollowUp) {
                        $this->driver->addSessionExternalUrl($sessionId, 'Pull request', $pullRequestUrl);
                    }
                }

                $this->driver->syncSessionPlan($task, SessionPlanStage::PullRequestOpened, $sessionId);
            }

            $this->moveState($row, 'review');
        });
    }

    /**
     * Progress text and the session plan go to each ticket's agent session unless the thread is private. The first
     * progress opens a session for a ticket that has none. A research answer without a pull request moves a ticket
     * that started the thread to the configured done state, as a Linear-started task always has.
     */
    public function notify(YakTask $task, NotificationType $type, string $message): void
    {
        $isPrivate = $this->isPrivate($task);
        $isProgress = $this->driver->activityTypeFor($type) === 'thought';
        $opensSession = $type !== NotificationType::Acknowledgment;

        $this->each($this->issues->forTask($task), function (ThreadLinearIssue $row) use ($task, $type, $message, $isPrivate, $isProgress, $opensSession): void {
            if ($isProgress) {
                $this->startWhenNotStarted($row);
            }

            $sessionId = $isPrivate ? null : $this->sessionFor($row, $opensSession);

            if ($sessionId !== null) {
                $this->driver->sendToSession($sessionId, $task, $type, $message);
            }

            $doneStateId = (string) config('yak.channels.linear.done_state_id');

            if ($type === NotificationType::Result && $task->pr_url === null && $row->origin === 'started_thread' && $doneStateId !== '' && ! $this->isHeld($row) && ! $this->isSharedWithOpenFamily($row) && ! $this->hasOpenPullRequest($row->threadOrFail())) {
                $this->setState($row, $doneStateId, 'completed');
            }
        });
    }

    /**
     * A task was cancelled: cancelling the first task of the root thread that Linear started moves the ticket that
     * started the thread to the configured cancelled state. Any other cancel (a sub-thread, a follow-up) leaves the
     * ticket's state alone. Every ticket's session plan shows where the work stopped.
     */
    public function cancelled(YakTask $task): void
    {
        $cancelledStateId = (string) config('yak.channels.linear.cancelled_state_id');
        $isPrivate = $this->isPrivate($task);
        $isLinearStart = $task->source === 'linear' && $task->parent_task_id === null;

        $this->each($this->issues->forTask($task), function (ThreadLinearIssue $row) use ($task, $cancelledStateId, $isPrivate, $isLinearStart): void {
            if ($isLinearStart && $task->thread_id === $row->thread_id && $row->origin === 'started_thread' && $cancelledStateId !== '' && ! $this->isHeld($row)) {
                $this->setState($row, $cancelledStateId, 'canceled');
            }

            if (! $isPrivate && $row->agent_session_id !== null && $row->check_state !== 'asking') {
                $this->driver->syncSessionPlan($task, null, $row->agent_session_id);
            }
        });
    }

    /**
     * Every ticket of the family moves to its team's done state, except a ticket that another family still has open
     * work on, which stays in review.
     */
    public function familyMerged(Thread $root): void
    {
        $this->each($this->issues->forThread($root), function (ThreadLinearIssue $row): void {
            if ($row->state_type !== 'completed' && ! $this->isSharedWithOpenFamily($row)) {
                $this->moveState($row, 'done');
            }
        });
    }

    /**
     * @param  iterable<ThreadLinearIssue>  $rows
     * @param  callable(ThreadLinearIssue): mixed  $work
     */
    private function each(iterable $rows, callable $work): void
    {
        foreach ($rows as $row) {
            try {
                $work($row);
            } catch (\Throwable $exception) {
                Log::warning('LinearIssueSync: could not update a Linear ticket', [
                    'linear_issue_id' => $row->linear_issue_id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    /**
     * A thread that cannot be resolved counts as private.
     */
    private function isPrivate(YakTask $task): bool
    {
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        return $thread === null || $thread->isPrivate();
    }

    private function isHeld(ThreadLinearIssue $row): bool
    {
        return in_array($row->check_state, ['asking', 'left'], true);
    }

    private function isSharedWithOpenFamily(ThreadLinearIssue $row): bool
    {
        return ThreadLinearIssue::query()
            ->where('linear_issue_id', $row->linear_issue_id)
            ->where('thread_id', '!=', $row->thread_id)
            ->get()
            ->contains(fn (ThreadLinearIssue $other): bool => $other->threadOrFail()->isOpen());
    }

    /**
     * The ticket's agent session, opened on first use when $mayOpen. Null while the ticket waits for a person's answer, or when Linear refused to open one in the last hour.
     */
    private function sessionFor(ThreadLinearIssue $row, bool $mayOpen = true): ?string
    {
        if ($row->check_state === 'asking') {
            return null;
        }

        $failedOpenKey = "linear-agent-session-open-failed:{$row->id}";

        if ($row->agent_session_id === null && $mayOpen && ! Cache::has($failedOpenKey)) {
            $sessionId = $this->client->openAgentSession($row->linear_issue_id);

            if ($sessionId === null) {
                Cache::put($failedOpenKey, true, now()->addHour());
            } else {
                $row->update(['agent_session_id' => $sessionId]);
            }
        }

        return $row->agent_session_id;
    }

    /**
     * Webhook rows carry no state until the ticket is read. Returns false when Linear could not be read.
     */
    private function refresh(ThreadLinearIssue $row): bool
    {
        try {
            $snapshot = $this->client->find($row->linear_issue_id);
        } catch (\Throwable $exception) {
            Log::warning('LinearIssueSync: could not read a Linear ticket', ['linear_issue_id' => $row->linear_issue_id, 'error' => $exception->getMessage()]);

            return false;
        }

        if ($snapshot === null) {
            return false;
        }

        $row->update([
            'title' => $snapshot->title,
            'team_id' => $snapshot->teamId,
            'state_name' => $snapshot->stateName,
            'state_type' => $snapshot->stateType,
            'assignee_name' => $snapshot->assigneeName,
            'assignee_email' => $snapshot->assigneeEmail,
            'refreshed_at' => now(),
        ]);

        return true;
    }

    /**
     * A ticket that is not started yet moves to its team's started state before progress is posted.
     */
    private function startWhenNotStarted(ThreadLinearIssue $row): void
    {
        if ($row->state_type === null) {
            $this->refresh($row);
        }

        if ($row->state_type === null || in_array($row->state_type, ['backlog', 'unstarted', 'triage'], true)) {
            $this->moveState($row, 'started');
        }
    }

    private function hasOpenPullRequest(Thread $thread): bool
    {
        return ThreadRepository::query()
            ->whereIn('thread_id', $this->familyIds($thread))
            ->where('role', '!=', 'context')
            ->where('pull_request_state', 'open')
            ->exists();
    }

    /**
     * Moves the ticket and keeps the cached state in step, so later checks see where it is.
     *
     * @param  'started'|'completed'|'canceled'  $stateType
     */
    private function setState(ThreadLinearIssue $row, string $stateId, string $stateType): void
    {
        if ($this->client->setState($row->linear_issue_id, $stateId)) {
            $row->update(['state_type' => $stateType, 'state_name' => null]);
        }
    }

    private function assignWhenEmpty(ThreadLinearIssue $row, Thread $thread): void
    {
        if ($row->assignee_email !== null || $this->isHeld($row)) {
            return;
        }

        $person = app(ResponsiblePersonResolver::class)->resolveUser(null, $row->linkedBy ?? $thread->creator, (string) $thread->repo);

        if ($person?->email !== null && $this->client->setAssignee($row->linear_issue_id, $person->linearEmail())) {
            $row->update(['assignee_name' => $person->name, 'assignee_email' => $person->linearEmail()]);
        }
    }

    /**
     * @param  'started'|'review'|'done'  $kind
     */
    private function moveState(ThreadLinearIssue $row, string $kind): void
    {
        $stateId = $this->isHeld($row) ? null : $this->stateIdFor($row, $kind);

        if ($stateId !== null && $stateId !== '') {
            $this->setState($row, $stateId, $kind === 'done' ? 'completed' : 'started');
        }
    }

    /**
     * A ticket that started the thread uses the configured state when there is one. Every other state comes from the
     * ticket's own team, and only when the connection lets Yak move tickets.
     *
     * @param  'started'|'review'|'done'  $kind
     */
    private function stateIdFor(ThreadLinearIssue $row, string $kind): ?string
    {
        if ($row->origin === 'started_thread') {
            $configured = (string) config('yak.channels.linear.' . self::CONFIGURED_STATE_KEYS[$kind]);

            if ($configured !== '') {
                return $configured;
            }
        }

        if (LinearOauthConnection::active()?->move_issues_to_started_state !== true) {
            return null;
        }

        return match ($kind) {
            'started' => $this->states->forIssue($row->linear_issue_id),
            'review' => $this->states->inReviewForIssue($row->linear_issue_id),
            'done' => $this->states->doneForIssue($row->linear_issue_id),
        };
    }

    /**
     * @return list<int>
     */
    private function familyIds(Thread $root): array
    {
        return array_values(Thread::query()->withoutGlobalScopes()
            ->where(fn ($members) => $members->whereKey($root->id)->orWhere('root_thread_id', $root->id))
            ->pluck('id')->map(intval(...))->all());
    }
}
