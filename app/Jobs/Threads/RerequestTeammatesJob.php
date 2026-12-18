<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Asks the teammates who requested changes to review again, once per address round. When the follow-up review stopped
 * on the usage limit, a note on the pull request says why they are asked before Yak finished.
 */
class RerequestTeammatesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $roundId, public readonly bool $isAfterUsageLimit)
    {
        $this->onQueue('yak-interactive');
    }

    public function handle(AppService $github): void
    {
        $round = ReviewAddressRound::query()->find($this->roundId);

        if ($round === null || $round->rerequested_at !== null) {
            return;
        }

        $logins = $round->teammates ?? [];
        $state = $round->state;
        $round->update(['state' => 'done', 'rerequested_at' => now()]);

        if ($logins === []) {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $repoFullName = Repository::githubNameFor($round->repo);

        try {
            $github->requestReviewers($installationId, $repoFullName, $round->pr_number, $logins);

            if ($this->isAfterUsageLimit) {
                $github->commentOnPullRequest($installationId, $repoFullName, $round->pr_number, "Yak's follow-up review stopped at the account's usage limit. The fixes are pushed, so the reviewers who asked for changes are asked to look again now; Yak reviews again once the limit resets.");
            }
        } catch (Throwable $exception) {
            $round->update(['rerequested_at' => null, 'state' => $state]);

            throw $exception;
        } finally {
            ThreadPageRevision::bump($round->thread_id);
        }
    }
}
