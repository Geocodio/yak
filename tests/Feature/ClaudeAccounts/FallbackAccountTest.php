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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    $this->main = ClaudeAccount::factory()->system()->default()->create(['name' => 'Yak Acme', 'validated_at' => now()]);
    $this->backup = ClaudeAccount::factory()->system()->create(['name' => 'Yak Backup', 'validated_at' => now(), 'is_fallback' => true]);
    $this->resetsAt = now()->addDays(3)->toImmutable();
    $this->limit = fn (ClaudeAccount $account) => $account->recordUsageLimit($this->resetsAt);
    $this->continueWork = fn () => app()->call([new ContinueOnFallbackAccountJob($this->main->id), 'handle']);
    $this->blocked = fn (array $attributes = []): Thread => Thread::factory()->create(['claude_account_id' => $this->main->id, 'blocked_reason' => ThreadBlockReason::UsageLimit, 'blocked_at' => now(), 'created_by_user_id' => null, ...$attributes]);
});

it('covers a team account at its limit with the fallback until the reset', function (): void {
    ($this->limit)($this->main);

    expect($this->main->fresh())->covered_by_account_id->toBe($this->backup->id)
        ->and($this->main->fresh()->covered_until->toDateTimeString())->toBe($this->resetsAt->toDateTimeString());
    Queue::assertPushed(ContinueOnFallbackAccountJob::class, fn (ContinueOnFallbackAccountJob $job): bool => $job->accountId === $this->main->id);
});

it('covers nothing while there is no fallback', function (): void {
    $this->backup->update(['is_fallback' => false]);

    // By hand, while the default works: a shared account that is no fallback takes over only a person's own.
    $other = ClaudeAccount::factory()->system()->create(['validated_at' => now()]);
    ($this->limit)($other);
    $this->actingAs(User::factory()->admin()->create())->post(route('settings.claude-accounts.stand-in.store', $other))->assertConflict();
    expect($other->fresh()->covered_by_account_id)->toBeNull();

    ($this->limit)($this->main);

    expect($this->main->fresh()->covered_by_account_id)->toBeNull();
    Queue::assertNothingPushed();
});

it('covers a personal account only when team work is routed to it', function (): void {
    $personal = ClaudeAccount::factory()->create();

    ($this->limit)($personal);
    expect($personal->fresh()->covered_by_account_id)->toBeNull();

    ClaudeAccountRoute::factory()->create(['claude_account_id' => $personal->id]);
    app(FallbackAccounts::class)->apply();

    expect($personal->fresh()->covered_by_account_id)->toBe($this->backup->id);
});

it('never moves work twice, and gives a fallback at its own limit none', function (string $first): void {
    ($this->limit)($this->{$first});
    ($this->limit)($first === 'main' ? $this->backup : $this->main);

    expect($this->backup->fresh()->covered_by_account_id)->toBeNull()
        ->and($this->main->fresh()->standIn()->id)->toBe($this->main->id)
        ->and(app(ClaudeAccountResolver::class)->forNewThread(null, 'acme/app', null, null)->account->id)->toBe($this->main->id);
})->with(['main', 'backup']);

it('keeps a cover that a person ended until the reset, unless an admin asks for it again', function (): void {
    ($this->limit)($this->main);
    app(CoverSharedAccount::class)->stop($this->main->fresh());
    app(FallbackAccounts::class)->apply();
    $waiting = ($this->blocked)();
    ($this->continueWork)();
    expect($this->main->fresh()->covered_by_account_id)->toBeNull()
        ->and($waiting->fresh()->claude_account_id)->toBe($this->main->id);

    $this->actingAs(User::factory()->admin()->create())->post(route('settings.claude-accounts.stand-in.store', $this->main))->assertRedirect();
    expect($this->main->fresh()->covered_by_account_id)->toBe($this->backup->id);

    app(CoverSharedAccount::class)->stop($this->main->fresh());
    $this->travelTo($this->resetsAt->addMinute());
    $this->main->fresh()->recordUsageLimit(now()->addDays(3)->toImmutable());
    expect($this->main->fresh()->covered_by_account_id)->toBe($this->backup->id);
});

it('lets only those who manage an account move its work to another', function (): void {
    ($this->limit)($this->main);
    app(CoverSharedAccount::class)->stop($this->main->fresh());
    $personal = ClaudeAccount::factory()->create();
    ($this->limit)($personal);

    $this->actingAs(User::factory()->create())->post(route('settings.claude-accounts.stand-in.store', $this->main))->assertForbidden();
    $this->delete(route('settings.claude-accounts.stand-in.destroy', $this->main))->assertForbidden();
    $this->post(route('settings.claude-accounts.stopped-reviews.run', $personal))->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->post(route('settings.claude-accounts.stand-in.store', $personal))->assertForbidden();

    expect($this->main->fresh()->covered_by_account_id)->toBeNull()
        ->and($personal->fresh()->covered_by_account_id)->toBeNull();
});

it('covers no person\'s own account, also when it is at its limit', function (): void {
    $own = ClaudeAccount::factory()->create();
    $spare = ClaudeAccount::factory()->create();
    ($this->limit)($own);

    $this->actingAs($spare->owner)->post(route('usage.cover.store', $own), ['account_id' => $spare->id])->assertForbidden();

    expect($own->fresh()->covered_by_account_id)->toBeNull();
});

it('starts new team threads on the fallback, and leaves a picked or personal account', function (): void {
    ($this->limit)($this->main);
    $resolver = app(ClaudeAccountResolver::class);
    $person = User::factory()->create();
    $own = ClaudeAccount::factory()->default()->create();
    $for = fn (?User $starter, ?int $chosen = null): int => $resolver->forNewThread($starter, 'acme/app', $chosen, null)->account->id;

    expect($for(null))->toBe($this->backup->id)
        ->and($for($person))->toBe($this->backup->id)
        ->and($resolver->forObservation('acme/app')->account->id)->toBe($this->backup->id)
        ->and($resolver->routedAccountFor('acme/app', ClaudeAccountWork::Reviews)->standIn()->id)->toBe($this->backup->id)
        ->and($for($person, $this->main->id))->toBe($this->main->id)
        ->and($for($own->owner))->toBe($own->id);
});

it('runs the stopped reviews of an active repository again on the fallback, once', function (): void {
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/old', 'is_active' => false]);
    foreach (['acme/app' => 41, 'acme/old' => 7] as $repo => $number) {
        $review = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => $repo, 'external_id' => "https://github.com/{$repo}/pull/{$number}", 'context' => json_encode(['pr_number' => $number])]);
        TaskRun::factory()->create(['yak_task_id' => $review->id, 'claude_account_id' => $this->main->id, 'kind' => TaskRunKind::Review, 'error_subtype' => 'usage_limit']);
    }
    ($this->limit)($this->main);

    ($this->continueWork)();
    ($this->continueWork)();

    Queue::assertPushed(RerunPullRequestReviewJob::class, 1);
    Queue::assertPushed(RerunPullRequestReviewJob::class, fn (RerunPullRequestReviewJob $job): bool => $job->number === 41);
});

it('moves and starts a waiting thread that Yak opened and that never ran, and no other', function (): void {
    ($this->limit)($this->main);
    $fresh = ($this->blocked)();
    $ran = ($this->blocked)();
    ThreadSession::factory()->create(['thread_id' => $ran->id]);
    $persons = ($this->blocked)(['created_by_user_id' => User::factory()->create()->id]);
    $this->mock(QueuedMessageRunner::class)->shouldReceive('startNext')->once()->withArgs(fn (Thread $thread): bool => $thread->is($fresh));

    ($this->continueWork)();

    expect($fresh->fresh())->claude_account_id->toBe($this->backup->id)->blocked_reason->toBeNull()
        ->and($ran->fresh())->claude_account_id->toBe($this->main->id)->blocked_reason->toBe(ThreadBlockReason::UsageLimit)
        ->and($persons->fresh()->claude_account_id)->toBe($this->main->id);
});

it('moves a queued thread with its turn without starting a second one', function (): void {
    ($this->limit)($this->main);
    $queued = ($this->blocked)(['blocked_reason' => ThreadBlockReason::WaitingForAccount]);
    $turn = TaskRun::factory()->create(['thread_id' => $queued->id, 'claude_account_id' => $this->main->id, 'turn_state' => TurnState::WaitingForAccount, 'finished_at' => null]);
    $this->mock(QueuedMessageRunner::class)->shouldNotReceive('startNext');

    ($this->continueWork)();

    expect($turn->fresh()->claude_account_id)->toBe($this->backup->id)
        ->and($queued->fresh())->claude_account_id->toBe($this->backup->id)->blocked_reason->toBe(ThreadBlockReason::WaitingForAccount);
});

it('takes a slot of the fallback for a turn that held one, and queues it when the fallback is full', function (): void {
    ($this->limit)($this->main);
    $this->backup->update(['max_concurrent_turns' => 1]);
    $waiting = fn (): TaskRun => TaskRun::factory()->create([
        'thread_id' => ($this->blocked)(['blocked_reason' => ThreadBlockReason::WaitingForSandbox])->id,
        'claude_account_id' => $this->main->id, 'turn_state' => TurnState::WaitingForSandbox, 'account_slot_held_at' => now(), 'finished_at' => null,
    ]);
    [$first, $second] = [$waiting(), $waiting()];

    ($this->continueWork)();

    expect(app(AccountConcurrency::class)->heldCount($this->backup))->toBe(1)
        ->and(app(AccountConcurrency::class)->heldCount($this->main))->toBe(0)
        ->and($first->fresh()->getAttribute('turn_state'))->toBe(TurnState::WaitingForSandbox)
        ->and($second->fresh())->claude_account_id->toBe($this->backup->id)->account_slot_held_at->toBeNull()->turn_state->toBe(TurnState::WaitingForAccount)
        ->and($second->thread->fresh()->blocked_reason)->toBe(ThreadBlockReason::WaitingForAccount);
});

it('leaves a thread alone while its turn is being started', function (): void {
    ($this->limit)($this->main);
    $thread = ($this->blocked)(['blocked_reason' => null]);
    $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'claude_account_id' => $this->main->id, 'turn_state' => TurnState::Pending, 'finished_at' => null]);
    Cache::lock("thread-turns:advance:{$turn->id}", 60)->get();

    ($this->continueWork)();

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

it('emails only the admins about a shared account and names where the work goes next', function (): void {
    Mail::fake();
    $admin = User::factory()->admin()->create();
    User::factory()->create();

    app()->call([new WarnWeeklyUsageJob($this->main->id, $this->resetsAt->getTimestamp()), 'handle']);

    Mail::assertSent(AccountProblemMail::class, 1);
    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($admin->email)
        && str_contains($mail->render(), 'When it reaches the limit, new team work moves to &quot;Yak Backup&quot;.'));
});

it('lets only an admin choose the fallback, among shared and own accounts that work', function (): void {
    ($this->limit)($this->main);
    $url = route('settings.claude-accounts.fallback.update');

    $this->actingAs(User::factory()->create())->put($url, ['account_id' => null])->assertForbidden();
    expect($this->backup->fresh()->is_fallback)->toBeTrue();

    $this->actingAs(User::factory()->admin()->create())->put($url, ['account_id' => ClaudeAccount::factory()->create(['validated_at' => now()])->id])
        ->assertSessionHasErrors('account_id');
    $this->put($url, ['account_id' => ClaudeAccount::factory()->system()->invalid()->create(['name' => 'Old', 'validated_at' => now()])->id])
        ->assertSessionHasErrors(['account_id' => "Old can't be the fallback: it needs a new secret. Replace the secret, then pick it again."]);

    // Turning it off sends the work back, and choosing it again takes it over.
    $this->put($url, ['account_id' => null])->assertSessionHasNoErrors();
    expect($this->backup->fresh()->is_fallback)->toBeFalse()
        ->and($this->main->fresh()->covered_until)->toBeNull();

    $this->put($url, ['account_id' => $this->backup->id])->assertSessionHasNoErrors();
    expect($this->main->fresh()->covered_by_account_id)->toBe($this->backup->id);
});

/** Makes an admin's own account the fallback instead of the shared one, and has the main account reach its limit. */
function ownFallbackAccount(): ClaudeAccount
{
    test()->admin = User::factory()->admin()->create(['name' => 'Jane Cooper']);
    $own = ClaudeAccount::factory()->create(['owner_user_id' => test()->admin->id, 'name' => 'Work', 'validated_at' => now()]);
    test()->actingAs(test()->admin)->put(route('settings.claude-accounts.fallback.update'), ['account_id' => $own->id])->assertSessionHasNoErrors();
    (test()->limit)(test()->main);

    return $own->fresh();
}

it('uses the own account of an admin for team work, never for threads of people', function (): void {
    $own = ownFallbackAccount();
    $resolver = app(ClaudeAccountResolver::class);
    $person = User::factory()->create();

    expect($this->backup->fresh()->is_fallback)->toBeFalse()
        ->and($resolver->routedAccountFor('acme/app', ClaudeAccountWork::Reviews)->standIn()->id)->toBe($own->id)
        ->and($resolver->routedAccountFor('acme/app', ClaudeAccountWork::Setup)->standIn()->id)->toBe($own->id)
        ->and($resolver->forObservation('acme/app')->account->id)->toBe($own->id)
        ->and($resolver->forNewThread($person, 'acme/app', null, null)->account->id)->toBe($this->main->id)
        ->and($resolver->forNewThread(null, 'acme/app', null, null)->account->id)->toBe($this->main->id)
        ->and($resolver->forConversation($person)->id)->toBe($this->main->id);

    app(CoverSharedAccount::class)->stop($this->main->fresh());
    $this->post(route('settings.claude-accounts.stand-in.store', $this->main))->assertRedirect();
    expect($this->main->fresh()->covered_by_account_id)->toBe($own->id);
});

it('moves only the observations that wait to an own fallback account', function (): void {
    $own = ownFallbackAccount();
    $waiting = function (string $source): Thread {
        $thread = ($this->blocked)();
        YakTask::factory()->create(['thread_id' => $thread->id, 'source' => $source]);

        return $thread;
    };
    [$observation, $fromChannel] = [$waiting('sentry'), $waiting('slack')];
    $this->mock(QueuedMessageRunner::class)->shouldReceive('startNext')->once();

    ($this->continueWork)();

    expect($observation->fresh()->claude_account_id)->toBe($own->id)
        ->and($fromChannel->fresh()->claude_account_id)->toBe($this->main->id);
});

it('shows other people whose account the fallback is and whether it can take work, never its name, usage or secret', function (): void {
    Mail::fake();
    $own = ownFallbackAccount();
    $own->update(['status' => 'expired']);
    ClaudeAccountUsageSample::factory()->create(['claude_account_id' => $own->id, 'utilisation' => 0.42]);
    $other = User::factory()->admin()->create();
    $seenBy = fn (User $user): array => collect(ClaudeAccountRoutesData::for($user)['accounts'])->firstWhere('id', $own->id);
    $ran = ($this->blocked)();

    expect($seenBy($other))->toMatchArray(['name' => "Jane's account", 'usable' => false, 'weekly' => null, 'isMine' => false])
        ->and($seenBy($this->admin)['name'])->toBe('Work')
        ->and($seenBy($this->admin)['weekly']['percent'])->toBe(42)
        ->and(json_encode(ClaudeAccountRoutesData::for($this->admin)))->not->toContain($own->secret)
        ->and(json_encode(UsageLimitsData::for($other, app(UsageHistory::class))))->not->toContain('Work');

    $own->update(['status' => 'active']);
    expect(json_encode(ThreadNoticeData::for($ran, $other)))->not->toContain('Work')
        ->and(array_column(ThreadNoticeData::for($ran, $this->admin)['accountSwitch']['options'], 'name'))->toContain('Work');

    app()->call([new WarnWeeklyUsageJob($this->main->id, $this->resetsAt->getTimestamp()), 'handle']);
    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => str_contains(html_entity_decode($mail->render(), ENT_QUOTES), 'moves to "Jane\'s account"'));
});

it('stops using an own fallback account once its owner is no admin any more', function (): void {
    $own = ownFallbackAccount();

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
