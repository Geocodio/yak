<?php

namespace App\Services\CiFailure;

use App\DataTransferObjects\KnownCiFix;
use App\Enums\TaskStatus;
use App\Models\CiFailureClaim;
use App\Models\FlakyTestClaim;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Support\ReviewWording;
use App\Support\UntrustedFence;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Answers "does Yak already fix this failing check in another thread?" from the claims that the CI failure and flaky
 * test automations keep. Reads stored data only. A job without test names matches by its name, so a branch that fails
 * the same job for a reason of its own matches too; it shows once the branch has the fix and still fails.
 *
 * @phpstan-type FailingCheck array{name: string, state: string, testClasses?: list<string>}
 */
class KnownCiFixes
{
    /** The threads that make such fixes. They never wait for each other. */
    private const array FIX_SOURCES = [CiFailureTaskCreator::SOURCE, 'flaky-test'];

    /** Older claims are not read. A fix that takes longer than this no longer counts as under way. */
    private const int CLAIM_DAYS = 30;

    /**
     * The fix of each failing check of a thread's branch, by check name. A check that nobody fixes is not in it.
     *
     * @return array<string, KnownCiFix>
     */
    public function forRow(ThreadRepository $row): array
    {
        if ($row->ci_status !== 'failing') {
            return [];
        }

        $names = self::failingNames($row->ci_checks ?? []);
        $holder = $names === [] ? null : $this->holderOfWait($row);
        $awaited = $holder->awaited_fix_task_ids ?? [];

        if ($holder !== null && $this->awaitedState($holder) === 'merged') {
            $task = $this->tasks($awaited)->firstOrFail();

            // A later push took the merged pull request off the task, and one that the task has now is another one.
            return array_fill_keys($names, $task->pr_merged_at !== null ? KnownCiFix::of($task, 'merged', isAwaited: true) : new KnownCiFix($task->id, 'merged', null, null, isAwaited: true));
        }

        return $this->covering($row->repo, $row->ci_checks ?? [], $row->thread_id, $awaited);
    }

    /**
     * @param  array<int, FailingCheck>  $checks
     * @param  list<int>  $awaited  the tasks of the fixes that the branch waits for
     * @return array<string, KnownCiFix>
     */
    public function covering(string $repo, array $checks, ?int $threadId, array $awaited = []): array
    {
        $names = self::failingNames($checks);

        if ($names === [] || ($threadId !== null && YakTask::query()->withoutGlobalScopes()->where('thread_id', $threadId)->whereIn('source', self::FIX_SOURCES)->exists())) {
            return [];
        }

        [$byJob, $byTestClass] = $this->fixesUnderWay($repo, $threadId);
        $fixes = [];

        foreach ($checks as $check) {
            // Without the key the output of the check was never read, so nobody knows whether a test of the branch failed.
            if (! in_array($check['name'], $names, true) || ! isset($check['testClasses'])) {
                continue;
            }

            $classes = $check['testClasses'];
            // One test that nobody fixes keeps the whole job red.
            $isCovered = $classes === [] ? isset($byJob[$check['name']]) : array_all($classes, fn (string $class): bool => isset($byTestClass[$class]));

            if ($isCovered) {
                $task = $classes === [] ? $byJob[$check['name']] : $byTestClass[$classes[0]];
                $fixes[$check['name']] = KnownCiFix::of($task, $task->prIsOpen() ? 'open' : 'working', in_array($task->id, $awaited, true));
            }
        }

        return $fixes;
    }

    /**
     * The fixes to wait for: those that cover every failing check, else null.
     *
     * @param  array<int, FailingCheck>  $checks
     * @return array<string, KnownCiFix>|null
     */
    public function coveringAll(string $repo, array $checks, ?int $threadId): ?array
    {
        $fixes = $this->notDeclined($this->covering($repo, $checks, $threadId), $repo, $threadId);

        return $fixes !== [] && count($fixes) === count(self::failingNames($checks)) ? $fixes : null;
    }

    /**
     * Where the fixes stand that a branch waits for: `ended` when one of them stopped without a merge, `merged` when all
     * of them merged. Null when the branch waits for no fix.
     *
     * @return 'under_way'|'merged'|'ended'|null
     */
    public function awaitedState(YakTask|ThreadRepository $holder): ?string
    {
        $ids = $holder->waiting_on_default_branch_at === null ? [] : ($holder->awaited_fix_task_ids ?? []);

        if ($ids === []) {
            return null;
        }

        $tasks = $this->tasks($ids);
        $underWay = $this->underWayIds($tasks);
        $isMerged = fn (YakTask $task): bool => self::mergedAt($task, $holder) !== null;

        return match (true) {
            $tasks->count() < count($ids), $tasks->contains(fn (YakTask $task): bool => ! $isMerged($task) && ! in_array($task->id, $underWay, true)) => 'ended',
            $tasks->every($isMerged) => 'merged',
            default => 'under_way',
        };
    }

    /**
     * Whether Yak tried long enough to update the branch with a fix that merged.
     */
    public function isMergeOlderThan(ThreadRepository $row, int $hours): bool
    {
        return $this->tasks($row->awaited_fix_task_ids ?? [])->max(fn (YakTask $task): ?CarbonInterface => self::mergedAt($task, $row))?->gt(now()->subHours($hours)) !== true;
    }

    /**
     * When the fix merged that the branch waits for. A merge from before the wait is an older fix of the same thread,
     * and the branch waits for the next one.
     */
    private static function mergedAt(YakTask $task, YakTask|ThreadRepository $holder): ?CarbonInterface
    {
        $waitsSince = $holder->waiting_on_default_branch_at;

        return $task->pr_merged_at ?? ($waitsSince !== null && $task->previous_pr_merged_at?->gte($waitsSince) === true ? $task->previous_pr_merged_at : null);
    }

    /**
     * What a turn that fixes the other checks has to know. Null when every check is covered too, because then a person
     * asked for the fix here although they saw the other one, unless the turn started for another reason.
     *
     * @param  array<int, FailingCheck>  $checks
     */
    public function promptNote(string $repo, array $checks, ?int $threadId, bool $isAskedFor = true): ?string
    {
        $fixes = $this->notDeclined($this->covering($repo, $checks, $threadId), $repo, $threadId);

        return $isAskedFor && count($fixes) === count(self::failingNames($checks)) ? null : self::note($fixes);
    }

    /**
     * Leaves out the fixes that a person did not want to wait for. Their choice holds for every later push.
     *
     * @param  array<string, KnownCiFix>  $fixes
     * @return array<string, KnownCiFix>
     */
    private function notDeclined(array $fixes, string $repo, ?int $threadId): array
    {
        $declined = $fixes === [] || $threadId === null ? [] : ThreadRepository::query()->where('thread_id', $threadId)->where('repo', $repo)->first()->declined_fix_task_ids ?? [];

        return array_filter($fixes, fn (KnownCiFix $fix): bool => ! in_array($fix->taskId, $declined, true));
    }

    /**
     * @param  array<string, KnownCiFix>  $fixes
     * @return list<int>
     */
    public static function taskIds(array $fixes): array
    {
        return array_values(array_unique(array_map(fn (KnownCiFix $fix): int => $fix->taskId, $fixes)));
    }

    /**
     * Why Yak does not fix the checks here, for a message to a person.
     *
     * @param  array<string, KnownCiFix>  $fixes
     */
    public static function waitSentence(array $fixes): string
    {
        $where = implode(' and ', array_unique(array_map(fn (KnownCiFix $fix): string => $fix->name(), $fixes)));

        return implode(', ', array_keys($fixes)) . " is already being fixed in {$where}, so I'm not fixing it here. I'll update the branch once the fix merges.";
    }

    /**
     * @param  array<string, KnownCiFix>  $fixes
     */
    private static function note(array $fixes): ?string
    {
        if ($fixes === []) {
            return null;
        }

        $lines = [];

        foreach ($fixes as $name => $fix) {
            $lines[] = '- ' . UntrustedFence::inline((string) $name) . ': ' . ($fix->pullRequestUrl === null ? 'another Yak thread works on it' : "fixed in {$fix->pullRequestUrl}, which is still open");
        }

        return "Yak already fixes these failing CI jobs somewhere else:\n" . implode("\n", $lines)
            . "\n\nLeave them alone: do not fix, work around or silence them on this branch, and do not ask a person how to handle them."
            . ' Say in your final message where they are fixed. Fix only the other failing CI jobs.';
    }

    /**
     * @param  array<int, FailingCheck>  $checks
     * @return list<string>
     */
    public static function failingNames(array $checks): array
    {
        return array_values(array_unique(array_column(
            array_filter($checks, fn (array $check): bool => $check['state'] === 'failing' && ! ReviewWording::isCheckName($check['name'])),
            'name',
        )));
    }

    /**
     * The tasks that fix something now, by the job and by the test class they claimed. The newest claim wins.
     * A pull request of the asking thread can cover a claim too, and that thread cannot wait for itself.
     *
     * @return array{0: array<string, YakTask>, 1: array<string, YakTask>}
     */
    private function fixesUnderWay(string $repo, ?int $threadId): array
    {
        $claims = CiFailureClaim::query()->where('repo', $repo)
            ->whereNotNull('yak_task_id')->where('created_at', '>=', now()->subDays(self::CLAIM_DAYS))->orderBy('id')->get();
        $flakyClaims = FlakyTestClaim::query()->where('repo', $repo)
            ->whereNotNull('yak_task_id')->whereNull('settled_at')->where('created_at', '>=', now()->subDays(self::CLAIM_DAYS))->orderBy('id')->get();

        $tasks = $this->tasks([...$claims->pluck('yak_task_id'), ...$flakyClaims->pluck('yak_task_id')])->keyBy('id');
        // shortcut: a claim that points at a pull request without a task of Yak's is left out, because nothing stored says whether it is still open.
        $covering = YakTask::query()->withoutGlobalScopes()->whereIn('pr_url', $claims->pluck('skipped_pr_url')->filter()->unique())->orderBy('id')->get()->keyBy('pr_url');
        $underWay = $this->underWayIds($tasks->concat($covering));
        $byJob = [];
        $byTestClass = [];

        foreach ($claims as $claim) {
            $task = $covering->get($claim->skipped_pr_url ?? '') ?? $tasks->get($claim->yak_task_id);

            if ($task === null || ($threadId !== null && $task->thread_id === $threadId) || ! in_array($task->id, $underWay, true)) {
                continue;
            }

            if ($claim->test_class !== null) {
                $byTestClass[$claim->test_class] = $task;
            } elseif ($claim->job_name !== null) {
                $byJob[$claim->job_name] = $task;
            }
        }

        foreach ($flakyClaims as $claim) {
            $task = $tasks->get($claim->yak_task_id);

            if ($task !== null && in_array($task->id, $underWay, true)) {
                $byTestClass[$claim->test_class] ??= $task;
            }
        }

        return [$byJob, $byTestClass];
    }

    /**
     * The tasks with an open pull request, and those that still work towards one, in one query for all of them.
     *
     * @param  Collection<int, YakTask>  $tasks
     * @return list<int>
     */
    private function underWayIds(Collection $tasks): array
    {
        $open = $tasks->filter(fn (YakTask $task): bool => $task->prIsOpen())->pluck('id');
        $withoutPullRequest = $tasks->whereNull('pr_url')->pluck('id');
        $working = $withoutPullRequest->isEmpty() ? [] : CiFailureClaim::constrainToWorking(YakTask::query()->withoutGlobalScopes()->whereKey($withoutPullRequest))->pluck('id');

        return array_values($open->concat($working)->all());
    }

    /**
     * Who waits for a fix: the row for a later push, the head task while its run waits for CI.
     */
    private function holderOfWait(ThreadRepository $row): YakTask|ThreadRepository|null
    {
        $task = $row->isPrimary() ? YakTask::query()->withoutGlobalScopes()->where('thread_id', $row->thread_id)->latest('id')->first() : null;
        // A stopped task waits for nothing, so nobody updates its branch when the fix merges.
        $task = $task?->status === TaskStatus::AwaitingCi ? $task : null;

        foreach ([$row, $task] as $holder) {
            if ($holder?->waiting_on_default_branch_at !== null && filled($holder->awaited_fix_task_ids)) {
                return $holder;
            }
        }

        return null;
    }

    /**
     * Tasks whoever may see them: a check is covered also when the viewer cannot open the thread of its fix.
     *
     * @param  array<int, int|null>  $ids
     * @return Collection<int, YakTask>
     */
    private function tasks(array $ids): Collection
    {
        return YakTask::query()->withoutGlobalScopes()->whereIn('id', array_unique($ids))->get();
    }
}
