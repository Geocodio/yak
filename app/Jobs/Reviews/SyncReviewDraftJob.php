<?php

namespace App\Jobs\Reviews;

use App\Exceptions\GitHubNeedsToken;
use App\Exceptions\GitHubRequestFailed;
use App\Models\ReviewDraft;
use App\Services\Remote\RemoteAudience;
use App\Services\Reviews\ReviewDrafts;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Sends to GitHub what a person wrote or marked in their review since the last time. When GitHub cannot be reached,
 * everything stays in Yak with the reason, and the page offers to try again.
 */
class SyncReviewDraftJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const BUSY_SECONDS = 3;

    public int $tries = 1;

    public int $timeout = 170;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $draftId)
    {
        $this->onQueue('yak-interactive');
    }

    public function uniqueId(): string
    {
        return (string) $this->draftId;
    }

    public function handle(ReviewDrafts $drafts): void
    {
        $draft = ReviewDraft::query()->find($this->draftId);

        if ($draft === null) {
            return;
        }

        try {
            if (! $drafts->flush($draft)) {
                // Waiting here would hold a worker that everybody shares. Only one such job waits per review.
                self::dispatch($this->draftId)->delay(self::BUSY_SECONDS);

                return;
            }
        } catch (Throwable $exception) {
            $exception instanceof GitHubNeedsToken || $exception instanceof GitHubRequestFailed || report($exception);
            ReviewDrafts::failWaiting($draft, ReviewDrafts::reason($exception));
        }

        self::tell($draft);
    }

    /** The job was stopped before it could say how it ended. */
    public function failed(?Throwable $exception): void
    {
        $draft = ReviewDraft::query()->find($this->draftId);

        if ($draft !== null) {
            ReviewDrafts::failWaiting($draft, 'GitHub did not answer in time.');
            self::tell($draft);
        }
    }

    private static function tell(ReviewDraft $draft): void
    {
        RemoteAudience::forUser($draft->user_id, ['pull', 'draft'])->notify();
    }
}
