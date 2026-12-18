<?php

namespace App\Http\Resources;

use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewCandidate;
use App\Models\YakTask;
use App\Support\ReviewWording;
use Illuminate\Support\Collection;

/**
 * The graph of one review run: the first review, the decision whether a deep review follows, the lead and its
 * specialists, the merge, the proof of each candidate, the two posts and the "Yak review" check. It is built from
 * the stored `pipeline` (`first`, `decision`, `posted_first_at`, `first_tally`: the counts the check was completed with, and `deep`), the planned `deep_review`, the stored candidates and the task, and it never shows a
 * running node for a task that is no longer live.
 *
 * @phpstan-type Pipeline array{
 *   state: 'queued'|'running'|'done'|'failed',
 *   first: array{state: string, model: ?string, steps: ?int, costUsd: ?float, startedAt: ?string, finishedAt: ?string},
 *   decision: array{state: string, result: null|'yes'|'not_needed'|'off'|'failed', reasons: list<string>},
 *   postFirst: array{state: string, at: ?string, event: ?string},
 *   lead: array{state: string, model: ?string, steps: ?int, stepLimit: int, costUsd: ?float, startedAt: ?string, finishedAt: ?string, failure: ?string, held: array{account: string, percent: ?int, until: string}|null},
 *   specialists: list<array{name: string, model: string, state: string, reason: ?string,
 *     runs: list<array{id: string, run: int, state: string, steps: ?int, stepLimit: int, startedAt: ?string, finishedAt: ?string, candidates: ?int}>}>,
 *   merge: array{state: string, candidates: ?int},
 *   prove: array{state: string, total: ?int, done: int, current: ?int,
 *     candidates: list<array{n: int, severity: string, file: string, line: ?int, claim: string, outcome: ?string, state: string}>},
 *   postDeep: array{state: string, at: ?string, event: ?string},
 *   check: array{state: string, conclusion: ?string, title: ?string}
 * }
 */
final class PrReviewPipelineData
{
    private const string NOT_SELECTED = 'Not selected by the lead for this change.';

    private const string WORKER_STOPPED = 'The review worker stopped before the deep review finished.';

    /**
     * @return Pipeline|null
     */
    public static function for(YakTask $task, ?PrReview $review): ?array
    {
        /** @var TaskStatus $status */
        $status = $task->status;
        $isLive = in_array(PrReviewRunData::status($status), ['queued', 'reviewing'], true);
        $context = json_decode((string) $task->context, true);
        $context = is_array($context) ? $context : [];
        $hasCheck = isset($context['review_check_run_id']);
        $isCheckCompleted = (bool) ($context['review_check_completed'] ?? false);

        if ($review === null) {
            return self::withoutReview($task, $status, $isLive, $hasCheck, $isCheckCompleted);
        }

        if (! is_array($review->pipeline['decision'] ?? null)) {
            return null;
        }

        $pipeline = $review->pipeline;
        $plan = $review->deep_review;
        // A deep review a newer round cancelled never ran.
        $hasDeep = is_array($plan) && ($plan['status'] ?? null) !== 'cancelled';
        $deep = is_array($pipeline['deep'] ?? null) ? $pipeline['deep'] : null;
        $planStatus = $hasDeep ? (self::string($plan['status'] ?? null) ?? 'pending') : null;
        $leadState = self::leadState($hasDeep, $planStatus, $deep, $isLive);
        $isEnded = in_array($leadState, ['done', 'failed'], true);
        $candidates = $review->relationLoaded('candidates') ? $review->candidates : $review->candidates()->orderBy('id')->get();
        $isStored = $planStatus === 'done';
        $hasFailed = $leadState === 'failed' || in_array($status, [TaskStatus::Failed, TaskStatus::Expired], true);

        return [
            'state' => $hasFailed ? 'failed' : ($isLive ? 'running' : 'done'),
            'first' => [
                'state' => 'done',
                'model' => self::string($pipeline['first']['model'] ?? null),
                'steps' => self::integer($pipeline['first']['steps'] ?? null),
                'costUsd' => self::decimal($pipeline['first']['cost_usd'] ?? null),
                'startedAt' => self::string($pipeline['first']['started_at'] ?? null),
                'finishedAt' => self::string($pipeline['first']['finished_at'] ?? null),
            ],
            'decision' => self::decision($pipeline['decision']),
            'postFirst' => [
                'state' => 'done',
                'at' => self::string($pipeline['posted_first_at'] ?? null),
                'event' => self::string($plan['fast']['decision']['event'] ?? $review->risk_assessment['event'] ?? null),
            ],
            'lead' => self::lead($leadState, $deep, $plan, $hasDeep),
            'specialists' => $hasDeep ? self::specialists($plan, $deep, $leadState, $isEnded, $isStored, $candidates) : [],
            'merge' => self::merge($hasDeep, $isStored, $deep, $leadState, $candidates),
            'prove' => self::prove($hasDeep, $isStored, $deep, $leadState === 'failed' || ! $isLive ? 'failed' : $leadState, $candidates),
            'postDeep' => [
                'state' => match (true) {
                    ! $hasDeep => 'skipped',
                    $isStored => 'done',
                    $leadState === 'failed' || ! $isLive => 'skipped',
                    $leadState === 'done' => 'running',
                    default => 'waiting',
                },
                'at' => $isStored ? self::string($deep['finished_at'] ?? null) : null,
                'event' => $isStored ? self::string($review->risk_assessment['event'] ?? null) : null,
            ],
            'check' => self::check($hasCheck, $isCheckCompleted, $isLive, $hasFailed, $plan, $pipeline, $review),
        ];
    }

    /**
     * The run has no review row yet: it waits for a worker, the first review is running, or it failed before it posted.
     *
     * @return Pipeline|null
     */
    private static function withoutReview(YakTask $task, TaskStatus $status, bool $isLive, bool $hasCheck, bool $isCheckCompleted): ?array
    {
        $hasFailed = in_array($status, [TaskStatus::Failed, TaskStatus::Expired], true);

        if (! $isLive && ! $hasFailed) {
            return null;
        }

        $later = $isLive ? 'waiting' : 'skipped';
        $isQueued = $status === TaskStatus::Pending;

        return [
            'state' => $isQueued ? 'queued' : ($isLive ? 'running' : 'failed'),
            'first' => ['state' => $isQueued ? 'waiting' : ($isLive ? 'running' : 'failed'), 'model' => null, 'steps' => null, 'costUsd' => null, 'startedAt' => $isQueued ? null : ($task->started_at ?? $task->created_at)?->toIso8601String(), 'finishedAt' => null],
            'decision' => ['state' => $later, 'result' => null, 'reasons' => []],
            'postFirst' => ['state' => $later, 'at' => null, 'event' => null],
            'lead' => ['state' => $later, 'model' => null, 'steps' => null, 'stepLimit' => (int) config('yak.max_turns'), 'costUsd' => null, 'startedAt' => null, 'finishedAt' => null, 'failure' => null, 'held' => null],
            'specialists' => [],
            'merge' => ['state' => $later, 'candidates' => null],
            'prove' => ['state' => $later, 'total' => null, 'done' => 0, 'current' => null, 'candidates' => []],
            'postDeep' => ['state' => $later, 'at' => null, 'event' => null],
            'check' => [
                'state' => ! $hasCheck ? 'skipped' : ($isCheckCompleted ? 'done' : ($isLive ? 'running' : 'failed')),
                'conclusion' => $hasCheck && $isCheckCompleted ? 'neutral' : null,
                'title' => $hasCheck && $isCheckCompleted ? ReviewWording::CHECK_REVIEW_FAILED[0] : null,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $deep
     */
    private static function leadState(bool $hasDeep, ?string $planStatus, ?array $deep, bool $isLive): string
    {
        if (! $hasDeep) {
            return 'skipped';
        }

        return match (true) {
            $planStatus === 'done' => 'done',
            $planStatus === 'failed' => 'failed',
            $deep === null => $isLive ? 'waiting' : 'failed',
            ($deep['state'] ?? null) === 'done' => 'done',
            ($deep['state'] ?? null) === 'failed' => 'failed',
            default => $isLive ? 'running' : 'failed',
        };
    }

    /**
     * @param  array<string, mixed>  $decision
     * @return array{state: string, result: 'yes'|'not_needed'|'off'|'failed', reasons: list<string>}
     */
    private static function decision(array $decision): array
    {
        if ($decision['ran'] ?? false) {
            return ['state' => 'done', 'result' => 'yes', 'reasons' => array_values(array_filter((array) ($decision['reasons'] ?? []), is_string(...)))];
        }

        return match ($decision['skip'] ?? '') {
            'repository_off' => ['state' => 'done', 'result' => 'off', 'reasons' => ['This repository has the deep review off.']],
            'planner_failed' => ['state' => 'done', 'result' => 'failed', 'reasons' => ['Yak could not plan a deep review, so the first review stands alone.']],
            default => ['state' => 'done', 'result' => 'not_needed', 'reasons' => [
                sprintf('the change is small (%d lines of code, the limit is %d)', (int) ($decision['changed_lines'] ?? 0), (int) ($decision['large_change_lines'] ?? 0)),
                'it touches no risk area',
                'the first review found nothing that blocks the merge',
                'the first review did not ask for a closer look',
            ]],
        };
    }

    /**
     * @param  array<string, mixed>|null  $deep
     * @param  array<string, mixed>|null  $plan
     * @return array{state: string, model: ?string, steps: ?int, stepLimit: int, costUsd: ?float, startedAt: ?string, finishedAt: ?string, failure: ?string, held: array{account: string, percent: ?int, until: string}|null}
     */
    private static function lead(string $state, ?array $deep, ?array $plan, bool $hasDeep): array
    {
        $isKilled = $state === 'failed' && ($deep['state'] ?? null) === 'running' && ($plan['status'] ?? null) !== 'failed';
        $failure = $state === 'failed'
            ? self::string($plan['failure'] ?? null) ?? self::string($deep['failure'] ?? null) ?? ($isKilled || $deep === null ? self::WORKER_STOPPED : null)
            : null;

        return [
            'state' => $state,
            'model' => $hasDeep ? (self::string($deep['lead']['model'] ?? null) ?? (string) config('yak.pr_review.deep.lead_model')) : null,
            'steps' => self::integer($deep['lead']['steps'] ?? null),
            'stepLimit' => self::integer($deep['lead']['step_limit'] ?? null) ?? (int) config('yak.max_turns'),
            'costUsd' => self::decimal($deep['cost_usd'] ?? null),
            'startedAt' => self::string($deep['started_at'] ?? null),
            'finishedAt' => self::string($deep['finished_at'] ?? null),
            'failure' => $failure,
            'held' => $state === 'waiting' && is_array($plan['held'] ?? null) ? [
                'account' => (string) ($plan['held']['account'] ?? ''),
                'percent' => self::integer($plan['held']['percent'] ?? null),
                'until' => (string) ($plan['held']['until'] ?? ''),
            ] : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>|null  $deep
     * @param  Collection<int, PrReviewCandidate>  $candidates
     * @return list<array{name: string, model: string, state: string, reason: ?string, runs: list<array{id: string, run: int, state: string, steps: ?int, stepLimit: int, startedAt: ?string, finishedAt: ?string, candidates: ?int}>}>
     */
    private static function specialists(array $plan, ?array $deep, string $leadState, bool $isEnded, bool $isStored, Collection $candidates): array
    {
        $agents = array_values(array_filter((array) ($deep['agents'] ?? []), is_array(...)));
        $stepLimit = (int) config('yak.pr_review.deep.specialist_max_turns');
        $entries = [];

        $runFor = function (string $name, int $run, ?array $agent) use ($isEnded, $isStored, $candidates, $stepLimit): array {
            $state = match (true) {
                $agent === null => $isEnded ? 'failed' : 'waiting',
                ($agent['state'] ?? null) === 'running' => $isEnded ? 'failed' : 'running',
                ($agent['state'] ?? null) === 'done' => 'done',
                default => 'failed',
            };
            $key = $name . '#' . $run;

            return [
                'id' => $key,
                'run' => $run,
                'state' => $state,
                'steps' => self::integer($agent['steps'] ?? null),
                'stepLimit' => self::integer($agent['step_limit'] ?? null) ?? $stepLimit,
                'startedAt' => self::string($agent['started_at'] ?? null),
                'finishedAt' => self::string($agent['finished_at'] ?? null),
                'candidates' => $isStored ? $candidates->filter(fn (PrReviewCandidate $candidate): bool => in_array($key, $candidate->raised_by, true) || ($run === 1 && in_array($name, $candidate->raised_by, true)))->count() : null,
            ];
        };
        $findAgent = fn (string $name, int $run): ?array => collect($agents)->first(fn (array $agent): bool => ($agent['name'] ?? null) === $name && self::integer($agent['run'] ?? null) === $run);

        foreach ((array) ($plan['specialists'] ?? []) as $specialist) {
            $name = (string) $specialist['name'];
            $runs = array_map(fn (int $run): array => $runFor($name, $run, $findAgent($name, $run)), range(1, max(1, (int) ($specialist['runs'] ?? 1))));
            $entries[] = ['name' => $name, 'model' => (string) ($specialist['model'] ?? ''), 'state' => self::aggregate($runs), 'reason' => null, 'runs' => $runs];
        }

        foreach ((array) ($plan['optional_specialists'] ?? []) as $specialist) {
            $name = (string) $specialist['name'];
            $started = array_values(array_filter($agents, fn (array $agent): bool => ($agent['name'] ?? null) === $name));

            if ($started === []) {
                // The lead dispatches every specialist in one message: once one has started, the others were not selected.
                if ($isEnded || $agents !== []) {
                    $entries[] = ['name' => $name, 'model' => (string) ($specialist['model'] ?? ''), 'state' => 'skipped', 'reason' => self::NOT_SELECTED, 'runs' => []];
                }

                continue;
            }

            $runs = array_map(fn (array $agent): array => $runFor($name, self::integer($agent['run'] ?? null) ?? 1, $agent), $started);
            $entries[] = ['name' => $name, 'model' => (string) ($specialist['model'] ?? ''), 'state' => self::aggregate($runs), 'reason' => null, 'runs' => $runs];
        }

        return $entries;
    }

    /**
     * @param  list<array{state: string}>  $runs
     */
    private static function aggregate(array $runs): string
    {
        $states = array_column($runs, 'state');

        return match (true) {
            in_array('failed', $states, true) => 'failed',
            in_array('running', $states, true) => 'running',
            $states !== [] && count(array_unique($states)) === 1 && $states[0] === 'done' => 'done',
            default => 'waiting',
        };
    }

    /**
     * A node of a deep run that failed: what was running failed with it, what had not started never will.
     */
    private static function settle(string $state, string $leadState): string
    {
        return match (true) {
            $leadState !== 'failed' => $state,
            in_array($state, ['running', 'failed'], true) => 'failed',
            $state === 'done' => 'done',
            default => 'skipped',
        };
    }

    /**
     * @param  array<string, mixed>|null  $deep
     * @param  Collection<int, PrReviewCandidate>  $candidates
     * @return array{state: string, candidates: ?int}
     */
    private static function merge(bool $hasDeep, bool $isStored, ?array $deep, string $leadState, Collection $candidates): array
    {
        if (! $hasDeep) {
            return ['state' => 'skipped', 'candidates' => null];
        }

        if ($isStored) {
            return ['state' => 'done', 'candidates' => $candidates->count()];
        }

        return ['state' => self::settle(self::state($deep['merge']['state'] ?? 'waiting'), $leadState), 'candidates' => self::integer($deep['merge']['candidates'] ?? null)];
    }

    /**
     * @param  array<string, mixed>|null  $deep
     * @param  Collection<int, PrReviewCandidate>  $candidates
     * @return array{state: string, total: ?int, done: int, current: ?int, candidates: list<array{n: int, severity: string, file: string, line: ?int, claim: string, outcome: ?string, state: string}>}
     */
    private static function prove(bool $hasDeep, bool $isStored, ?array $deep, string $leadState, Collection $candidates): array
    {
        if (! $hasDeep) {
            return ['state' => 'skipped', 'total' => null, 'done' => 0, 'current' => null, 'candidates' => []];
        }

        if ($isStored) {
            $rows = array_values($candidates->values()->map(fn (PrReviewCandidate $candidate, int $index): array => [
                'n' => $index + 1,
                'severity' => (string) $candidate->severity,
                'file' => (string) $candidate->file_path,
                'line' => (int) $candidate->line_number === 0 ? null : (int) $candidate->line_number,
                'claim' => (string) $candidate->claim,
                'outcome' => self::string($candidate->outcome),
                'state' => 'done',
            ])->all());

            return ['state' => 'done', 'total' => count($rows), 'done' => count(array_filter($rows, fn (array $row): bool => $row['outcome'] !== null)), 'current' => null, 'candidates' => $rows];
        }

        $storedCurrent = self::integer($deep['prove']['current'] ?? null);
        $current = $leadState === 'failed' ? null : $storedCurrent;
        $rows = [];

        foreach ((array) ($deep['prove']['candidates'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $outcome = self::string($row['outcome'] ?? null);
            $number = self::integer($row['n'] ?? null) ?? 0;
            $rows[] = [
                'n' => $number,
                'severity' => self::string($row['severity'] ?? null) ?? '',
                'file' => self::string($row['file'] ?? null) ?? '',
                'line' => self::integer($row['line'] ?? null),
                'claim' => self::string($row['claim'] ?? null) ?? '',
                'outcome' => $outcome,
                'state' => match (true) {
                    $outcome !== null => 'done',
                    $leadState === 'failed' => $number === $storedCurrent ? 'failed' : 'skipped',
                    $number === $current => 'running',
                    default => 'waiting',
                },
            ];
        }

        return [
            'state' => self::settle(self::state($deep['prove']['state'] ?? 'waiting'), $leadState),
            'total' => self::integer($deep['prove']['total'] ?? null),
            'done' => count(array_filter($rows, fn (array $row): bool => $row['outcome'] !== null)),
            'current' => $current,
            'candidates' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $plan
     * @param  array<string, mixed>  $pipeline
     * @return array{state: string, conclusion: ?string, title: ?string}
     */
    private static function check(bool $hasCheck, bool $isCompleted, bool $isLive, bool $hasFailed, ?array $plan, array $pipeline, PrReview $review): array
    {
        if (! $hasCheck) {
            return ['state' => 'skipped', 'conclusion' => null, 'title' => null];
        }

        if (! $isCompleted) {
            return ['state' => $isLive ? 'running' : 'failed', 'conclusion' => null, 'title' => null];
        }

        if ($hasFailed) {
            return ['state' => 'done', 'conclusion' => 'neutral', 'title' => ReviewWording::CHECK_DEEP_FAILED[0]];
        }

        $tally = match (true) {
            is_array($plan['tally'] ?? null) => $plan['tally'],
            is_array($pipeline['first_tally'] ?? null) => $pipeline['first_tally'],
            default => ReviewWording::tally($review->comments->pluck('severity')->all()),
        };
        $blocking = (int) ($tally['blocking'] ?? 0);
        $shouldFix = (int) ($tally['should_fix'] ?? 0);
        $questions = (int) ($tally['questions'] ?? 0);

        return [
            'state' => 'done',
            'conclusion' => ReviewWording::checkConclusion($blocking, $shouldFix, $questions),
            'title' => ReviewWording::checkTitle($blocking, $shouldFix, $questions, (int) ($tally['nits'] ?? 0)),
        ];
    }

    private static function state(mixed $state): string
    {
        return in_array($state, ['waiting', 'running', 'done', 'failed', 'skipped'], true) ? $state : 'waiting';
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function decimal(mixed $value): ?float
    {
        return is_int($value) || is_float($value) ? (float) $value : null;
    }

    private static function integer(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
