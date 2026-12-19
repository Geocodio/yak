<?php

namespace App\Console\Commands;

use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Models\Repository;
use App\Models\ThreadRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Teammates' reviews are stored from review webhooks, so pull requests open before that started show none until
 * the next review event. A migration runs it once during the deploy that added the sync; run it again by hand to resync.
 */
#[Signature('yak:sync-teammate-reviews')]
#[Description('Queue a sync of the teammate reviews of every open pull request a thread holds')]
class SyncTeammateReviewsCommand extends Command
{
    public function handle(): int
    {
        $pullRequests = ThreadRepository::query()
            ->where('pull_request_state', 'open')
            ->whereNotNull('pull_request_number')
            ->distinct()
            ->get(['repo', 'pull_request_number']);

        foreach ($pullRequests as $pullRequest) {
            SyncPullRequestReviewThreadsJob::dispatch(Repository::githubNameFor($pullRequest->repo), (int) $pullRequest->pull_request_number);
        }

        $this->line("Queued {$pullRequests->count()} pull requests.");

        return self::SUCCESS;
    }
}
