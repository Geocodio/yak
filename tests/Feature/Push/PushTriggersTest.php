<?php

use App\Enums\ClaudeAccountStatus;
use App\Enums\HeldEventKind;
use App\Enums\ThreadBlockReason;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Mail\AccountProblemMail;
use App\Models\ClaudeAccount;
use App\Models\PushDevice;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\AccountProblemPush;
use App\Services\Push\PullRequestPush;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPushNotification;
use App\Services\Teleport\HeldEvents;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

/** A person with a browser that can be pushed. */
function pushablePerson(array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    PushDevice::factory()->forUser($user)->create();

    return $user;
}

/**
 * Every push sent, as "user id: tag".
 *
 * @return list<string>
 */
function sentPushes(): array
{
    return User::query()->orderBy('id')->get()
        ->flatMap(fn (User $user) => Notification::sent($user, ThreadPushNotification::class)
            ->map(fn (ThreadPushNotification $push): string => "{$user->id}: {$push->payload['tag']}"))
        ->values()->all();
}

function blockFor(Thread $thread, ThreadBlockReason $reason): void
{
    $thread->update(['blocked_reason' => $reason, 'blocked_at' => now()]);
}

beforeEach(function () {
    Notification::fake();
    Mail::fake();
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true])]);
    $this->owner = pushablePerson(['slack_user_id' => 'UOWNER']);
    $this->other = pushablePerson(['slack_user_id' => 'UOTHER']);
});

it('pushes an account problem to the owner whatever their switches say, and nobody for a system account', function () {
    $this->owner->setPushPreferences(['needs_you' => false, 'turn_finished' => false, 'stack_usage' => false, 'pull_request' => false]);
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->owner->id]);

    app(AccountProblemPush::class)->send(ClaudeAccount::factory()->system()->create(), 'Needs sign-in');
    app(AccountProblemPush::class)->send($account, 'Needs sign-in');

    expect(sentPushes())->toBe(["{$this->owner->id}: account-{$account->id}"]);
});

it('pushes once when an account turns invalid, and again after it recovered', function () {
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $this->owner->id]);

    $account->markInvalid('bad token');
    $account->markInvalid('bad token');
    expect(sentPushes())->toHaveCount(1);

    $account->forceFill(['status' => ClaudeAccountStatus::Active])->save();
    $account->markInvalid('bad token');
    expect(sentPushes())->toHaveCount(2);
});

it('pushes the owner once when a thread becomes blocked on a person', function (ThreadBlockReason $reason) {
    $thread = Thread::factory()->create(['owner_user_id' => $this->owner->id]);

    blockFor($thread, $reason);
    $thread->update(['title' => 'Renamed']);

    expect(sentPushes())->toBe(["{$this->owner->id}: thread-{$thread->id}-blocked"]);
})->with([ThreadBlockReason::CredentialExposure, ThreadBlockReason::RestoreFailed, ThreadBlockReason::ServerUnreachable]);

it('stays silent for waiting states', function (ThreadBlockReason $reason) {
    blockFor(Thread::factory()->create(['owner_user_id' => $this->owner->id]), $reason);

    Notification::assertNothingSent();
})->with([ThreadBlockReason::WaitingForAccount, ThreadBlockReason::WaitingForSandbox]);

it('tells the account owner and each driver once however many threads a usage limit blocks', function () {
    $second = pushablePerson(['slack_user_id' => 'USECOND']);
    $account = ClaudeAccount::factory()->for($this->owner, 'owner')->usageLimited(now()->addHour()->toImmutable())->create();
    $threads = [];
    foreach ([$this->other, $this->other, $second] as $driver) {
        $threads[] = $thread = Thread::factory()->create(['owner_user_id' => $this->owner->id, 'claude_account_id' => $account->id]);
        TaskRun::factory()->create(['thread_id' => $thread->id, 'driver_user_id' => $driver->id]);
    }

    blockFor($threads[0], ThreadBlockReason::UsageLimit);
    blockFor($threads[1], ThreadBlockReason::UsageLimit);

    expect(Http::recorded()->map(fn (array $pair): string => $pair[0]['channel'])->all())->toBe(['UOWNER', 'UOTHER'])
        ->and(Notification::sent($this->owner, ThreadPushNotification::class)->where('payload.tag', "account-{$account->id}"))->toHaveCount(1);
    Mail::assertSent(AccountProblemMail::class, 2);
    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($this->other->email) && str_contains($mail->sentence, 'resets'));

    blockFor($threads[2], ThreadBlockReason::UsageLimit);

    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($second->email));
});

it('tells the admins when a system account hits its limit', function () {
    config(['claude-accounts.admin_user_ids' => [$this->other->id]]);
    $account = ClaudeAccount::factory()->system()->usageLimited(now()->addHour()->toImmutable())->create();

    blockFor(Thread::factory()->create(['claude_account_id' => $account->id]), ThreadBlockReason::UsageLimit);

    Mail::assertSent(AccountProblemMail::class, fn (AccountProblemMail $mail): bool => $mail->hasTo($this->other->email));
});

it('pushes the owner of a device-owned thread when an event is held', function (bool $private) {
    $factory = Thread::factory()->ownedByDevice();
    $thread = ($private ? $factory->private($this->owner) : $factory)->create(['owner_user_id' => $this->owner->id]);
    config(['claude-accounts.admin_user_ids' => [$this->other->id]]);

    $held = app(HeldEvents::class)->holdIfDeviceOwned(YakTask::factory()->create(['thread_id' => $thread->id]), HeldEventKind::CiFailed, 'CI failed', 'boom');

    expect($held)->toBeTrue()
        ->and(sentPushes())->toHaveCount(1)->each->toStartWith("{$this->owner->id}: held-event-");
})->with(['team' => false, 'private' => true]);

it('pushes the root owner for a child question of a device-owned stack', function (bool $private) {
    $factory = Thread::factory()->ownedByDevice();
    $root = ($private ? $factory->private($this->owner) : $factory)->create(['owner_user_id' => $this->owner->id]);

    expect(app(HeldEvents::class)->holdChildQuestion(Thread::factory()->child($root)->create(), 'Which database?'))->toBeTrue()
        ->and(sentPushes())->toHaveCount(1)->each->toStartWith("{$this->owner->id}: held-event-");
})->with(['team' => false, 'private' => true]);

it('holds and pushes nothing for a thread that Yak owns', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->owner->id]);

    expect(app(HeldEvents::class)->holdIfDeviceOwned(YakTask::factory()->create(['thread_id' => $thread->id]), HeldEventKind::CiFailed, 'CI failed', 'boom'))->toBeFalse();
    Notification::assertNothingSent();
});

it('pushes the owner when a pull request opens or its CI fails', function (string $method, string $kind, bool $private) {
    $factory = $private ? Thread::factory()->private($this->owner) : Thread::factory();
    $task = YakTask::factory()->create(['thread_id' => $factory->create(['owner_user_id' => $this->owner->id])->id]);

    app(PullRequestPush::class)->{$method}($task);

    expect(sentPushes())->toBe(["{$this->owner->id}: task-{$task->id}-{$kind}"]);
})->with([['opened', 'opened', false], ['ciFailed', 'ci-failed', false], ['opened', 'opened', true]]);

it('sends no pull request push without a thread or for a device-owned one', function () {
    $thread = Thread::factory()->ownedByDevice()->create(['owner_user_id' => $this->owner->id]);

    app(PullRequestPush::class)->opened(YakTask::factory()->create(['thread_id' => null]));
    app(PullRequestPush::class)->ciFailed(YakTask::factory()->create(['thread_id' => $thread->id]));

    Notification::assertNothingSent();
});

it('pushes only the driver when their turn ends', function (string $event, TurnState $state, string $needle) {
    [, $run] = endedTurn(state: $state);
    $run->update(['driver_user_id' => $this->other->id]);

    event(new $event($run->fresh()));

    expect(sentPushes())->toBe(["{$this->other->id}: run-{$run->id}"])
        ->and(Notification::sent($this->other, ThreadPushNotification::class)[0]->payload['event'])->toBe($needle);
})->with([
    'completed' => [TurnCompleted::class, TurnState::Completed, 'turn_finished'],
    'failed' => [TurnFailed::class, TurnState::Failed, 'needs_you'],
]);

it('sends no turn push to a viewer, for a guard stop, an interruption or a failure that blocked the thread', function (string $case) {
    [, $run, $thread] = endedTurn();
    $run->update(['driver_user_id' => $this->other->id, 'turn_state' => match ($case) {
        'viewing' => TurnState::Completed,
        'guard stop' => TurnState::StoppedByGuard,
        'interrupted' => TurnState::Interrupted,
        'blocked thread' => TurnState::Failed,
    }]);

    match ($case) {
        'viewing' => $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue(),
        'blocked thread' => $thread->forceFill(['blocked_reason' => 'usage_limit'])->saveQuietly(),
        default => null,
    };

    event($case === 'viewing' ? new TurnCompleted($run->fresh()) : new TurnFailed($run->fresh()));

    Notification::assertNothingSent();
})->with(['viewing', 'guard stop', 'interrupted', 'blocked thread']);
