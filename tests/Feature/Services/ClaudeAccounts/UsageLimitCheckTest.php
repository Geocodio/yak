<?php

use App\Enums\ThreadBlockReason;
use App\Jobs\CheckUsageLimitJob;
use App\Jobs\Threads\CheckThreadUsageLimitJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\UsageLimitCheck;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->mock(AuthProxyPlaceholders::class, function ($mock) {
        $mock->shouldReceive('issue')->andReturn('yakph-placeholder');
        $mock->shouldReceive('revoke');
    });
    $this->account = ClaudeAccount::factory()->usageLimited(now()->addDays(3)->toImmutable())->create();
    $this->thread = Thread::factory()->create(['claude_account_id' => $this->account->id, 'model' => 'opus', 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);
});

function claudeAnswers(array ...$lines): void
{
    Process::fake(['*' => Process::result(implode("\n", array_map(json_encode(...), $lines)))]);
}

it('lifts the block, keeps the new reading and forgets the notice when Claude answers', function () {
    $user = User::factory()->create();
    Cache::put("account-problem:{$this->account->id}:usage-limit:{$user->id}", true, 600);
    $resetsAt = now()->addDays(3)->getTimestamp();
    claudeAnswers(
        ['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'allowed', 'resetsAt' => $resetsAt, 'unifiedWindows' => ['seven_day' => ['utilization' => 0, 'resetsAt' => $resetsAt, 'status' => 'allowed']]]],
        ['type' => 'result', 'is_error' => false, 'result' => 'OK'],
    );

    expect(app(UsageLimitCheck::class)->isStillAtLimit($this->account))->toBeFalse()
        ->and($this->thread->refresh()->blocked_reason)->toBeNull()
        ->and($this->account->refresh()->usage_limit_resets_at)->toBeNull()
        ->and(ClaudeAccountUsageSample::query()->sole()->utilisation)->toEqual(0)
        ->and(Cache::has("account-problem:{$this->account->id}:usage-limit:{$user->id}"))->toBeFalse();
    Process::assertRan(fn ($process) => in_array('opus', $process->command, true));
});

it('keeps the block and takes the new reset time when Claude refuses', function () {
    $resetsAt = now()->addDay()->startOfSecond();
    claudeAnswers(
        ['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => $resetsAt->getTimestamp()]],
        ['type' => 'result', 'is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached'],
    );

    expect(app(UsageLimitCheck::class)->isStillAtLimit($this->account))->toBeTrue()
        ->and($this->thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::UsageLimit)
        ->and($this->account->refresh()->usage_limit_resets_at->getTimestamp())->toBe($resetsAt->getTimestamp());
});

it('changes nothing when Claude gives no clear answer', function () {
    $before = $this->account->refresh()->usage_limit_resets_at;
    Process::fake(['*' => Process::result('', 'boom', 1)]);

    expect(app(UsageLimitCheck::class)->isStillAtLimit($this->account))->toBeNull()
        ->and($this->thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::UsageLimit)
        ->and($this->account->refresh()->usage_limit_resets_at)->toEqual($before);
});

it('checks on Fable when a blocked thread uses it', function () {
    Thread::factory()->create(['claude_account_id' => $this->account->id, 'model' => 'fable', 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()->subHour()]);
    claudeAnswers(['type' => 'result', 'is_error' => true, 'api_error_status' => 500]);

    app(UsageLimitCheck::class)->isStillAtLimit($this->account);

    Process::assertRan(fn ($process) => in_array('fable', $process->command, true));
});

it('checks on the model of a run that hit the limit without blocking a thread', function () {
    $this->thread->forceFill(['blocked_reason' => null])->save();
    $this->account->recordUsageLimit(null, 'fable');
    $this->account->recordUsageLimit(null, 'opus');
    claudeAnswers(['type' => 'result', 'is_error' => true, 'api_error_status' => 500]);

    app(UsageLimitCheck::class)->isStillAtLimit($this->account);

    Process::assertRan(fn ($process) => in_array('fable', $process->command, true));
});

it('never moves the reset later, so a Fable limit does not hold back other models', function () {
    $this->account->forceFill(['usage_limit_resets_at' => now()->addHours(2)->startOfSecond()])->save();
    $before = $this->account->refresh()->usage_limit_resets_at;
    claudeAnswers(
        ['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => now()->addDays(4)->getTimestamp()]],
        ['type' => 'result', 'is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached'],
    );

    expect(app(UsageLimitCheck::class)->isStillAtLimit($this->account))->toBeTrue()
        ->and($this->account->refresh()->usage_limit_resets_at)->toEqual($before);
});

it('queues a check only for accounts that wait for a limit', function () {
    Queue::fake();
    ClaudeAccount::factory()->create();

    CheckUsageLimitJob::dispatchForLimitedAccounts();

    Queue::assertPushed(CheckUsageLimitJob::class, 1);
});

it('checks from the notice in a job and reports that the account is still at its limit', function () {
    Queue::fake();
    Process::preventStrayProcesses();

    $this->actingAs(User::factory()->create())->post(route('threads.usage-limit.check', $this->thread))->assertRedirect();

    $run = ActionRun::query()->where('kind', CheckThreadUsageLimitJob::KIND)->sole();
    Queue::assertPushed(CheckThreadUsageLimitJob::class, 1);

    claudeAnswers(['type' => 'result', 'is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached']);
    (new CheckThreadUsageLimitJob($run->id, $this->thread->id))->handle();

    expect($run->refresh()->status)->toBe('done')->and($run->result)->toBe(['isStillAtLimit' => true]);
});
