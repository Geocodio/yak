<?php

namespace App\Jobs\Threads;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\HeldEventKind;
use App\Enums\TaskRunKind;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\TaskLogger;
use App\Services\Teleport\HeldEvents;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\HeldStepWaits;
use App\Services\Threads\PullRequests\RepositoryTurnPrompts;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadTurns;
use App\Services\YakCommenterAccess;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;

/**
 * Starts a turn on a thread for an event on one repo's pull request. The
 * prompt names the repo. A running or waiting turn is steered instead. The
 * commenter is stored as the speaker, so the co-owner check counts them.
 *
 * With `$requestText` set, the turn changes code only for the PR's author and
 * the thread's owner, or when the text clearly asks for a change. Otherwise an
 * answer-only follow-up replies on the PR and never pushes.
 */
class StartRepositoryTurnJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly int $threadRepositoryId,
        public readonly string $prompt,
        public readonly ?int $githubCommentId = null,
        public readonly ?string $commenterLogin = null,
        public readonly ?string $prAuthorLogin = null,
        public readonly ?string $requestText = null,
    ) {
        $this->onQueue('yak-claude');
    }

    public function handle(ThreadTurns $turns, HeldEvents $heldEvents): void
    {
        $row = ThreadRepository::query()->find($this->threadRepositoryId);
        $thread = $row === null ? null : Thread::query()->withoutGlobalScopes()->find($row->thread_id);
        $headTask = $thread === null ? null : YakTask::query()->where('thread_id', $thread->id)->latest('id')->first();

        if ($row === null || $thread === null || $headTask === null || ! $row->isChangesRepo()) {
            return;
        }

        if ($heldEvents->holdIfDeviceOwned(
            $headTask,
            HeldEventKind::ReviewComment,
            'Comment on ' . RepositoryTurnPrompts::pullRequestReference($row),
            Str::limit($this->prompt, 500),
            ['repo' => $row->repo, 'github_comment_id' => $this->githubCommentId],
            $row->pull_request_url,
        )) {
            return;
        }

        if ($this->requestText !== null && ! app(YakCommenterAccess::class)->mayChange((string) $this->commenterLogin, $this->prAuthorLogin, $thread, $this->requestText)) {
            $this->answerOnly($row, $headTask);

            return;
        }

        $speaker = $this->commenter();

        try {
            if (ThreadTurns::activeTurn($thread) !== null) {
                $turns->steer($thread, $this->prompt, null, null, source: $speaker === null ? 'system' : 'github_review', isQueueOnly: $speaker !== null, author: $speaker, startsAs: PendingSteeringMessage::STARTS_AS_REPOSITORY_EVENT);

                return;
            }

            $turns->start($headTask, $this->prompt, null, null, TaskRunKind::RepositoryEvent, speaker: $speaker);
        } catch (HeldStepWaits) {
            $turns->queueHeldStart($thread, $this, 'Comment on ' . RepositoryTurnPrompts::pullRequestReference($row), $speaker);
        } catch (ThreadBusy|ThreadNotOwnedByYak) {
            $this->release(30);
        }
    }

    /**
     * An answer-only follow-up off the thread's head, aimed at this repo's pull request. It runs in its own
     * sandbox on the PR's branch, never pushes, and replies on the PR.
     */
    private function answerOnly(ThreadRepository $row, YakTask $headTask): void
    {
        if (! Repository::query()->where('slug', $row->repo)->exists() || $row->branch === null || $row->pull_request_url === null || $row->pull_request_number === null) {
            TaskLogger::warning($headTask, 'Answer-only reply skipped: the pull request row has no branch or URL', ['repo' => $row->repo]);

            return;
        }

        app(FollowUpTaskFactory::class)->create(
            $headTask,
            (string) $this->requestText,
            'github',
            authorName: $this->commenterLogin,
            replier: User::query()->where('github_login', (string) $this->commenterLogin)->first(),
            summonQuote: $this->requestText,
            answerOnly: true,
            attributes: [
                'repo' => $row->repo,
                'branch_name' => $row->branch,
                'pr_url' => $row->pull_request_url,
                'pr_number' => $row->pull_request_number,
                'targets_external_pr' => true,
            ],
        );
    }

    /**
     * The person who commented: their Yak user when their GitHub login is linked, else their login as an outside,
     * unverified speaker. Null for an event with no commenter (Yak's own text).
     */
    private function commenter(): ?TurnSpeaker
    {
        if ($this->commenterLogin === null || trim($this->commenterLogin) === '') {
            return null;
        }

        $user = User::query()->where('github_login', $this->commenterLogin)->first();

        return $user === null ? TurnSpeaker::outside($this->commenterLogin, 'github') : TurnSpeaker::person($user, 'github');
    }
}
