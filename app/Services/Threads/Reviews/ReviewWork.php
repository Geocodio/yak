<?php

namespace App\Services\Threads\Reviews;

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TeleportState;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\ReviewStatusData;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
    /** How long an answer is kept while its facts stay the same. */
    private const int REMEMBER_MINUTES = 60;

    /** How long an answer is kept that can change by the clock alone: the quiet time before a review, or a round that ends. */
    private const int REMEMBER_TIMED_MINUTES = 5;

    /**
     * What is left of the review of each open pull request, by id of its row. {@see ReviewStatusData} reads one
     * pull request at a time, in dozens of queries, so it is asked only where something can be left, and its answer is
     * kept until the facts behind it change.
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
        $asked = array_filter($openReviews, fn (array $open): bool => self::hasWorkLeft($open['holders'], $open['review']));
        $urls = $repositories->reject(fn (ThreadRepository $repository): bool => isset($work[$repository->id]))->pluck('pull_request_url')->unique()->all();
        $states = self::states(array_intersect_key($asked, array_flip(array_filter($urls))));

        foreach ($repositories as $repository) {
            $state = $states[(string) $repository->pull_request_url] ?? null;

            if ($state !== null) {
                $work[$repository->id] ??= $state;
            }
        }

        return $work;
    }

    /**
     * Drops the kept answer, for a change that only the review loop knows about.
     */
    public static function forget(string $prUrl): void
    {
        Cache::forget(self::key($prUrl));
    }

    /**
     * @param  array<string, array{holders: Collection<int, ThreadRepository>, review: ReviewRow}>  $openReviews
     * @return array<string, ReviewWorkState|null> by pull request URL
     */
    private static function states(array $openReviews): array
    {
        if ($openReviews === []) {
            return [];
        }

        $facts = self::facts($openReviews);
        $visibleIds = Thread::query()->whereIn('id', self::threadIds($openReviews))->pluck('id');
        $kept = Cache::many(array_map(self::key(...), array_keys($openReviews)));
        $states = [];
        $new = [];

        foreach ($openReviews as $url => $open) {
            // The review loop reads only the turns that the person may see, so people who see other threads share no answer.
            $audience = $open['holders']->pluck('thread_id')->intersect($visibleIds)->unique()->sort()->implode(',');
            $answers = $kept[self::key($url)] ?? null;
            $answers = is_array($answers) && $answers['facts'] === $facts[$url] ? $answers['byAudience'] : [];

            if (isset($answers[$audience]) && $answers[$audience]['until'] > now()->getTimestamp()) {
                $states[$url] = $answers[$audience]['state'];

                continue;
            }

            $states[$url] = $state = self::stateOf($open['holders']->firstOrFail(), $open['review']);
            $isTimed = $state === 'reviewing' || ($state === null && $open['review']['isBehindHead']);
            $answers[$audience] = ['state' => $state, 'until' => now()->addMinutes($isTimed ? self::REMEMBER_TIMED_MINUTES : self::REMEMBER_MINUTES)->getTimestamp()];
            $new[self::key($url)] = ['facts' => $facts[$url], 'byAudience' => $answers];
        }

        if ($new !== []) {
            Cache::putMany($new, now()->addMinutes(self::REMEMBER_MINUTES));
        }

        return $states;
    }

    /**
     * @param  ReviewRow  $review
     * @return ReviewWorkState|null
     */
    private static function stateOf(ThreadRepository $row, array $review): ?string
    {
        $status = ReviewStatusData::for($row, $review);
        $counts = $status['counts'];

        return match (true) {
            $status['key'] === 'fixing' => 'fixing',
            // A reviewed pull request can still be at work on something else: a branch that gets a merged fix.
            $status['tone'] === 'work' && $status['key'] !== 'reviewed' => 'reviewing',
            in_array($status['key'], ['needs_you', 'blocked', 'paused', 'failed'], true)
                // A pushed fix leaves the count, but its finding stays open until a review has confirmed it.
                && ($counts['toFix'] + $counts['stuck'] + $counts['questions'] > 0 || ReviewStatusData::hasUnsettledFindings($row, $review)) => 'left_open',
            default => null,
        };
    }

    /**
     * One short string per pull request that changes whenever what {@see ReviewStatusData} reads about it changes, in
     * six queries for all of them. The page revision of a thread counts most changes its header shows, so it stands for
     * the plan, the question cards and the presses.
     *
     * @param  array<string, array{holders: Collection<int, ThreadRepository>, review: ReviewRow}>  $openReviews
     * @return array<string, string> by pull request URL
     */
    private static function facts(array $openReviews): array
    {
        $threadIds = self::threadIds($openReviews);
        $threads = DB::table('threads')->whereIn('id', $threadIds)->get(['id', 'status', 'page_revision', 'blocked_reason', 'queue_paused_reason', 'open_questions', 'owner_side'])->keyBy('id');
        $turns = DB::table('task_runs')->whereIn('thread_id', $threadIds)->whereIn('turn_state', ThreadTurns::ACTIVE_STATES)->groupBy('thread_id')->selectRaw('thread_id, max(id) as run_id')->pluck('run_id', 'thread_id');
        $items = DB::table('review_address_items')->whereIn('pr_url', array_keys($openReviews))->groupBy('pr_url')->selectRaw('pr_url, count(*) as total, max(id) as latest, max(updated_at) as changed_at')->get()->keyBy('pr_url');
        $tasks = DB::table('tasks')->whereIn('id', DB::table('tasks')->whereIn('thread_id', $threadIds)->groupBy('thread_id')->selectRaw('max(id)'))->get(['id', 'thread_id', 'status', 'updated_at'])->keyBy('thread_id');
        $messages = DB::table('pending_steering_messages')->join('tasks', 'tasks.id', '=', 'pending_steering_messages.root_task_id')->whereIn('tasks.thread_id', $threadIds)->groupBy('tasks.thread_id')->selectRaw('tasks.thread_id, count(*) as total, max(pending_steering_messages.id) as latest')->get()->keyBy('thread_id');
        $moving = DB::table('teleports')->whereIn('thread_id', $threadIds)->whereIn('state', TeleportState::nonTerminal())->pluck('id', 'thread_id');

        return array_map(fn (array $open): string => md5(serialize([
            $open['review'],
            $items->get($open['review']['pullRequest']['url']),
            $open['holders']->map(fn (ThreadRepository $row): array => [$row->getAttributes(), ...array_map(fn (Collection $known): mixed => $known->get($row->thread_id), [$threads, $turns, $tasks, $messages, $moving])])->all(),
        ])), $openReviews);
    }

    /**
     * @param  array<string, array{holders: Collection<int, ThreadRepository>, review: ReviewRow}>  $openReviews
     * @return list<int>
     */
    private static function threadIds(array $openReviews): array
    {
        return array_values(array_unique(array_merge(...array_map(fn (array $open): array => array_map(fn (ThreadRepository $row): int => $row->thread_id, $open['holders']->all()), array_values($openReviews)))));
    }

    private static function key(string $prUrl): string
    {
        return 'review-work:' . sha1($prUrl);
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
