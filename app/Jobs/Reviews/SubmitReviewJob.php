<?php

namespace App\Jobs\Reviews;

use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\ThreadActionJob;
use App\Models\ActionRun;
use App\Models\ReviewDraft;
use App\Services\Remote\RemoteAudience;
use App\Services\Reviews\PullRequestSync;
use App\Services\Reviews\ReviewDrafts;

/**
 * Sends a review to GitHub as the person who wrote it. The run ends `done` with the event, the URL of the review and the
 * number of comments. When GitHub refuses, it fails with GitHub's reason and the draft stays as it is.
 */
class SubmitReviewJob extends ThreadActionJob
{
    public const TIMEOUT_SECONDS = 140;

    public int $timeout = self::TIMEOUT_SECONDS;

    /**
     * @param  'COMMENT'|'APPROVE'|'REQUEST_CHANGES'  $event
     */
    public function __construct(int $actionRunId, public readonly int $draftId, public readonly string $headSha, public readonly string $event, public readonly string $message)
    {
        parent::__construct($actionRunId);
    }

    public static function kindFor(int $repositoryId, int $number): string
    {
        return "review.submit:{$repositoryId}:{$number}";
    }

    protected function failureMessage(): string
    {
        return 'Yak could not send your review.';
    }

    protected function perform(ActionRun $run): void
    {
        // The wait in the queue does not count: a run that reads as failed too early invites a second review.
        $run->heartbeat();
        $draft = ReviewDraft::query()->findOrFail($this->draftId);

        try {
            $sent = app(ReviewDrafts::class)->submit($draft, $this->headSha, $this->event, $this->message);
        } catch (GitHubNeedsToken $exception) {
            throw new ThreadActionRefused('needs_token', $exception->getMessage());
        } catch (GitHubRequestFailed $exception) {
            throw new ThreadActionRefused('refused', $exception->getMessage());
        } finally {
            RemoteAudience::forUser($draft->user_id, ['pull', 'draft'])->notify();
        }

        // First, because the read for the list can take this job past its time, and the review is on GitHub already.
        $run->succeed(['event' => $this->event, ...$sent]);

        if ($draft->repository !== null) {
            PullRequestSync::syncNow($draft->repository, $draft->number);
        }
    }
}
