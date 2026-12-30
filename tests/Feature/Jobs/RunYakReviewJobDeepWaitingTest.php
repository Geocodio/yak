<?php

use App\Contracts\AgentRunner;
use App\DataTransferObjects\AgentRunRequest;
use App\DataTransferObjects\AgentRunResult;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Exceptions\AccountSlotUnavailable;
use App\Http\Resources\PrReviewPipelineData;
use App\Jobs\AddReviewGraphicsJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\ClaudeAccountUsageSample;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\User;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\DeepReview\DeepReviewSettings;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ReviewJobWorld;

function reviewJobWaitingForDeepPass(string $style = 'labels'): ReviewJobWorld
{
    $world = new ReviewJobWorld(['pr_review_deep_enabled' => true, 'pr_review_comment_style' => $style]);
    $world->findings = [ReviewJobWorld::finding()];

    return $world;
}

function reviewJobSharedAccountAt(float $utilisation, string $resetsIn = '+2 hours'): ClaudeAccount
{
    $account = ClaudeAccount::factory()->system()->create(['name' => 'Shared', 'is_default' => true]);
    ClaudeAccountUsageSample::factory()->for($account)->fiveHour()->create(['utilisation' => $utilisation, 'resets_at' => CarbonImmutable::now()->modify($resetsIn)]);

    return $account;
}

it('releases the job and keeps the plan pending when no account slot is free for the deep run', function () {
    $world = reviewJobWaitingForDeepPass();
    $world->deep = new AccountSlotUnavailable('busy');
    $job = $world->job()->withFakeQueueInteractions();

    $job->handle($world->agent);

    $job->assertReleased(30);
    expect($world->task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($world->review()->deep_review['status'])->toBe('pending')
        ->and($world->review()->pipeline)->toHaveKey('first')->not->toHaveKey('deep')
        ->and($world->comments)->toBe([])
        ->and($world->sandboxesDestroyed)->toBe(1);
});

it('runs a killed deep review once more, and fails it when that run is killed too', function () {
    $world = reviewJobWaitingForDeepPass();
    $world->deep = AgentRunResult::failure('The agent runner exited before the turn ended (exit code 137)', '{}', AgentRunResult::RUNNER_KILLED);

    $world->attempt()->assertReleased(30);

    $task = $world->task->fresh();
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($task->attempts)->toBe(1)
        ->and($world->review()->deep_review['status'])->toBe('pending')
        ->and($world->review()->pipeline)->not->toHaveKey('deep')
        ->and($world->comments)->toBe([])
        ->and($world->sandboxesDestroyed)->toBe(1)
        ->and(TaskLog::where('yak_task_id', $task->id)->where('level', 'error')->exists())->toBeFalse();

    $world->fast = null;
    $world->attempt()->assertNotReleased();

    expect($world->agent->calls)->toHaveCount(1)
        ->and($world->reviews)->toHaveCount(1)
        ->and($world->comments)->toHaveCount(1)
        ->and($world->review()->deep_review['status'])->toBe('failed')
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('leaves a deep review that a deploy stopped for the resume after the deploy', function (Closure $outcome) {
    $world = reviewJobWaitingForDeepPass();
    $agent = mock(AgentRunner::class);
    $agent->shouldReceive('run')->twice()->andReturnUsing(function (AgentRunRequest $request) use ($world, $outcome): AgentRunResult {
        if ($request->agents === []) {
            return ReviewJobWorld::result('s-fast');
        }

        YakTask::whereKey($world->task->id)->update(['status' => TaskStatus::Failed, 'interrupted_by_deploy_at' => now()]);

        return $outcome();
    });

    $world->attempt($agent)->assertNotReleased();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($world->review()->deep_review['status'])->toBe('pending')
        ->and($world->comments)->toBe([]);

    $this->partialMock(AgentJobDispatcher::class)->shouldReceive('dispatch')->once();
    $this->artisan('yak:resume-interrupted-tasks')->assertSuccessful();
    $world->fast = null;
    $world->attempt();

    expect($world->reviews)->toHaveCount(2)
        ->and($world->review()->deep_review['status'])->toBe('done')
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
})->with([
    'the agent is killed' => [fn () => fn () => AgentRunResult::failure('The agent runner exited before the turn ended (exit code 137)', '{}', AgentRunResult::RUNNER_KILLED)],
    'the sandbox is gone' => [fn () => fn () => throw new RuntimeException('The sandbox has no IPv4 address on eth0')],
]);

it('holds the deep run until the usage window resets when the account is near its limit', function () {
    reviewJobSharedAccountAt(0.86);
    $world = reviewJobWaitingForDeepPass();
    $job = $world->job()->withFakeQueueInteractions();

    $job->handle($world->agent);

    $task = $world->task->fresh();
    $held = $world->review()->deep_review['held'];
    $until = CarbonImmutable::parse($held['until']);
    $job->assertReleased((int) ceil(now()->diffInSeconds($until)));
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($world->agent->calls)->toHaveCount(1)
        ->and($world->review()->deep_review['status'])->toBe('pending')
        ->and($held['account'])->toBe('Shared')
        ->and($held['percent'])->toBe(86)
        ->and($until->between(now()->addHours(2)->addMinute(), now()->addHours(2)->addMinutes(10)))->toBeTrue()
        ->and(TaskRun::where('kind', TaskRunKind::ReviewDeep)->exists())->toBeFalse()
        ->and(TaskLog::where('yak_task_id', $task->id)->where('level', 'warning')->latest('id')->value('message'))
        ->toContain('Deep review waits: Claude account Shared is at 86% of its 5-hour limit')
        ->and(PrReviewPipelineData::for($task, $world->review())['lead']['held'])->toBe($held);
});

it('keeps the name and the usage of a routed personal account out of the review and the log', function () {
    $personal = ClaudeAccount::factory()->for(User::factory()->create(['name' => 'Jane Cooper']), 'owner')->create(['name' => 'Secret side project']);
    ClaudeAccountUsageSample::factory()->for($personal)->fiveHour()->create(['utilisation' => 0.86, 'resets_at' => now()->addHours(2)]);
    ClaudeAccountRoute::factory()->create(['claude_account_id' => $personal->id]);
    $world = reviewJobWaitingForDeepPass();

    $world->run();

    $log = TaskLog::where('yak_task_id', $world->task->id)->where('message', 'like', 'Deep review waits%')->sole();
    expect($world->review()->deep_review['held'])->toMatchArray(['account' => "Jane's account", 'percent' => null])
        ->and($log->message)->toContain("Claude account Jane's account is near its 5-hour limit")
        ->and(json_encode([$world->review()->deep_review, $log->toArray()]))->not->toContain('Secret side project')->not->toContain('0.86')->not->toContain('86%');
});

it('runs the deep pass when the account that counts has room', function (Closure $account) {
    $account();
    $world = reviewJobWaitingForDeepPass();

    $world->run();

    expect($world->agent->calls)->toHaveCount(2)
        ->and($world->review()->deep_review['status'])->toBe('done')
        ->and($world->review()->deep_review['held'] ?? null)->toBeNull();
})->with([
    'below the limit' => [fn () => reviewJobSharedAccountAt(0.79)],
    'the reading is from a window that has reset' => [fn () => reviewJobSharedAccountAt(0.99, '-1 minute')],
    'a personal account covers the full shared one' => [function (): void {
        $personal = ClaudeAccount::factory()->for(User::factory(), 'owner')->create();
        reviewJobSharedAccountAt(0.99)->forceFill(['covered_by_account_id' => $personal->id, 'covered_until' => now()->addHour(), 'usage_limit_resets_at' => now()->addHour()])->save();
    }],
    'an admin raised the cap' => [function (): void {
        app(DeepReviewSettings::class)->storeGlobal(['max_account_usage' => 0.95]);
        reviewJobSharedAccountAt(0.86);
    }],
]);

it('holds the deep run at the account cap an admin saved', function () {
    app(DeepReviewSettings::class)->storeGlobal(['max_account_usage' => 0.5, 'large_change_lines' => 700]);
    reviewJobSharedAccountAt(0.6);
    $world = reviewJobWaitingForDeepPass();
    $world->repository->update(['pr_review_deep_overrides' => ['large_change_lines' => 1500]]);

    $world->run();

    expect($world->review()->deep_review['held']['percent'])->toBe(60)
        ->and($world->review()->pipeline['decision']['large_change_lines'])->toBe(1500);
});

it('waits without a sandbox while the account runs its full number of deep reviews', function () {
    $account = ClaudeAccount::factory()->system()->create(['is_default' => true, 'max_concurrent_deep_reviews' => 1]);
    TaskRun::factory()->create(['kind' => TaskRunKind::ReviewDeep, 'claude_account_id' => $account->id, 'account_slot_held_at' => now()]);
    $world = reviewJobWaitingForDeepPass();
    $world->postedReview(['deep_review' => ['status' => 'pending']]);
    $job = $world->job()->withFakeQueueInteractions();

    $job->handle($world->agent);

    $job->assertReleased(30);
    expect($world->task->fresh()->status)->toBe(TaskStatus::Pending)
        ->and($world->agent->calls)->toBe([])
        ->and($world->sandboxesCreated)->toBe(0);
});

it('runs the held deep pass once a person resumed it, past the usage cap', function () {
    reviewJobSharedAccountAt(0.99);
    $world = reviewJobWaitingForDeepPass();
    $world->fast = null;
    $world->postedReview(['deep_review' => [...ReviewJobWorld::pendingPlan(), 'held' => null, 'usage_override' => true]]);

    $world->run();

    expect($world->review()->deep_review['status'])->toBe('done')
        ->and($world->review()->deep_review['usage_override'] ?? null)->toBeNull()
        ->and($world->review()->deep_review['held'] ?? null)->toBeNull();
});

it('runs only the deep pass when the job is retried with a pending plan', function () {
    $world = reviewJobWaitingForDeepPass();
    $world->fast = null;
    $world->parseFails = new RuntimeException('the first review must not be parsed again');
    $world->postedReview(['deep_review' => ReviewJobWorld::pendingPlan()]);

    $world->run();

    expect($world->agent->calls)->toHaveCount(1)
        ->and($world->agent->calls[0]->agents)->toHaveKey('review-logic')
        ->and($world->reviews)->toHaveCount(1)
        ->and($world->review()->deep_review['status'])->toBe('done')
        ->and($world->review()->github_review_id)->toBe(7001)
        ->and($world->review()->deep_review['fast_github_review_id'])->toBe(7001)
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('posts nothing when the job is retried with nothing left to do', function (?array $plan) {
    $world = reviewJobWaitingForDeepPass();
    $world->fast = $world->deep = null;
    $world->postedReview(['deep_review' => $plan]);

    $world->run();

    expect($world->agent->calls)->toBe([])
        ->and($world->reviews)->toBe([])
        ->and($world->comments)->toBe([])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
    $world->review();
})->with([
    'the deep review is done' => [['status' => 'done', 'should_run' => true]],
    'there was no deep plan' => [null],
]);

it('says why the deep review failed when the job gives up while it is held', function () {
    $world = reviewJobWaitingForDeepPass();
    $until = now()->addMinutes(20)->toIso8601String();
    $review = $world->postedReview(['graphics' => ['first' => []], 'deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 90, 'until' => $until]]]);

    $world->job()->failed(new RuntimeException('retry window over'));

    expect($review->fresh()->deep_review)->toMatchArray([
        'status' => 'failed', 'failure' => 'The Claude account stayed near its 5-hour limit, so the deep review never started.',
        'failure_kind' => 'usage_limit', 'resets_at' => $until,
    ]);
});

it('makes a plain first review final when its deep review died with the job', function (string $style) {
    $world = reviewJobWaitingForDeepPass($style);
    $world->repository->setApproval(2, 'enforce', null);
    $world->deep = new AccountSlotUnavailable('no slot');
    $job = $world->job()->withFakeQueueInteractions();
    $job->handle($world->agent);
    $review = $world->review();
    $review->update(['deep_review' => [...$review->deep_review, 'status' => 'running']]);
    Queue::fake([AddReviewGraphicsJob::class]);

    $world->job()->failed(new RuntimeException('The job timed out.'));

    $review->refresh();
    if ($style === 'labels') {
        expect($review->deep_review['status'])->toBe('running')->and($world->statusEdits)->toBe([]);

        return;
    }
    expect($review->deep_review['status'])->toBe('failed')
        ->and($review->deep_review['failure'])->toBe('The review job stopped before the deep review finished.')
        ->and($review->deep_review['fast']['status_line'])->toBe('failed')
        ->and($world->statusEdits)->toHaveCount(1)
        ->and($world->statusEdits[0][4])->toStartWith('**First pass.** The deeper review did not finish, so this review stands alone.')
        ->and(ReviewBodyComposer::isFinal($review, 'first'))->toBeTrue();
    Queue::assertPushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->which === 'first');
})->with(['plain', 'labels']);

it('lets a deep review wait a day for its account', function () {
    expect((new ReviewJobWorld)->job()->retryUntil()->getTimestamp())->toBe(now()->addDay()->getTimestamp());
});
