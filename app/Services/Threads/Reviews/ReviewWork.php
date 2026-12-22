<?php

namespace App\Services\Threads\Reviews;

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\ReviewStatusData;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\ThreadReviews;
use Illuminate\Support\Collection;

/**
 * What is left of Yak's review of a pull request, for a whole list at once: the same answer as the header of the thread.
 * While something is left, the pull request is not ready to merge. `fixing` and `reviewing` are Yak's own work, also
 * between two turns when nothing runs. `left_open` are findings that Yak stopped on, so a person has to act.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 *
 * @phpstan-type ReviewWorkState 'fixing'|'reviewing'|'left_open'
 */
final class ReviewWork
{
    /**
     * What is left of the review of each open pull request, by id of its row. {@see ReviewStatusData} reads one
     * pull request at a time, so it is asked only about those where something is left to do.
     *
     * @param  Collection<int, ThreadRepository>  $repositories
     * @param  array<string, array{holders: Collection<int, ThreadRepository>, review: ReviewRow}>|null  $openReviews  {@see openReviews()} when the caller has it already
     * @return array<int, ReviewWorkState>
     */
    public static function for(Collection $repositories, ?array $openReviews = null): array
    {
        if ($repositories->isEmpty()) {
            return [];
        }

        $openReviews ??= self::openReviews($repositories);
        $work = array_map(fn (): string => 'reviewing', self::reviewingRows($repositories));
        $statuses = [];

        foreach ($repositories as $repository) {
            $url = (string) $repository->pull_request_url;
            $open = $openReviews[$url] ?? null;

            if (isset($work[$repository->id]) || $open === null || ! self::hasWorkLeft($open['holders'], $open['review'])) {
                continue;
            }

            $status = $statuses[$url] ??= ReviewStatusData::for($open['holders']->firstOrFail(), $open['review']);

            if ($status['tone'] === 'work') {
                $work[$repository->id] = $status['key'] === 'fixing' ? 'fixing' : 'reviewing';
            } elseif (in_array($status['key'], ['needs_you', 'blocked', 'paused', 'failed'], true) && $status['counts']['toFix'] + $status['counts']['stuck'] + $status['counts']['questions'] > 0) {
                $work[$repository->id] = 'left_open';
            }
        }

        return $work;
    }

    /**
     * The review of each open pull request, by its URL, read for all of them at once from the database.
     *
     * @param  Collection<int, ThreadRepository>  $repositories
     * @return array<string, array{holders: Collection<int, ThreadRepository>, review: ReviewRow}>
     */
    public static function openReviews(Collection $repositories): array
    {
        $urls = $repositories
            ->filter(fn (ThreadRepository $repository): bool => $repository->pull_request_url !== null && in_array(PullRequestLinkData::fromRow($repository)['state'], ['open', 'draft'], true))
            ->pluck('pull_request_url')->unique();

        if ($urls->isEmpty()) {
            return [];
        }

        $holders = ThreadRepository::query()
            ->whereIn('pull_request_url', $urls->all())
            ->where('role', '!=', RepositoryRole::Context->value)
            ->orderBy('id')
            ->get()
            ->groupBy('pull_request_url');
        $reviews = [];

        foreach (app(ThreadReviews::class)->forPullRequestRows($holders->map(fn (Collection $rows): ThreadRepository => $rows->firstOrFail())->values()) as $review) {
            $reviews[$review['pullRequest']['url']] = $review;
        }

        $open = [];

        foreach ($holders as $url => $rows) {
            $open[$url] = ['holders' => $rows, 'review' => $reviews[$url]];
        }

        return $open;
    }

    /**
     * Whether anything can be left of the review, told from the review and the rows that hold the pull request. Which of
     * them owns it is not known here, so what one of them says is enough to ask.
     *
     * @param  Collection<int, ThreadRepository>  $holders
     * @param  ReviewRow  $review
     */
    private static function hasWorkLeft(Collection $holders, array $review): bool
    {
        return $holders->contains(fn (ThreadRepository $row): bool => $row->review_fix_run_id !== null)
            // Nobody reviews the new commits of a backlog pull request by themselves.
            || ($review['isBehindHead'] && ! $holders->every(fn (ThreadRepository $row): bool => ReviewLoop::isHeldBacklog($row)))
            || $review['findings']['open'] > 0
            || in_array($review['state'], ['queued', 'reviewing', 'deep_running', 'deep_held'], true)
            || array_any($review['teammates'], fn (array $teammate): bool => $teammate['openThreads'] > 0 || $teammate['state'] === 'changes_requested');
    }

    /**
     * Pull request rows whose current head Yak's review still works on, keyed by row id.
     *
     * @param  Collection<int, ThreadRepository>  $repositories
     * @return array<int, bool>
     */
    private static function reviewingRows(Collection $repositories): array
    {
        $open = $repositories->filter(fn (ThreadRepository $repository): bool => $repository->pull_request_state === 'open' && $repository->pull_request_url !== null && $repository->pull_request_head_sha !== null);

        if ($open->isEmpty()) {
            return [];
        }

        $heads = YakTask::query()
            ->where('mode', TaskMode::Review)
            ->whereIn('status', [TaskStatus::Pending, TaskStatus::Running, TaskStatus::Retrying])
            ->whereIn('pr_url', $open->pluck('pull_request_url')->unique()->all())
            ->get(['pr_url', 'context'])
            ->map(fn (YakTask $task): string => $task->pr_url . '@' . (json_decode((string) $task->getRawOriginal('context'), true)['head_sha'] ?? ''))
            ->flip();

        return $open->filter(fn (ThreadRepository $repository): bool => $heads->has($repository->pull_request_url . '@' . $repository->pull_request_head_sha))
            ->mapWithKeys(fn (ThreadRepository $repository): array => [$repository->id => true])
            ->all();
    }
}
