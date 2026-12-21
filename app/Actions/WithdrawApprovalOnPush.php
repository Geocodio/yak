<?php

namespace App\Actions;

use App\Channels\GitHub\AppService;
use App\Jobs\DismissYakApprovalJob;
use App\Models\PrReview;
use App\Models\Repository;
use Throwable;

class WithdrawApprovalOnPush
{
    public function __construct(
        private readonly AppService $github,
        private readonly EnqueuePrReview $enqueuePrReview,
    ) {}

    /**
     * Withdraws Yak's standing approval of a pull request that received a new
     * commit and reviews what is new when the repository still reviews pull requests.
     * Withdrawing is always safe, so it never depends on the repository being active.
     *
     * @param  array<string, mixed>  $pullRequest
     */
    public function handle(Repository $repository, array $pullRequest): bool
    {
        $approvals = PrReview::query()
            ->where('pr_url', (string) $pullRequest['html_url'])
            ->whereNull('dismissed_at')
            ->get()
            ->filter(fn (PrReview $review): bool => ($review->risk_assessment['event'] ?? null) === 'APPROVE');

        if ($approvals->isEmpty()) {
            return false;
        }

        foreach ($approvals as $approval) {
            try {
                $this->github->dismissPullRequestReviewOrFail(
                    (int) config('yak.channels.github.installation_id'),
                    $repository->github_full_name,
                    (int) $pullRequest['number'],
                    (int) $approval->github_review_id,
                    'New commits since Yak approved. Reviewing again.',
                );

                $approval->update(['dismissed_at' => now()]);
            } catch (Throwable $exception) {
                report($exception);
                DismissYakApprovalJob::dispatch($approval->id)->delay(now()->addSeconds(30));
            }
        }

        if ($this->enqueuePrReview->skipReason($repository, $pullRequest) === null) {
            $this->enqueuePrReview->dispatchReReview($repository, $pullRequest);
        }

        return true;
    }
}
