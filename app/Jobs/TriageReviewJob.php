<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\FollowUpCommentParser;
use App\Enums\HeldEventKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\ReviewFeedbackFormatter;
use App\Services\ReviewFeedbackTriageDecision;
use App\Services\TaskLogger;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\ThreadReviewFlow;
use App\Services\YakCommenterAccess;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Turns one submitted GitHub review on a Yak PR into either nothing (praise,
 * approval) or a follow-up run. Inline comments come from the API rather
 * than from individual webhooks, so a review is handled as one unit no
 * matter how its comment events were ordered.
 */
class TriageReviewJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    /**
     * Task statuses that mean a run is still working on the PR's branch. A
     * task in AwaitingCi has already pushed, so new feedback starts a
     * follow-up on top of it.
     */
    public const array BUSY_STATUSES = [
        TaskStatus::Pending,
        TaskStatus::Running,
        TaskStatus::Retrying,
    ];

    public function __construct(
        public readonly int $taskId,
        public readonly int $reviewId,
        public readonly int $prNumber,
        public readonly string $reviewState,
        public readonly string $reviewBody,
        public readonly string $reviewerLogin,
        public readonly ?string $reviewNodeId = null,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "review:{$this->reviewId}";
    }

    /** Double the job timeout, so a lock orphaned by a killed worker expires. */
    public function uniqueFor(): int
    {
        return 120;
    }

    public function handle(AppService $github): void
    {
        $task = YakTask::find($this->taskId);

        if ($task === null || $task->mode === TaskMode::Review || ! $task->prIsOpen()) {
            return;
        }

        if (app(HeldEvents::class)->holdIfDeviceOwned($task, HeldEventKind::ReviewComment, 'Review comments on the pull request', Str::limit($this->reviewBody, 500), ['review_id' => $this->reviewId])) {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $repoSlug = Repository::githubNameFor((string) $task->repo);

        $comments = $this->inlineComments($github, $installationId, $repoSlug);

        // A teammate's review on a pull request a thread holds is synced for the Reviews panel and joins the next
        // address turn; only a `/yak` review acts on its own.
        if (ThreadReviewFlow::holds((string) $task->pr_url) && ! $this->isSummoned($comments)) {
            TaskLogger::info($task, 'Review left for the address flow', ['review_id' => $this->reviewId, 'reviewer' => $this->reviewerLogin]);

            return;
        }

        $reactions = $this->reactWithEyes($github, $installationId, $repoSlug, $comments);
        $reactedOnBody = $this->reactToReviewBody($github, $installationId);

        $instructions = app(ReviewFeedbackFormatter::class)->format(
            $this->reviewState,
            $this->reviewBody,
            $comments,
            $this->reviewerLogin,
        );

        $reviewFeedback = app(ReviewFeedbackFormatter::class)->toReviewFeedback(
            $this->reviewState,
            $this->reviewBody,
            $comments,
            $this->reviewerLogin,
            $task->pr_url,
            $this->reviewId,
        );

        $decision = $this->decide($task, $comments, $instructions);

        TaskLogger::info($task, "Review triaged: {$decision}", [
            'review_id' => $this->reviewId,
            'state' => $this->reviewState,
            'reviewer' => $this->reviewerLogin,
            'inline_comments' => count($comments),
        ]);

        if ($decision === ReviewFeedbackTriageDecision::NONE) {
            $this->acknowledge($github, $installationId, $repoSlug, $reactions, $reactedOnBody);

            return;
        }

        $isAnswer = $decision === ReviewFeedbackTriageDecision::ANSWER;

        // An answer-only run works in its own sandbox and never pushes, so it
        // starts at once, and a code run does not make it wait.
        $active = $isAnswer ? null : $task->conversation()
            ->first(fn (YakTask $member): bool => ! $member->answer_only && in_array($member->status, self::BUSY_STATUSES, true));

        if ($active !== null) {
            PendingSteeringMessage::queueFor($active, $instructions, 'github_review', reviewerLogin: $this->reviewerLogin, authorName: $this->reviewerLogin, authorUserId: User::query()->where('github_login', $this->reviewerLogin)->value('id'), reviewFeedback: $reviewFeedback);
            TaskLogger::info($task, 'Review queued behind an active run', ['active_task_id' => $active->id]);

            return;
        }

        app(FollowUpTaskFactory::class)->create(
            $task,
            $instructions,
            'github',
            authorName: $this->reviewerLogin,
            replier: User::query()->where('github_login', $this->reviewerLogin)->first(),
            reRequestReviewFrom: [$this->reviewerLogin],
            reviewFeedback: $reviewFeedback,
            answerOnly: $isAnswer,
        );
    }

    /**
     * @return array<int, array{id: ?int, body: string, author: ?string, file: ?string, line: ?int, diff_hunk: ?string}>
     */
    private function inlineComments(AppService $github, int $installationId, string $repoSlug): array
    {
        $raw = $github->listReviewComments($installationId, $repoSlug, $this->prNumber, $this->reviewId);

        // An error payload (404/403/410, e.g. {"message":"Not Found"}) is a
        // non-empty array whose entries are not comment shapes; drop them so
        // the job proceeds on the review body alone instead of throwing.
        $raw = array_filter($raw, 'is_array');

        return array_values(array_map(fn (array $comment): array => [
            'id' => isset($comment['id']) && (int) $comment['id'] > 0 ? (int) $comment['id'] : null,
            'body' => (string) ($comment['body'] ?? ''),
            'author' => isset($comment['user']['login']) ? (string) $comment['user']['login'] : null,
            'file' => isset($comment['path']) ? (string) $comment['path'] : null,
            'line' => isset($comment['line']) ? (int) $comment['line'] : (isset($comment['original_line']) ? (int) $comment['original_line'] : null),
            'diff_hunk' => isset($comment['diff_hunk']) ? (string) $comment['diff_hunk'] : null,
        ], $raw));
    }

    /**
     * @param  array<int, array{id: ?int, body: string, author: ?string, file: ?string, line: ?int, diff_hunk: ?string}>  $comments
     * @return array<int, int|null> comment id => reaction id
     */
    private function reactWithEyes(AppService $github, int $installationId, string $repoSlug, array $comments): array
    {
        $reactions = [];

        foreach ($comments as $comment) {
            if ($comment['id'] !== null) {
                $reactions[$comment['id']] = $github->addReaction($installationId, $repoSlug, $comment['id'], 'eyes', isReviewComment: true);
            }
        }

        return $reactions;
    }

    /**
     * GitHub's REST API cannot react to a review summary, so the eyes go on
     * through GraphQL. Only a review with a body has a summary to react to.
     */
    private function reactToReviewBody(AppService $github, int $installationId): bool
    {
        if ($this->reviewNodeId === null || trim($this->reviewBody) === '') {
            return false;
        }

        return $github->addNodeReaction($installationId, $this->reviewNodeId, 'EYES');
    }

    /**
     * @param  array<int, array{id: ?int, body: string, author: ?string, file: ?string, line: ?int, diff_hunk: ?string}>  $comments
     */
    private function decide(YakTask $task, array $comments, string $instructions): string
    {
        if ($this->reviewState === 'changes_requested') {
            return ReviewFeedbackTriageDecision::ACT;
        }

        if ($this->isSummoned($comments)) {
            return $this->mayChange($task, $instructions) ? ReviewFeedbackTriageDecision::ACT : ReviewFeedbackTriageDecision::ANSWER;
        }

        return app(ReviewFeedbackTriageDecision::class)->decide((string) $task->description, $instructions);
    }

    /**
     * Whether the review body or one of its inline comments starts with a `/yak` prefix.
     *
     * @param  array<int, array{id: ?int, body: string, author: ?string, file: ?string, line: ?int, diff_hunk: ?string}>  $comments
     */
    private function isSummoned(array $comments): bool
    {
        $parser = app(FollowUpCommentParser::class);

        return $parser->parse($this->reviewBody) !== null
            || collect($comments)->contains(fn (array $comment): bool => $parser->parse($comment['body']) !== null);
    }

    /**
     * A `/yak` review changes code for the owner of the thread that owns the PR. For anyone else it does
     * so only when the text clearly asks for a change, and is answered otherwise.
     */
    private function mayChange(YakTask $task, string $instructions): bool
    {
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        return app(YakCommenterAccess::class)->mayChange($this->reviewerLogin, null, $thread, $instructions);
    }

    /**
     * @param  array<int, int|null>  $reactions
     */
    private function acknowledge(AppService $github, int $installationId, string $repoSlug, array $reactions, bool $reactedOnBody): void
    {
        if ($reactedOnBody && $this->reviewNodeId !== null) {
            $github->addNodeReaction($installationId, $this->reviewNodeId, 'THUMBS_UP');
            $github->removeNodeReaction($installationId, $this->reviewNodeId, 'EYES');
        }

        foreach ($reactions as $commentId => $reactionId) {
            $github->addReaction($installationId, $repoSlug, $commentId, '+1', isReviewComment: true);

            if ($reactionId !== null) {
                $github->removeReaction($installationId, $repoSlug, $commentId, $reactionId, isReviewComment: true);
            }
        }
    }
}
