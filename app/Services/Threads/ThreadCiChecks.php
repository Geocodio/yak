<?php

namespace App\Services\Threads;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\TaskStop;
use App\Enums\TaskStatus;
use App\Http\Resources\KnownCiFixData;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CiFailure\KnownCiFixes;
use App\Services\DefaultBranchCi;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PullRequests\ConflictFixes;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The GitHub checks behind a thread that waits on or stopped at CI: each check
 * with its result, whether a failure also happens on the default branch, and
 * Claude's diagnosis of the failure. Null when the thread has nothing to show.
 *
 * @phpstan-import-type KnownCiFixShape from KnownCiFixData
 *
 * @phpstan-type CiCheck array{name: string, status: 'failed'|'running'|'passed'|'skipped', url: ?string, startedAt: ?string, durationSeconds: ?int, title: ?string, alsoFailsOnDefaultBranch: ?bool}
 * @phpstan-type CiChecks array{
 *     state: 'running'|'failed',
 *     pullRequestUrl: ?string,
 *     defaultBranch: string,
 *     counts: array{failing: int, passed: int, skipped: int, running: int},
 *     checks: list<CiCheck>,
 *     sharedWithDefaultBranch: bool,
 *     defaultBranchWait: ?array{since: string, limitHours: int},
 *     fix: ?KnownCiFixShape,
 *     diagnosis: ?array{why: string, next: string},
 *     canRerun: bool,
 *     baseBranch: string,
 *     behindBy: ?int,
 *     isSynced: bool,
 *     conflictFix: ?array{rowId: int, isUnderWay: bool},
 * }
 */
final class ThreadCiChecks
{
    /**
     * Seconds a cached read counts as fresh. The workflow_job webhook queues a sync as jobs change, so a page
     * view never waits on GitHub.
     */
    private const FRESH_SECONDS = 15;

    /** How long the card stands after a sync while GitHub starts CI on the merge commit. */
    private const SYNCED_SECONDS = 180;

    private const PASSING_CONCLUSIONS = ['success', 'neutral'];

    /**
     * The checks card of the thread as a cached read: null when the thread has no checks to show, otherwise
     * FetchedData whose `data` is the card (null while nothing is cached, or when GitHub has nothing to show).
     * GitHub is read by a queued job, never here.
     *
     * @return array{state: 'loading'|'ready'|'refreshing'|'unreachable', data: CiChecks|null, updatedAt: ?string, error: ?string}|null
     */
    public static function for(Thread $thread, ?User $viewer): ?array
    {
        $context = self::context($thread);

        if ($context === null) {
            return null;
        }

        [$task, $repository, $installationId] = $context;

        // The stop card of a later request that failed says what happened last, whatever the checks of the finished work say.
        // A blocked thread shows no stop card, so its checks stay.
        if ($thread->blocked_reason === null && ThreadRequestStatus::failedLaterRun($thread, $task) !== null) {
            return null;
        }

        $slug = $repository->github_full_name;
        $branch = (string) $task->branch_name;
        $defaultBranch = $repository->default_branch;
        $baseBranch = self::baseBranch($task, $repository);

        $fetched = RemoteRead::read(
            self::cacheKey($slug, $branch),
            self::FRESH_SECONDS,
            static fn (): array => self::fetchRunsOrFail($installationId, $slug, $branch, $defaultBranch, $baseBranch),
            RemoteAudience::forThread($thread),
        );

        return [...$fetched, 'data' => $fetched['data'] === null ? null : self::present($thread, $viewer, $task, $repository, $fetched['data'])];
    }

    /**
     * The task, repository and installation behind the thread's checks card, or null when the thread has none.
     *
     * @return array{0: YakTask, 1: Repository, 2: int}|null
     */
    private static function context(Thread $thread): ?array
    {
        if ($thread->is_legacy || ! $thread->isOpen()) {
            return null;
        }

        $task = ThreadTasks::head($thread);

        if ($task === null || $task->branch_name === null || ! in_array($task->status, [TaskStatus::AwaitingCi, TaskStatus::Failed, TaskStatus::Success], true)) {
            return null;
        }

        // A run that stopped for another reason keeps its own stop card, whatever its checks say. A newer turn answers the stop.
        if ($task->status === TaskStatus::Failed && (! TaskStop::isCiStop($task->stop_summary, $task->error_log) || ThreadTurns::activeTurn($thread) !== null)) {
            return null;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $repository = Repository::query()->where('slug', $task->repo)->first();

        if ($installationId === 0 || $repository === null || $repository->settings()->ciSystem() !== 'github_actions') {
            return null;
        }

        return [$task, $repository, $installationId];
    }

    /**
     * {@see fetchRuns()} for a queued refresh: a failure carries a fixed sentence, never GitHub's own text.
     *
     * @return array{runs: list<array{name: string, status: ?string, conclusion: ?string, url: ?string, startedAt: ?string, completedAt: ?string, title: ?string}>, defaultFailures: list<string>|null, behindBy?: ?int, isSynced?: bool}
     */
    public static function fetchRunsOrFail(int $installationId, string $slug, string $branch, string $defaultBranch, ?string $baseBranch = null): array
    {
        try {
            return self::fetchRuns($installationId, $slug, $branch, $defaultBranch, $baseBranch);
        } catch (ConnectionException $unanswered) {
            // The card already says that GitHub did not answer, and the next read tries again.
            Log::channel('yak')->warning('Could not read the CI checks of a branch', ['repo' => $slug, 'branch' => $branch, 'error' => $unanswered->getMessage()]);

            throw new RuntimeException('GitHub did not answer.');
        } catch (Throwable $unreadable) {
            report($unreadable);

            throw new RuntimeException('GitHub did not answer.');
        }
    }

    /**
     * Reads the branch's check runs and, when they failed, the default branch's failing checks and how many commits of
     * `$baseBranch` the branch misses. Runs in a queued job.
     *
     * @return array{runs: list<array{name: string, status: ?string, conclusion: ?string, url: ?string, startedAt: ?string, completedAt: ?string, title: ?string}>, defaultFailures: list<string>|null, behindBy?: ?int, isSynced?: bool}
     */
    public static function fetchRuns(int $installationId, string $slug, string $branch, string $defaultBranch, ?string $baseBranch = null): array
    {
        $github = app(GitHubAppService::class);

        try {
            // One slow DNS lookup uses up the short connect limit, so a read without an answer is sent once more.
            $runs = retry(
                2,
                fn (): array => $github->listCheckRuns($installationId, $slug, $branch, isTimeBounded: true),
                200,
                fn (Throwable $exception): bool => $exception instanceof ConnectionException,
            );
        } catch (RequestException $unknownBranch) {
            // A turn names its branch before it pushes anything; GitHub answers 422 for a branch it has not seen yet. Nothing ran on it.
            if ($unknownBranch->response->status() !== 422) {
                throw $unknownBranch;
            }

            return ['runs' => [], 'defaultFailures' => null];
        }

        $synced = Cache::get(self::syncedKey($slug, $branch));

        // GitHub has not merged yet, or has not started CI on the merge commit.
        if ($synced !== null && ($runs === [] || array_column($runs, 'url') === array_column($synced['runs'], 'url'))) {
            return $synced;
        }

        $isRunning = collect($runs)->contains(fn (array $run): bool => $run['status'] !== 'completed');
        $hasFailure = collect($runs)->contains(fn (array $run): bool => self::resultOf($run) === 'failed');
        $defaultFailures = null;
        $behindBy = null;

        if (! $isRunning && $hasFailure) {
            try {
                $defaultFailures = array_values(array_map(
                    fn (array $run): string => $run['name'],
                    array_filter(
                        $github->listCheckRuns($installationId, $slug, $defaultBranch, isTimeBounded: true),
                        fn (array $run): bool => self::resultOf($run) === 'failed',
                    ),
                ));
            } catch (Throwable $unreadable) {
                Log::channel('yak')->warning('Could not read the CI checks of the default branch', ['repo' => $slug, 'error' => $unreadable->getMessage()]);
            }

            try {
                $behindBy = $baseBranch === null ? null : $github->commitsBehind($installationId, $slug, $baseBranch, $branch, isTimeBounded: true);
            } catch (Throwable $unreadable) {
                Log::channel('yak')->warning('Could not read how far a branch is behind', ['repo' => $slug, 'error' => $unreadable->getMessage()]);
            }
        }

        return ['runs' => $runs, 'defaultFailures' => $defaultFailures, 'behindBy' => $behindBy];
    }

    /**
     * Keeps the last checks on the card after the base branch was merged into the branch, until CI starts on the merge
     * commit: GitHub merges in the background, and the new commit has no checks at first.
     */
    public static function markSynced(Thread $thread): void
    {
        $context = self::context($thread);

        if ($context === null) {
            return;
        }

        [$task, $repository] = $context;
        $raw = RemoteRead::lastGood(self::cacheKey($repository->github_full_name, (string) $task->branch_name));

        if ($raw !== null) {
            Cache::put(self::syncedKey($repository->github_full_name, (string) $task->branch_name), [...$raw, 'behindBy' => 0, 'isSynced' => true], self::SYNCED_SECONDS);
        }
    }

    /**
     * The branch that a sync merges into the thread's branch: the base of its pull request, else the default branch.
     */
    public static function baseBranch(YakTask $task, Repository $repository): string
    {
        return ($task->pullRequestNumber() === null ? null : self::row($task)?->pull_request_base_branch) ?? $repository->default_branch;
    }

    /**
     * The card for the runs GitHub reported; null when nothing ran or everything passed.
     *
     * @param  array{runs: list<array{name: string, status: ?string, conclusion: ?string, url: ?string, startedAt: ?string, completedAt: ?string, title: ?string}>, defaultFailures: list<string>|null, behindBy?: ?int, isSynced?: bool}  $raw
     * @return CiChecks|null
     */
    private static function present(Thread $thread, ?User $viewer, YakTask $task, Repository $repository, array $raw): ?array
    {
        $runs = $raw['runs'];
        $isRunning = collect($runs)->contains(fn (array $run): bool => $run['status'] !== 'completed');
        $hasFailure = collect($runs)->contains(fn (array $run): bool => self::resultOf($run) === 'failed');

        if ($runs === [] || (! $isRunning && ! $hasFailure)) {
            return null;
        }

        $state = $isRunning ? 'running' : 'failed';
        $waitingSince = $state === 'failed' ? self::waitingSince($task) : null;
        $defaultFailures = $state === 'failed' ? $raw['defaultFailures'] : null;
        $checks = [];

        foreach ($runs as $run) {
            $result = self::resultOf($run);
            $checks[] = [
                'name' => $run['name'],
                'status' => $result,
                'url' => $run['url'],
                'startedAt' => $run['startedAt'],
                'durationSeconds' => $run['startedAt'] !== null && $run['completedAt'] !== null ? max(0, (int) strtotime($run['completedAt']) - (int) strtotime($run['startedAt'])) : null,
                'title' => $run['title'],
                'alsoFailsOnDefaultBranch' => match (true) {
                    $result !== 'failed' => null,
                    // The same tests can run under another check name there, and Yak compared the tests.
                    $waitingSince !== null => true,
                    $defaultFailures === null => null,
                    default => in_array($run['name'], $defaultFailures, true),
                },
            ];
        }

        $order = ['failed' => 0, 'running' => 1, 'passed' => 2, 'skipped' => 3];
        usort($checks, fn (array $a, array $b): int => $order[$a['status']] <=> $order[$b['status']]);

        $failing = array_values(array_filter($checks, fn (array $check): bool => $check['status'] === 'failed'));
        $row = self::row($task);
        $hasEnded = $task->pr_merged_at !== null || $task->pr_closed_at !== null;

        return [
            'state' => $state,
            'pullRequestUrl' => $task->pr_url,
            'defaultBranch' => $repository->default_branch,
            'counts' => [
                'failing' => count($failing),
                'passed' => count(array_filter($checks, fn (array $check): bool => $check['status'] === 'passed')),
                'skipped' => count(array_filter($checks, fn (array $check): bool => $check['status'] === 'skipped')),
                'running' => count(array_filter($checks, fn (array $check): bool => $check['status'] === 'running')),
            ],
            'checks' => $checks,
            'sharedWithDefaultBranch' => $state === 'failed' && $failing !== [] && collect($failing)->every(fn (array $check): bool => $check['alsoFailsOnDefaultBranch'] === true),
            'defaultBranchWait' => $waitingSince !== null ? ['since' => $waitingSince->toIso8601String(), 'limitHours' => DefaultBranchCi::WAIT_LIMIT_HOURS] : null,
            'fix' => $state === 'failed' ? self::fix($task) : null,
            'diagnosis' => $state === 'failed' ? $task->ci_diagnosis : null,
            'canRerun' => $state === 'failed' && app(ThreadAccess::class)->canDrive($viewer, $thread),
            'baseBranch' => self::baseBranch($task, $repository),
            'behindBy' => $state === 'failed' && ! $hasEnded ? ($raw['behindBy'] ?? null) : null,
            'isSynced' => $state === 'failed' && ($raw['isSynced'] ?? false),
            'conflictFix' => $row?->hasOpenPullRequest() === true ? ['rowId' => $row->id, 'isUnderWay' => ConflictFixes::isActive($row)] : null,
        ];
    }

    /**
     * When Yak started to wait for the default branch: on the task while its run waits for CI, on the repo row for a later push.
     */
    private static function waitingSince(YakTask $task): ?CarbonInterface
    {
        $holder = $task->waiting_on_default_branch_at !== null
            ? $task
            : ThreadRepository::query()->where('thread_id', $task->thread_id)->where('repo', $task->repo)->whereNotNull('waiting_on_default_branch_at')->first();

        // A wait for a fix in another thread says nothing about the default branch.
        return filled($holder?->awaited_fix_task_ids) ? null : $holder?->waiting_on_default_branch_at;
    }

    private static function row(YakTask $task): ?ThreadRepository
    {
        return ThreadRepository::query()->where('thread_id', $task->thread_id)->where('repo', $task->repo)->first();
    }

    /**
     * The fix in another thread that covers every failing check, or null.
     *
     * @return KnownCiFixShape|null
     */
    private static function fix(YakTask $task): ?array
    {
        $row = self::row($task);
        $fixes = $row === null ? [] : app(KnownCiFixes::class)->forRow($row);

        return $fixes === [] || count($fixes) < count(KnownCiFixes::failingNames($row->ci_checks ?? [])) ? null : array_first(KnownCiFixData::all($fixes));
    }

    /**
     * Reads the thread's checks from GitHub now and stores them for the card. Runs in a queued job. True when
     * what the card shows differs from the last sync, or the read failed, so open pages need to reload.
     */
    public static function sync(Thread $thread): bool
    {
        $context = self::context($thread);

        if ($context === null) {
            return self::rememberFingerprint($thread, 'none');
        }

        [$task, $repository, $installationId] = $context;
        $key = self::cacheKey($repository->github_full_name, (string) $task->branch_name);

        try {
            $raw = self::fetchRuns($installationId, $repository->github_full_name, (string) $task->branch_name, $repository->default_branch, self::baseBranch($task, $repository));
        } catch (Throwable $unreadable) {
            Log::channel('yak')->warning('Could not read the CI checks of a thread', ['thread_id' => $thread->id, 'error' => $unreadable->getMessage()]);
            RemoteRead::putFailure($key, 'GitHub did not answer.');
            self::rememberFingerprint($thread, 'unreachable');

            // Every failed read is news: a card that was refreshing, or a Retry the person pressed, waits for this answer.
            return true;
        }

        RemoteRead::put($key, $raw);
        $checks = self::present($thread, null, $task, $repository, $raw);

        return self::rememberFingerprint($thread, $checks === null ? 'none' : substr(md5(json_encode([
            $checks['state'],
            $checks['behindBy'],
            $checks['isSynced'],
            array_map(fn (array $check): array => [$check['name'], $check['status']], $checks['checks']),
        ], JSON_THROW_ON_ERROR)), 0, 12));
    }

    /**
     * Stores a short fingerprint of what the CI card of the thread shows, the same for every viewer.
     * True when it differs from the one stored before.
     */
    private static function rememberFingerprint(Thread $thread, string $fingerprint): bool
    {
        if (Cache::get(self::fingerprintKey($thread->id)) === $fingerprint) {
            return false;
        }

        Cache::put(self::fingerprintKey($thread->id), $fingerprint, now()->addDay());

        return true;
    }

    /**
     * The fingerprint {@see rememberFingerprint()} stored last, or null before the first read.
     */
    public static function fingerprint(int $threadId): ?string
    {
        return Cache::get(self::fingerprintKey($threadId));
    }

    private static function fingerprintKey(int $threadId): string
    {
        return "thread-ci-checks-fingerprint:{$threadId}";
    }

    /**
     * @param  array{status: ?string, conclusion: ?string}  $run
     * @return 'failed'|'running'|'passed'|'skipped'
     */
    private static function resultOf(array $run): string
    {
        return match (true) {
            $run['status'] !== 'completed' => 'running',
            in_array($run['conclusion'], self::PASSING_CONCLUSIONS, true) => 'passed',
            $run['conclusion'] === 'skipped' => 'skipped',
            default => 'failed',
        };
    }

    private static function syncedKey(string $slug, string $ref): string
    {
        return 'thread-ci-synced:' . strtolower($slug) . ':' . $ref;
    }

    private static function cacheKey(string $slug, string $ref): string
    {
        return 'thread-ci-checks:' . strtolower($slug) . ':' . $ref;
    }
}
