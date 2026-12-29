<?php

namespace App\Jobs\Reviews;

use App\Exceptions\ReviewCopyRefused;
use App\Models\Repository;
use App\Services\Reviews\App\ReviewCasePicking;
use App\Services\Reviews\App\ReviewPullRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Reads the head of a pull request and picks the cases for it. */
class StartReviewCasesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 30;

    public function __construct(public int $repositoryId, public int $number, public bool $isRetry = false, public ?string $pushedSha = null) {}

    public function handle(ReviewPullRequest $pullRequests, ReviewCasePicking $picking): void
    {
        $repository = Repository::query()->withoutVisibilityScope()->find($this->repositoryId);

        if ($repository === null) {
            return;
        }

        try {
            $pullRequest = $pullRequests->read($repository, $this->number);
        } catch (ReviewCopyRefused) {
            // The copy of the person says why.
            return;
        }

        // A later push has a job of its own.
        if ($this->pushedSha !== null && $this->pushedSha !== $pullRequest['headSha']) {
            return;
        }

        $picking->pick($repository, $this->number, $pullRequest['headSha'], $pullRequest['baseSha'], isRetry: $this->isRetry);
    }
}
