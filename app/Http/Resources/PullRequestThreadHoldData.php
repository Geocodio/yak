<?php

namespace App\Http\Resources;

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Models\PrReview;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadReviewFlow;
use App\Services\Threads\ThreadReviews;

/**
 * Whether a thread holds a pull request, for the pull request's review page and the new-thread form. Yak never fixes or
 * replies on a pull request no thread holds: the page offers to start a thread that takes it over, with the request to
 * address its review filled in. Null while thread reviews are off.
 */
final class PullRequestThreadHoldData
{
    /**
     * @return array{isHeld: bool, threadUrl: ?string, startUrl: ?string}|null
     */
    public static function for(string $repoSlug, int $number, ?User $viewer): ?array
    {
        if (! ThreadReviewFlow::enabled()) {
            return null;
        }

        $holder = ThreadRepository::query()->where('repo', $repoSlug)->where('pull_request_number', $number)->where('role', '!=', RepositoryRole::Context->value)->latest('id')->value('thread_id');

        if ($holder === null) {
            return ['isHeld' => false, 'threadUrl' => null, 'startUrl' => route('threads.new', ['address' => "{$repoSlug}#{$number}"])];
        }

        $root = Thread::query()->withoutGlobalScopes()->whereKey($holder)->first()?->rootThread();
        $visible = $root === null ? null : Thread::query()->visibleTo($viewer)->whereKey($root->id)->value('public_id');

        return ['isHeld' => true, 'threadUrl' => $visible === null ? null : route('threads.show', $visible), 'startUrl' => null];
    }

    /**
     * What the new-thread form fills in for `?address=acme/app#214`: the pull request to take over and the request.
     *
     * @return array{work: array{repo: string, branch: string, pullRequest: array{number: int, title: string}, thread: null}, text: string}|null
     */
    public static function start(?string $address): ?array
    {
        if (! ThreadReviewFlow::enabled() || $address === null || preg_match('/^([\w.-]+\/[\w.-]+)#(\d+)$/', $address, $match) !== 1) {
            return null;
        }

        [, $repo, $number] = $match;
        // Scoped reads: the form fills in only a review and task the viewer may see.
        $review = PrReview::query()->where('repo', $repo)->where('pr_number', (int) $number)->latest('id')->first();
        $task = $review === null ? null : YakTask::query()->where('mode', TaskMode::Review)->where('pr_url', $review->pr_url)->whereNotNull('branch_name')->latest('id')->first();

        if ($review === null || $task === null) {
            return null;
        }

        return [
            'work' => ['repo' => $repo, 'branch' => (string) $task->branch_name, 'pullRequest' => ['number' => (int) $number, 'title' => (string) preg_replace('/^Review PR #\d+:?\s*/', '', (string) $task->description)], 'thread' => null],
            'text' => "Address the review feedback on #{$number}",
        ];
    }

    /**
     * Yak's review of an open pull request in the new-thread list, read from what is stored: how many findings are open.
     *
     * @return array{isReviewed: bool, openFindings: int, mustFix: int}|null
     */
    public static function reviewOf(string $pullRequestUrl): ?array
    {
        if (! ThreadReviewFlow::enabled()) {
            return null;
        }

        // Only a review the viewer may see is counted.
        if (! PrReview::query()->where('pr_url', $pullRequestUrl)->whereNull('dismissed_at')->exists()) {
            return ['isReviewed' => false, 'openFindings' => 0, 'mustFix' => 0];
        }

        $open = app(ThreadReviews::class)->openFindings($pullRequestUrl);

        return [
            'isReviewed' => true,
            'openFindings' => $open->count(),
            'mustFix' => $open->filter(fn ($finding): bool => ! $finding->is_question && $finding->severity === 'must_fix')->count(),
        ];
    }
}
