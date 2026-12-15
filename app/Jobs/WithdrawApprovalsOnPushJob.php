<?php

namespace App\Jobs;

use App\Actions\WithdrawApprovalOnPush;
use App\Models\PrReview;
use App\Models\Repository;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Dismisses Yak's approval of a pull request that received a new commit. It has no lock and no deadline, retries with
 * backoff, and when every attempt fails it hands each open approval of the pull request to DismissYakApprovalJob, so
 * an approval never outlives the commit it was given for.
 */
class WithdrawApprovalsOnPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 25;

    /**
     * @param  array<string, mixed>  $pullRequest  the `pull_request` object of the webhook payload
     */
    public function __construct(public readonly int $repositoryId, public readonly array $pullRequest)
    {
        $this->onQueue('default');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 120, 600];
    }

    public function handle(WithdrawApprovalOnPush $withdraw): void
    {
        $repository = Repository::find($this->repositoryId);

        if ($repository !== null) {
            $withdraw->handle($repository, $this->pullRequest);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Withdrawing Yak approvals on a push failed after all attempts; dismissing them directly', [
            'repository_id' => $this->repositoryId,
            'pr_url' => $this->pullRequest['html_url'] ?? null,
            'error' => $exception->getMessage(),
        ]);
        report($exception);

        PrReview::query()
            ->where('pr_url', (string) ($this->pullRequest['html_url'] ?? ''))
            ->whereNull('dismissed_at')
            ->get()
            ->filter(fn (PrReview $review): bool => ($review->risk_assessment['event'] ?? null) === 'APPROVE')
            ->each(fn (PrReview $review) => DismissYakApprovalJob::dispatch($review->id));
    }
}
