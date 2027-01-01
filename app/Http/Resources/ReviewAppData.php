<?php

namespace App\Http\Resources;

use App\Enums\DeploymentStatus;
use App\Enums\TaskStatus;
use App\Jobs\RenderWalkthroughJob;
use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Models\ReviewCopy;
use App\Models\User;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\Reviews\App\ReviewCasePicking;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\App\ReviewCopyCases;
use App\Services\Reviews\App\ReviewCopyOutput;
use App\Services\Reviews\App\ReviewStartLimit;
use App\Support\SecretRedactor;

/**
 * The App and Video places of one pull request, for one person. It reads only rows that Yak keeps itself.
 *
 * @phpstan-type Answer array{output: string, exitCode: int|null}
 * @phpstan-type CaseRow array{setId: int, key: string, name: string, kind: 'command'|'email'|'page'|'request'|'test', reason: string, source: array{place: string, quote: string}|null, isOwn: bool, setup: string, command: string|null, page: string|null, runs: int, standIns: list<string>, before: Answer|null, after: Answer|null}
 * @phpstan-type Shown array{setId: int, key: string, status: 'failed'|'ready'|'setting', run: string, error: string|null, page: string, steps: list<array<string, mixed>>, expect: list<string>, ran: list<array{command: string, output: string, ok: bool}>, answer: Answer|null}
 * @phpstan-type Copy array{state: 'asleep'|'failed'|'running'|'starting'|'waiting', steps: list<array{key: string, label: string, seconds: float|null}>, step: string, stepSince: int|null, note: string|null, limitNote: string|null, startedAt: int|null, code: string|null, reason: string|null, host: string, sha: string|null, hasNewCommits: bool, startsOver: bool, hadShell: bool, shown: Shown|null}
 * @phpstan-type Video array{state: 'failed'|'none'|'ready'|'recording', step: 'film'|'queue'|'render'|'start'|null, startedAt: int|null, error: string|null, url: string|null, posterUrl: string|null}
 * @phpstan-type Props array{canRun: bool, copies: array{head: Copy|null, base: Copy|null}, picking: array{state: 'failed'|'none'|'picking'|'ready', error: string|null, notes: list<string>}, cases: list<CaseRow>, ownRequests: list<array{setId: int, request: string, state: 'failed'|'picking', error: string|null}>, video: Video}
 */
class ReviewAppData
{
    /**
     * @return Props
     */
    public static function for(User $person, Repository $repository, int $number): array
    {
        $copies = app(ReviewCopies::class);
        $head = $copies->find($person, $repository, $number);
        $sha = $head->current_commit_sha ?? $head->review_state['latest_sha'] ?? null;
        $sets = app(ReviewCopyCases::class)->setsFor($repository, $number, $person->id, $sha);
        $team = $sets->last(fn (ReviewCaseSet $set): bool => $set->user_id === null);
        $own = $sets->whereNotNull('user_id');

        $requests = [];

        foreach ($own->where('status', '!=', 'ready') as $set) {
            $requests[] = ['setId' => $set->id, 'request' => (string) $set->request, 'state' => $set->status === 'failed' ? 'failed' : 'picking', 'error' => $set->error];
        }

        return [
            'canRun' => ReviewCopies::hasHostname(),
            'copies' => ['head' => self::copy($head), 'base' => self::copy($copies->find($person, $repository, $number, 'base'))],
            'picking' => ['state' => $team === null ? 'none' : $team->status, 'error' => $team?->error, 'notes' => $team->plan['notes'] ?? []],
            'cases' => [...self::cases($team), ...array_merge(...array_values($own->map(fn (ReviewCaseSet $set): array => self::cases($set))->all()))],
            'ownRequests' => $requests,
            'video' => self::video(app(ReviewCasePicking::class)->video($repository, $number)),
        ];
    }

    /**
     * @return Copy|null
     */
    private static function copy(?ReviewCopy $copy): ?array
    {
        if ($copy === null || in_array($copy->status, [DeploymentStatus::Destroying, DeploymentStatus::Destroyed], true)) {
            return null;
        }

        $state = $copy->review_state ?? [];
        $shown = $state['case'] ?? null;
        $latest = $state['latest_sha'] ?? null;

        $progress = ReviewCopyOutput::progress($copy);
        $allowed = (int) ($state['allowed'] ?? 0);

        return [
            'state' => match ($copy->status) {
                DeploymentStatus::Running => 'running',
                DeploymentStatus::Hibernated => 'asleep',
                DeploymentStatus::Failed => 'failed',
                default => ($state['code'] ?? null) === 'waiting' ? 'waiting' : 'starting',
            },
            'steps' => $progress['steps'],
            'step' => $progress['step'],
            'stepSince' => $progress['since'],
            'note' => $state['note'] ?? null,
            'limitNote' => $allowed > ReviewStartLimit::MAX_SECONDS ? sprintf('This recipe allows %d minutes for a start. Yak waits %d minutes at most.', intdiv($allowed, 60), intdiv(ReviewStartLimit::MAX_SECONDS, 60)) : null,
            'startedAt' => $state['started_at'] ?? null,
            'code' => $state['code'] ?? null,
            'reason' => $copy->failure_reason,
            'host' => $copy->hostname,
            'sha' => $copy->current_commit_sha,
            'hasNewCommits' => $copy->review_side === 'head' && $latest !== null && $copy->current_commit_sha !== null && $latest !== $copy->current_commit_sha,
            // The next case that the person picks replaces the sandbox, and with it every open shell.
            'startsOver' => app(ReviewCopyCases::class)->needsCleanData($copy),
            'hadShell' => isset($state['had_shell']),
            'shown' => $shown === null ? null : [
                'setId' => $shown['set'],
                'key' => $shown['key'],
                'status' => $shown['status'],
                'run' => $shown['run'],
                'error' => $shown['error'] ?? null,
                'page' => $shown['page'] ?? '/',
                'steps' => $shown['steps'] ?? [],
                'expect' => $shown['expect'] ?? [],
                'ran' => $shown['ran'] ?? [],
                'answer' => isset($shown['output']) ? ['output' => $shown['output'], 'exitCode' => $shown['exit_code'] ?? null] : null,
            ],
        ];
    }

    /**
     * @return list<CaseRow>
     */
    private static function cases(?ReviewCaseSet $set): array
    {
        if ($set === null) {
            return [];
        }

        return array_map(fn (array $case): array => [
            'setId' => $set->id,
            'key' => $case['key'],
            'name' => $case['name'],
            'kind' => $case['kind'],
            'reason' => $case['reason'],
            'source' => $case['source'],
            'isOwn' => $set->user_id !== null,
            'setup' => SecretRedactor::redact($case['setup']),
            'command' => $case['request'] === null ? ($case['command'] === null ? null : SecretRedactor::redact($case['command'])) : "{$case['request']['method']} {$case['request']['path']}",
            'page' => $case['page'],
            'runs' => $case['runs'],
            'standIns' => $case['stand_ins'],
            'before' => $case['before'],
            'after' => $case['after'],
        ], $set->plan['cases'] ?? []);
    }

    /**
     * @return Video
     */
    private static function video(?YakTask $task): array
    {
        $none = ['step' => null, 'startedAt' => null, 'error' => null, 'url' => null, 'posterUrl' => null];

        if ($task === null) {
            return ['state' => 'none', ...$none];
        }

        if ($task->artifacts()->cut()->exists()) {
            return ['state' => 'ready', ...$none, 'url' => route('walkthroughs.video', $task), 'posterUrl' => WalkthroughPageData::for($task, true)['posterUrl']];
        }

        $isRenderFailed = VideoMetric::query()->where('yak_task_id', $task->id)->where('status', 'failed')->count() >= RenderWalkthroughJob::TRIES;

        if ($isRenderFailed || ! in_array($task->status->value, [...TaskStatus::activeValues(), TaskStatus::Success->value], true)) {
            return ['state' => 'failed', ...$none, 'error' => $isRenderFailed ? 'Yak filmed the change, but it could not make the video.' : (string) $task->error_log];
        }

        return ['state' => 'recording', ...$none, 'step' => $task->status === TaskStatus::Pending ? 'queue' : (json_decode((string) $task->context, true)['step'] ?? 'start'), 'startedAt' => $task->started_at?->getTimestamp()];
    }
}
