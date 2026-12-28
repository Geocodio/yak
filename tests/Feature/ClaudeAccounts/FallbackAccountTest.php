<?php

use App\Actions\CoverSharedAccount;
use App\Enums\ClaudeAccountWork;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnState;
use App\Http\Resources\ClaudeAccountRoutesData;
use App\Http\Resources\ThreadNoticeData;
use App\Http\Resources\UsageLimitsData;
use App\Jobs\ContinueOnFallbackAccountJob;
use App\Jobs\Repositories\RerunPullRequestReviewJob;
use App\Jobs\WarnWeeklyUsageJob;
use App\Mail\AccountProblemMail;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadSession;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\AccountConcurrency;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\ClaudeAccounts\FallbackAccounts;
use App\Services\ClaudeAccounts\UsageHistory;
use App\Services\ClaudeAccounts\UsageReadings;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadTurns;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    $this->travelTo('2026-12-16 11:30:00');
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->main = ClaudeAccount::factory()->system()->default()->create(['name' => 'Yak Acme', 'validated_at' => now()]);
    $this->backup = ClaudeAccount::factory()->system()->create(['name' => 'Yak Backup', 'validated_at' => now(), 'is_fallback' => true]);
    $this->limit = fn (ClaudeAccount $account) => $account->recordUsageLimit(CarbonImmutable::parse('2026-12-19 09:30:00'));
});

it('covers a team account that reaches its limit with the fallback until the reset', function (): void {
    ($this->limit)($this->main);

    expect($this->main->fresh())->covered_by_account_id->toBe($this->backup->id)
        ->and($this->main->fresh()->covered_until->toDateTimeString())->toBe('2026-12-19 09:30:00')
        ->and(app(ClaudeAccountResolver::class)->routedAccountFor('acme/app', ClaudeAccountWork::Reviews)->standIn()->id)->toBe($this->backup->id);
    Queue::assertPushed(ContinueOnFallbackAccountJob::class, fn (ContinueOnFallbackAccountJob $job): bool => $job->accountId === $this->main->id);
});

it('covers nothing while the setting is off', function (): void {
    $this->backup->update(['is_fallback' => false]);

    ($this->limit)($this->main);

    expect($this->main->fresh()->covered_by_account_id)->toBeNull();
    Queue::assertNothingPushed();
});

it('leaves an account alone that runs no team work, and covers one that team work is routed to', function (): void {
    $personal = ClaudeAccount::factory()->create(['validated_at' => now()]);

    ($this->limit)($personal);
    expect($personal->fresh()->covered_by_account_id)->toBeNull();

    ClaudeAccountRoute::factory()->create(['repo' => 'acme/app', 'work' => 'reviews', 'claude_account_id' => $personal->id]);
    app(FallbackAccounts::class)->apply();

    expect($personal->fresh()->covered_by_account_id)->toBe($this->backup->id);
});

it('never moves work twice: not from the fallback, and not onto one that is at its limit', function (): void {
    ($this->limit)($this->backup);
    ($this->limit)($this->main);

    expect($this->backup->fresh()->covered_by_account_id)->toBeNull()
        ->and($this->main->fresh()->covered_by_account_id)->toBeNull();
});

it('keeps a cover that a person ended until the reset', function (): void {
    ($this->limit)($this->main);
    app(CoverSharedAccount::class)->stop($this->main->fresh());

    app(FallbackAccounts::class)->apply();
    expect($this->main->fresh()->covered_by_account_id)->toBeNull();

    $this->travelTo('2026-12-19 09:31:00');
    $this->main->fresh()->recordUsageLimit(CarbonImmutable::parse('2026-12-26 09:30:00'));
    expect($this->main->fresh()->covered_by_account_id)->toBe($this->backup->id);
});

it('starts new team threads on the fallback, and leaves a picked or personal account', function (): void {
    ($this->limit)($this->main);
    $resolver = app(ClaudeAccountResolver::class);
    $person = User::factory()->create();
    $owner = User::factory()->create();
    $own = ClaudeAccount::factory()->default()->create(['owner_user_id' => $owner->id, 'validated_at' => now()]);

    expect($resolver->forNewThread(null, 'acme/app', null, null)->account->id)->toBe($this->backup->id)
        ->and($resolver->forNewThread($person, 'acme/app', null, null)->account->id)->toBe($this->backup->id)
        ->and($resolver->forObservation('acme/app')->account->id)->toBe($this->backup->id)
        ->and($resolver->forNewThread($person, 'acme/app', $this->main->id, null)->account->id)->toBe($this->main->id)
        ->and($resolver->forNewThread($owner, 'acme/app', null, null)->account->id)->toBe($own->id);
});

it('runs the stopped reviews again on the fallback, once', function (): void {
    $url = 'https://github.com/acme/app/pull/41';
    $review = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/app', 'external_id' => $url, 'context' => json_encode(['pr_number' => 41])]);
    TaskRun::factory()->create(['yak_task_id' => $review->id, 'claude_account_id' => $this->main->id, 'kind' => TaskRunKind::Review, 'error_subtype' => 'usage_limit']);
    ($this->limit)($this->main);

    $job = new ContinueOnFallbackAccountJob($this->main->id);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);

    Queue::assertPushed(RerunPullRequestReviewJob::class, 1);
});

it('moves a waiting thread that Yak opened and that never ran, and no other', function (): void {
    ($this->limit)($this->main);
    $blocked = ['claude_account_id' => $this->main->id, 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()];
    $fresh = Thread::factory()->create([...$blocked, 'created_by_user_id' => null]);
    $ran = Thread::factory()->create([...$blocked, 'created_by_user_id' => null]);
    ThreadSession::factory()->create(['thread_id' => $ran->id]);
    $persons = Thread::factory()->create([...$blocked, 'created_by_user_id' => User::factory()->create()->id]);
    $this->mock(QueuedMessageRunner::class)->shouldReceive('startNext')->once()->withArgs(fn (Thread $thread): bool => $thread->is($fresh));

    app()->call([new ContinueOnFallbackAccountJob($this->main->id), 'handle']);

    expect($fresh->fresh())->claude_account_id->toBe($this->backup->id)->blocked_reason->toBeNull()
        ->and($ran->fresh())->claude_account_id->toBe($this->main->id)->blocked_reason->toBe(ThreadBlockReason::UsageLimit)
        ->and($persons->fresh()->claude_account_id)->toBe($this->main->id)
        ->and(ThreadNoticeData::for($ran->fresh(), null)['body'])->toContain('A new thread can start now on Yak Backup.');
});

it('warns once in a week when an account has used 90% of it', function (): void {
    $reading = fn (string $window, float $utilisation, int $secondsLater = 0) => app(UsageReadings::class)->record($this->main, [
        'type' => 'rate_limit_event',
        'rate_limit_info' => ['unifiedWindows' => [$window => ['utilization' => $utilisation, 'resetsAt' => now()->addHours(5)->getTimestamp() + $secondsLater]]],
    ], now());

    $reading('seven_day', 0.89);
    $reading('five_hour', 0.95);
    $reading('seven_day', 1.0);
    Queue::assertNotPushed(WarnWeeklyUsageJob::class);

    $reading('seven_day', 0.91);
    $reading('seven_day', 0.93, 5);
    Queue::assertPushed(WarnWeeklyUsageJob::class, 1);
});

it('lets an admin choose the fallback and turn it off, which sends the work back, without any outside call', function (): void {
    Http::preventStrayRequests();
    ($this->limit)($this->main);
    $admin = User::factory()->admin()->create();
    $url = route('settings.claude-accounts.fallback.update');

    $this->actingAs(User::factory()->create())->put($url, ['account_id' => null])->assertForbidden();
    $this->actingAs($admin)->put($url, ['account_id' => ClaudeAccount::factory()->create(['validated_at' => now()])->id])->assertSessionHasErrors('account_id');
    $this->put($url, ['account_id' => ClaudeAccount::factory()->system()->invalid()->create(['name' => 'Old', 'validated_at' => now()])->id])
        ->assertSessionHasErrors(['account_id' => "Old can't be the fallback: it needs a new secret. Replace the secret, then pick it again."]);

    $this->put($url, ['account_id' => null])->assertSessionHasNoErrors();
    expect($this->backup->fresh()->is_fallback)->toBeFalse()
        ->and($this->main->fresh()->covered_until)->toBeNull();

    $this->put($url, ['account_id' => $this->backup->id])->assertSessionHasNoErrors();
    expect($this->main->fresh()->covered_by_account_id)->toBe($this->backup->id);
});

it('covers again with the fallback when the person asks for it', function (): void {
    ($this->limit)($this->main);
    app(CoverSharedAccount::class)->stop($this->main->fresh());

    $this->actingAs(User::factory()->admin()->create())->post(route('settings.claude-accounts.stand-in.store', $this->main))->assertRedirect();

    expect($this->main->fresh()->covered_by_account_id)->toBe($this->backup->id);
});

it('emails the admins about a shared account and names where the work goes next', function (): void {
    Mail::fake();
    $admin = User::factory()->admin()->create();
    User::factory()->create();

    app()->call([new WarnWeeklyUsageJob($this->main->id, CarbonImmutable::parse('2026-12-19 09:30:00')->getTimestamp()), 'handle']);

    Mail::assertSent(AccountProblemMail::class, 1);
    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($admin->email)
        && str_contains($mail->render(), 'When it reaches the limit, new team work moves to &quot;Yak Backup&quot;.'));
});

it('gives the fallback no work while it is at its own limit', function (): void {
    ($this->limit)($this->main);
    ($this->limit)($this->backup);

    expect($this->main->fresh()->standIn()->id)->toBe($this->main->id)
        ->and(app(ClaudeAccountResolver::class)->forNewThread(null, 'acme/app', null, null)->account->id)->toBe($this->main->id);
});

it('moves a thread of Yak that is queued for the account, with its turn, and does not start a second one', function (): void {
    ($this->limit)($this->main);
    $queued = Thread::factory()->create(['claude_account_id' => $this->main->id, 'blocked_reason' => ThreadBlockReason::WaitingForAccount, 'blocked_at' => now(), 'created_by_user_id' => null]);
    $turn = TaskRun::factory()->create(['thread_id' => $queued->id, 'claude_account_id' => $this->main->id, 'turn_state' => TurnState::WaitingForAccount, 'finished_at' => null]);
    $this->mock(QueuedMessageRunner::class)->shouldNotReceive('startNext');

    app()->call([new ContinueOnFallbackAccountJob($this->main->id), 'handle']);

    expect($turn->fresh()->claude_account_id)->toBe($this->backup->id)
        ->and($queued->fresh())->claude_account_id->toBe($this->backup->id)->blocked_reason->toBe(ThreadBlockReason::WaitingForAccount);
});

it('takes a slot of the fallback for a turn that held one, and queues it when the fallback is full', function (): void {
    ($this->limit)($this->main);
    $this->backup->update(['max_concurrent_turns' => 1]);
    $waiting = fn (): TaskRun => TaskRun::factory()->create([
        'thread_id' => Thread::factory()->create(['claude_account_id' => $this->main->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'created_by_user_id' => null])->id,
        'claude_account_id' => $this->main->id, 'turn_state' => TurnState::WaitingForSandbox, 'account_slot_held_at' => now(), 'finished_at' => null,
    ]);
    [$first, $second] = [$waiting(), $waiting()];

    app()->call([new ContinueOnFallbackAccountJob($this->main->id), 'handle']);

    expect(app(AccountConcurrency::class)->heldCount($this->backup))->toBe(1)
        ->and(app(AccountConcurrency::class)->heldCount($this->main))->toBe(0)
        ->and($first->fresh()->getAttribute('turn_state'))->toBe(TurnState::WaitingForSandbox)
        ->and($second->fresh())->claude_account_id->toBe($this->backup->id)->account_slot_held_at->toBeNull()->turn_state->toBe(TurnState::WaitingForAccount)
        ->and($second->thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForAccount);
});

it('leaves a thread alone while its turn is being started', function (): void {
    ($this->limit)($this->main);
    $thread = Thread::factory()->create(['claude_account_id' => $this->main->id, 'created_by_user_id' => null]);
    $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'claude_account_id' => $this->main->id, 'turn_state' => TurnState::Pending, 'finished_at' => null]);
    Cache::lock("thread-turns:advance:{$turn->id}", 60)->get();

    app()->call([new ContinueOnFallbackAccountJob($this->main->id), 'handle']);

    expect($thread->fresh()->claude_account_id)->toBe($this->main->id)
        ->and($turn->fresh()->claude_account_id)->toBe($this->main->id);
});

it('starts a turn on the account it moved to, also when the account was read before the move', function (): void {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->byDefault();
    $thread = Thread::factory()->create(['claude_account_id' => $this->backup->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $turn = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'claude_account_id' => $this->backup->id, 'turn_state' => TurnState::Pending, 'finished_at' => null]);
    $fakes['concurrency']->shouldReceive('acquire')->once()->withArgs(fn (ClaudeAccount $account): bool => $account->is($this->backup))->andReturnTrue();

    (new ReflectionMethod(ThreadTurns::class, 'advance'))->invoke(app(ThreadTurns::class), $thread, $turn, $this->main);
});

/** Makes an admin's own account the fallback instead of the shared one, and has the main account reach its limit. */
function coverWithOwnAccount(): ClaudeAccount
{
    test()->admin = User::factory()->admin()->create(['name' => 'Jane Cooper']);
    $own = ClaudeAccount::factory()->create(['owner_user_id' => test()->admin->id, 'name' => 'Work', 'validated_at' => now()]);
    test()->actingAs(test()->admin)->put(route('settings.claude-accounts.fallback.update'), ['account_id' => $own->id])->assertSessionHasNoErrors();
    (test()->limit)(test()->main);

    return $own->fresh();
}

it('lets an admin make their own account the fallback, for team work but never for threads of other people', function (): void {
    $own = coverWithOwnAccount();
    $resolver = app(ClaudeAccountResolver::class);
    $person = User::factory()->create();

    expect($this->backup->fresh()->is_fallback)->toBeFalse()
        ->and($resolver->routedAccountFor('acme/app', ClaudeAccountWork::Reviews)->standIn()->id)->toBe($own->id)
        ->and($resolver->routedAccountFor('acme/app', ClaudeAccountWork::Setup)->standIn()->id)->toBe($own->id)
        ->and($resolver->forObservation('acme/app')->account->id)->toBe($own->id)
        ->and($resolver->forNewThread($person, 'acme/app', null, null)->account->id)->toBe($this->main->id)
        ->and($resolver->forNewThread(null, 'acme/app', null, null)->account->id)->toBe($this->main->id)
        ->and($resolver->forConversation($person)->id)->toBe($this->main->id);
});

it('starts the cover of an own fallback account again when an admin asks for it', function (): void {
    $own = coverWithOwnAccount();
    app(CoverSharedAccount::class)->stop($this->main->fresh());

    $this->post(route('settings.claude-accounts.stand-in.store', $this->main))->assertRedirect();

    expect($this->main->fresh()->covered_by_account_id)->toBe($own->id);
});

it('moves only the observations that wait to an own fallback account', function (): void {
    $own = coverWithOwnAccount();
    $waiting = function (string $source): Thread {
        $thread = Thread::factory()->create(['claude_account_id' => $this->main->id, 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now(), 'created_by_user_id' => null]);
        YakTask::factory()->create(['thread_id' => $thread->id, 'source' => $source]);

        return $thread;
    };
    [$observation, $fromChannel] = [$waiting('sentry'), $waiting('slack')];
    $this->mock(QueuedMessageRunner::class)->shouldReceive('startNext')->once();

    app()->call([new ContinueOnFallbackAccountJob($this->main->id), 'handle']);

    expect($observation->fresh()->claude_account_id)->toBe($own->id)
        ->and($fromChannel->fresh()->claude_account_id)->toBe($this->main->id);
});

it('shows other people whose account the fallback is and whether it can take work, never its name or usage', function (): void {
    Mail::fake();
    $own = coverWithOwnAccount();
    $own->update(['status' => 'expired']);
    ClaudeAccountUsageSample::factory()->create(['claude_account_id' => $own->id, 'utilisation' => 0.42]);
    $other = User::factory()->admin()->create();
    $seenBy = fn (User $user): array => collect(ClaudeAccountRoutesData::for($user)['accounts'])->firstWhere('id', $own->id);
    $ran = Thread::factory()->create(['claude_account_id' => $this->main->id, 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now()]);

    expect($seenBy($other))->toMatchArray(['name' => "Jane's account", 'usable' => false, 'weekly' => null, 'isMine' => false])
        ->and($seenBy($this->admin)['name'])->toBe('Work')
        ->and($seenBy($this->admin)['weekly']['percent'])->toBe(42)
        ->and(json_encode(UsageLimitsData::for($other, app(UsageHistory::class))))->not->toContain('Work');

    $own->update(['status' => 'active']);
    expect(ThreadNoticeData::for($ran, $other)['body'])->not->toContain('A new thread can start now')
        ->and(ThreadNoticeData::for($ran, $this->admin)['body'])->toContain('A new thread can start now on Work.');

    app()->call([new WarnWeeklyUsageJob($this->main->id, CarbonImmutable::parse('2026-12-19 09:30:00')->getTimestamp()), 'handle']);
    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => str_contains(html_entity_decode($mail->render(), ENT_QUOTES), 'moves to "Jane\'s account"'));
});

it('stops using an own fallback account once its owner is no admin any more', function (): void {
    $own = coverWithOwnAccount();

    $this->actingAs(User::factory()->admin()->create())
        ->patch(route('settings.people.update', $this->admin), ['role' => 'member'])
        ->assertSessionHasNoErrors();

    expect($own->fresh()->is_fallback)->toBeFalse()
        ->and($this->main->fresh())->covered_by_account_id->toBeNull()->covered_until->toBeNull();
});

it('lists an own fallback account for another admin before it covers anything', function (): void {
    $own = ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->admin(), 'name' => 'Work', 'validated_at' => now()]);
    $seen = fn (): array => array_column(ClaudeAccountRoutesData::for(User::factory()->admin()->create())['accounts'], 'id');

    expect($seen())->not->toContain($own->id);

    app(FallbackAccounts::class)->choose($own);

    expect($seen())->toContain($own->id);
});
