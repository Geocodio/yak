<?php

namespace App\Services\Threads\PullRequests;

use App\Exceptions\ThreadActionRefused;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\ThreadStateRule;

/**
 * The desktop menu merges only what is clean, judged from the facts Yak already holds (no GitHub call in the
 * request). Anything else is refused with a reason, so the app opens the thread instead.
 */
class CleanMergeCheck
{
    public function __construct(private readonly MergeOrder $mergeOrder) {}

    /**
     * The head commit of every open pull request, by row id, when all of them are clean to merge.
     *
     * @return array<int, string>
     *
     * @throws ThreadActionRefused
     */
    public function headShasOrRefuse(Thread $thread, User $user): array
    {
        if ($user->github_access_token === null) {
            throw ThreadActionRefused::because(ThreadActionRefused::GITHUB_TOKEN_NEEDED, 'Connect your GitHub account to merge as yourself.');
        }

        $rows = $this->mergeOrder->forThread($thread)->filter(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest());
        ThreadRepository::loadChecksSettings($rows);

        if ($rows->isEmpty()) {
            throw ThreadActionRefused::because(ThreadActionRefused::MERGE_NOT_CLEAN, 'There is no open pull request to merge.');
        }

        $heads = [];

        foreach ($rows as $row) {
            $isClean = ! $row->pull_request_is_draft && $row->pull_request_head_sha !== null && ThreadStateRule::canMergeNow([
                'state' => 'open',
                'ciStatus' => PullRequestLinkData::fromRow($row)['ciStatus'],
                'mergeableState' => $row->pull_request_mergeable_state,
                'hasRequiredChecks' => (bool) $row->base_has_required_checks,
                'isYakReviewRunning' => false,
                'isYakFixing' => false,
                'hasOpenReviewFindings' => false,
                'isReviewedByViewer' => false,
                'isReviewRequestedFromViewer' => false,
                'hasChangesRequested' => false,
                'requestedReviewers' => [],
            ]);

            if (! $isClean) {
                throw ThreadActionRefused::because(ThreadActionRefused::MERGE_NOT_CLEAN, "Pull request #{$row->pull_request_number} is not ready to merge. Open the thread to see why.", ['number' => $row->pull_request_number]);
            }

            $heads[$row->id] = (string) $row->pull_request_head_sha;
        }

        return $heads;
    }
}
