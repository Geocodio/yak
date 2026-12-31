<?php

use App\Enums\ThreadBlockReason;
use App\Jobs\CheckUsageLimitJob;
use App\Jobs\Threads\CheckThreadUsageLimitJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\ClaudeAccounts\UsageLimitCheck;
use App\Services\Threads\AuthProxyPlaceholders;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->mock(AuthProxyPlaceholders::class)->shouldIgnoreMissing()->shouldReceive('issue')->andReturn('yakph-placeholder');
    Process::preventStrayProcesses();
    $this->account = ClaudeAccount::factory()->usageLimited(now()->addDays(3)->toImmutable())->create();
    $this->thread = Thread::factory()->create(['claude_account_id' => $this->account->id, 'model' => 'opus', 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);
    $this->answers = fn (array ...$lines) => Process::fake(['*' => Process::result(implode("\n", array_map(json_encode(...), $lines)))]);
    $this->refusal = ['type' => 'result', 'is_error' => true, 'api_error_status' => 429, 'api_error' => 'usage_limit_reached'];
    $this->rejected = fn (int $resetsAt): array => ['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'rejected', 'resetsAt' => $resetsAt]];
});

it('lifts the block, keeps the new reading and forgets the notice when Claude answers', function () {
    $user = User::factory()->create();
    Cache::put("account-problem:{$this->account->id}:usage-limit:{$user->id}", true, 600);
    $resetsAt = now()->addDays(3)->getTimestamp();
    $this->account->forceFill(['covered_until' => now()->addDays(3)])->save();
    ($this->answers)(
        ['type' => 'rate_limit_event', 'rate_limit_info' => ['status' => 'allowed', 'resetsAt' => $resetsAt, 'unifiedWindows' => ['seven_day' => ['utilization' => 0, 'resetsAt' => $resetsAt, 'status' => 'allowed']]]],
        ['type' => 'result', 'is_error' => false, 'result' => 'OK'],
    );

    expect(app(UsageLimitCheck::class)->isStillAtLimit($this->account))->toBeFalse()
        ->and($this->thread->refresh()->blocked_reason)->toBeNull()
        ->and($this->account->refresh()->usage_limit_resets_at)->toBeNull()
        ->and($this->account->covered_until)->toBeNull()
        ->and(ClaudeAccountUsageSample::query()->sole()->utilisation)->toEqual(0)
        ->and(Cache::has("account-problem:{$this->account->id}:usage-limit:{$user->id}"))->toBeFalse();
});

it('keeps the block when Claude refuses, and only ever moves the reset earlier', function (int $hours, int $expected) {
    $this->account->forceFill(['usage_limit_resets_at' => now()->addDays(2)])->save();
    ($this->answers)(($this->rejected)(now()->addHours($hours)->getTimestamp()), $this->refusal);

    expect(app(UsageLimitCheck::class)->isStillAtLimit($this->account))->toBeTrue()
        ->and($this->thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::UsageLimit)
        ->and($this->account->refresh()->usage_limit_resets_at->getTimestamp())->toBe(now()->addHours($expected)->getTimestamp());
})->with(['earlier' => [24, 24], 'later, as for Fable alone' => [96, 48]]);

it('changes nothing when Claude gives no clear answer', function () {
    $before = $this->account->refresh()->usage_limit_resets_at;
    Process::fake(['*' => Process::result('', 'boom', 1)]);

    expect(app(UsageLimitCheck::class)->isStillAtLimit($this->account))->toBeNull()
        ->and($this->thread->refresh()->blocked_reason)->toBe(ThreadBlockReason::UsageLimit)
        ->and($this->account->refresh()->usage_limit_resets_at)->toEqual($before);
});

it('checks on the model that hit the limit, Fable first', function (Closure $arrange, string $model) {
    $arrange($this->account, $this->thread);
    ($this->answers)(['type' => 'result', 'is_error' => true, 'api_error_status' => 500]);

    app(UsageLimitCheck::class)->isStillAtLimit($this->account);

    Process::assertRan(fn ($process): bool => $process->command[3] === $model);
})->with([
    'blocked thread' => [fn () => null, 'opus'],
    'older blocked Fable thread' => [fn (ClaudeAccount $account) => Thread::factory()->create(['claude_account_id' => $account->id, 'model' => 'fable', 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()->subHour()]), 'fable'],
    'run without a blocked thread' => [function (ClaudeAccount $account, Thread $thread) {
        $thread->forceFill(['blocked_reason' => null])->save();
        $account->recordUsageLimit(null, 'fable');
        $account->recordUsageLimit(null, 'opus');
    }, 'fable'],
]);

it('queues a check only for accounts that wait for a limit', function () {
    Queue::fake();
    ClaudeAccount::factory()->create();
    ClaudeAccount::factory()->invalid()->usageLimited()->create();

    CheckUsageLimitJob::dispatchForLimitedAccounts();

    Queue::assertPushed(CheckUsageLimitJob::class, 1);
    Queue::assertPushed(CheckUsageLimitJob::class, fn (CheckUsageLimitJob $job): bool => $job->accountId === $this->account->id);
});

it('checks from the notice in a job and reports that the account is still at its limit', function () {
    Queue::fake();

    $this->actingAs(User::factory()->create())->post(route('threads.usage-limit.check', $this->thread))->assertRedirect();

    $run = ActionRun::query()->where('kind', CheckThreadUsageLimitJob::KIND)->sole();
    Queue::assertPushed(CheckThreadUsageLimitJob::class, 1);
    Process::assertNothingRan();

    ($this->answers)($this->refusal);
    (new CheckThreadUsageLimitJob($run->id, $this->thread->id))->handle();

    expect($run->refresh()->status)->toBe('done')
        ->and($run->result)->toBe(['isStillAtLimit' => true]);
});

it('refuses a check on a thread the person cannot open', function (string $hiddenBy) {
    Queue::fake();
    if ($hiddenBy === 'repository') {
        Repository::factory()->create(['slug' => 'acme/secret']);
        $this->thread->forceFill(['repo' => 'acme/secret'])->save();
        askGitHubWhoOpensRepositories();
    } else {
        $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();
    }

    $this->actingAs(User::factory()->create())->post(route('threads.usage-limit.check', $this->thread))->assertNotFound();

    Queue::assertNothingPushed();
})->with(['repository', 'private thread']);
