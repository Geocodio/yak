<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService;
use App\Enums\TaskMode;
use App\Http\Resources\ReviewStatusData;
use App\Models\Repository;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadReviews;
use App\Support\ReviewWording;
use App\Support\TaskPageUrl;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Puts the review status of a pull request on its "Yak check" check, whether or not the deep review is on. It is
 * queued only when the status key, the conclusion or the head commit changed since the check last said so. The check never fails: an
 * open finding ends it neutral, so it cannot block a merge. A head that has no review yet gets no check, so a required
 * check stays pending until a review starts, as it does without the loop.
 */
class UpdateReviewCheckJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    private const REMEMBER_DAYS = 14;

    public int $tries = 3;

    /** A lock whose job was lost must not silence the check for good. */
    public int $uniqueFor = 300;

    public function __construct(public readonly string $pullRequestUrl)
    {
        $this->onQueue('yak-interactive');
    }

    /**
     * Queues the job when the row's status is a different one from the check's.
     */
    public static function dispatchWhenChanged(ThreadRepository $row): void
    {
        $sha = (string) $row->pull_request_head_sha;
        $check = self::checkOf($row);

        if ($sha === '' || $check === null || Cache::get(self::postedKey((string) $row->pull_request_url)) === "{$sha}:{$check['key']}:{$check['conclusion']}") {
            return;
        }

        self::dispatch((string) $row->pull_request_url);
    }

    /**
     * What the check says for the row's head now, or null when it says nothing. A head that no review covered keeps no check
     * (a required check stays pending) whatever the status says, unless a review of it runs.
     *
     * @return array{key: string, status: 'in_progress'|'completed', conclusion: ?string, title: string, summary: string}|null
     */
    private static function checkOf(ThreadRepository $row): ?array
    {
        $review = app(ThreadReviews::class)->forPullRequestRows(new Collection([$row]))[0] ?? null;
        $key = ReviewStatusData::for($row, $review)['key'];

        if ($review === null || in_array($key, ReviewWording::CHECK_SILENT, true)) {
            return null;
        }

        $isClean = $review['counts']['mustFix'] + $review['counts']['shouldFix'] + $review['counts']['questions'] === 0 && $review['state'] !== 'deep_failed';
        $check = ReviewWording::checkFor($key, $isClean);

        // Only a running review ends the check of a head nobody reviewed; any other status would leave it hanging or passed.
        if (($review['reviewedSha'] === null || $review['isBehindHead']) && $key !== 'reviewing') {
            return null;
        }

        return ['key' => $key, ...$check];
    }

    public function uniqueId(): string
    {
        return $this->pullRequestUrl;
    }

    public function handle(AppService $github, ReviewLoop $loop): void
    {
        $row = $loop->rowOf($this->pullRequestUrl);
        $sha = (string) $row?->pull_request_head_sha;
        $repository = $row === null ? null : Repository::query()->where('slug', $row->repo)->first();

        if ($row === null || $sha === '' || $repository === null) {
            return;
        }

        $check = self::checkOf($row);

        if ($check === null) {
            return;
        }

        $task = YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->where('pr_url', $this->pullRequestUrl)->latest('id')->first();
        $changes = array_filter([
            // A run from before the check was renamed takes the name that branch rules require.
            'name' => ReviewWording::CHECK_NAME,
            'status' => $check['status'],
            'conclusion' => $check['conclusion'],
            'completed_at' => $check['status'] === 'completed' ? now()->toIso8601String() : null,
            'output' => ['title' => $check['title'], 'summary' => $check['summary']],
        ], fn (mixed $value): bool => $value !== null);
        $installationId = (int) config('yak.channels.github.installation_id');
        $runKey = self::runKey($this->pullRequestUrl, $sha);
        $runId = Cache::get($runKey) ?? $this->runOfReviewTask($sha);
        $isDone = $runId !== null && $github->updateCheckRun($installationId, $repository->github_full_name, (int) $runId, $changes);

        if (! $isDone) {
            $runId = $github->createCheckRun($installationId, $repository->github_full_name, array_filter([
                'head_sha' => $sha,
                'details_url' => $task === null ? null : TaskPageUrl::forGitHub($task),
                ...$changes,
            ], fn (mixed $value): bool => $value !== null));
        }

        if ($runId !== null) {
            Cache::put($runKey, $runId, now()->addDays(self::REMEMBER_DAYS));
            Cache::put(self::postedKey($this->pullRequestUrl), "{$sha}:{$check['key']}:{$check['conclusion']}", now()->addDays(self::REMEMBER_DAYS));
        }
    }

    /**
     * The check run the deep review's own start made for this head, so one head has one "Yak check" check.
     */
    private function runOfReviewTask(string $sha): ?int
    {
        $tasks = YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->where('pr_url', $this->pullRequestUrl)->latest('id')->limit(5)->get();

        foreach ($tasks as $task) {
            $context = json_decode((string) $task->context, true);

            if (is_array($context) && ($context['head_sha'] ?? null) === $sha && isset($context['review_check_run_id'])) {
                return (int) $context['review_check_run_id'];
            }
        }

        return null;
    }

    private static function postedKey(string $url): string
    {
        return 'yak-check-posted:' . sha1($url);
    }

    private static function runKey(string $url, string $sha): string
    {
        return 'review-check-run:' . sha1($url) . ":{$sha}";
    }
}
