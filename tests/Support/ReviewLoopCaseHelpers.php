<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\ClaudeAccount;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use App\Models\ReviewQuestionCard;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Reviews\ReviewLoop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/ReviewAddressHelpers.php';
require_once __DIR__ . '/ThreadTurnsHelpers.php';

const LOOP_CASE_URL = 'https://github.com/acme/app/pull/214';

const LOOP_CASE_SHA = 'a41c9e2000000000000000000000000000000000';

/**
 * The thread of addressScenario() with an account, so that a fix turn can start on it.
 *
 * @return array{thread: Thread, jane: User, review: PrReview}
 */
function loopCaseScenario(): array
{
    $scenario = addressScenario();
    $scenario['thread']->update(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet', 'branch' => 'yak/export']);
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt')->byDefault();

    return $scenario;
}

function loopCaseRow(): ThreadRepository
{
    return ThreadRepository::query()->where('pull_request_url', LOOP_CASE_URL)->orderBy('id')->firstOrFail();
}

/** Runs the probe and takes back every row it wrote and every move of the clock, so one set of rows serves many cases. */
function loopCaseProbe(Closure $probe): mixed
{
    $now = now();
    DB::beginTransaction();

    try {
        return $probe();
    } finally {
        DB::rollBack();
        test()->travelTo($now);
    }
}

/** @return array{step: string, reason: ?string} */
function loopCaseStep(?Closure $change = null): array
{
    return loopCaseProbe(function () use ($change): array {
        $change?->__invoke();
        $next = app(ReviewLoop::class)->nextStep(loopCaseRow());

        return ['step' => $next['step'], 'reason' => $next['reason']];
    });
}

/** @param array<string, mixed> $attributes */
function loopCaseTurn(Thread $thread, string $state = 'completed', array $attributes = []): TaskRun
{
    return TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->headTask()?->id, 'turn_state' => $state, ...$attributes]);
}

/**
 * One row of the plan of addressing acme/app#214, of a completed turn unless told otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function loopCasePlan(Thread $thread, string $key, string $status, array $attributes = []): ReviewAddressItem
{
    return ReviewAddressItem::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => LOOP_CASE_URL, 'item_key' => $key, 'status' => $status,
        'task_run_id' => array_key_exists('task_run_id', $attributes) ? $attributes['task_run_id'] : loopCaseTurn($thread)->id, ...$attributes]);
}

/** @param array<string, mixed> $attributes */
function loopCaseReviewTask(TaskStatus $status, array $attributes = []): YakTask
{
    return YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'pr_url' => LOOP_CASE_URL, 'status' => $status, ...$attributes]);
}

/** @param list<string> $keys */
function loopCaseCard(Thread $thread, array $keys): ReviewQuestionCard
{
    $steps = [];

    foreach ($keys as $index => $key) {
        $steps[] = [...reviewStep($key), 'id' => 's' . ($index + 1)];
    }

    return ReviewQuestionCard::factory()->create(['thread_id' => $thread->id, 'task_run_id' => loopCaseTurn($thread)->id, 'state' => 'open', 'steps' => $steps]);
}

/** Two earlier fixes of a finding that the given one raises again. */
function loopCaseReturned(Thread $thread, PrReviewFinding $finding, int $fixes = ReviewLoop::FIX_TRIES): void
{
    foreach (range(1, $fixes) as $try) {
        loopCasePlan($thread, 'finding:9001', 'fixed', ['sha' => "c0ffee{$try}", 'why' => "Fix number {$try}.", 'review_answer' => "Answer number {$try}."]);
    }

    $finding->update(['repeats_finding_id' => 9001]);
}

/**
 * GitHub with the pull request open at the given head, which may be a closure so a test can move it.
 */
function loopCaseGitHub(Closure|string $head = LOOP_CASE_SHA, string $state = 'open'): void
{
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => fn () => Http::response([
        'number' => 214, 'state' => $state, 'html_url' => LOOP_CASE_URL, 'title' => 'Export', 'user' => ['login' => 'dependabot[bot]', 'type' => 'Bot', 'id' => 1],
        'head' => ['sha' => value($head), 'ref' => 'yak/export', 'repo' => ['full_name' => 'acme/app']], 'base' => ['sha' => 'base1', 'ref' => 'main', 'repo' => ['full_name' => 'acme/app']],
    ])]);
}
