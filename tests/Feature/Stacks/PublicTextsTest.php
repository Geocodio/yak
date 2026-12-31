<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Enums\QueuePauseReason;
use App\Enums\TeleportState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Exceptions\StackRuleViolation;
use App\Jobs\DeliverPublicTextsJob;
use App\Jobs\StartChildThreadJob;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\PublicTextCheck;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadSecret;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackMessenger;
use App\Services\Tasks\TaskActions;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/PlanHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/MessagesStackHelpers.php';

/** A private main thread that can start sub-threads in the public repository acme/open. */
function stackNewsPublicParent(): Thread
{
    Repository::factory()->public()->create(['slug' => 'acme/open', 'is_active' => true]);

    return planParent(['title' => 'Bluebird rollout']);
}

/** A sub-thread in a public repo that ran once, so a text for it reaches the runner. */
function stackNewsPublicChild(?Thread $parent = null, TurnState $state = TurnState::Failed): Thread
{
    $parent ??= Thread::factory()->create(['claude_account_id' => ClaudeAccount::factory()]);
    $child = stackNewsChild($parent, ['claude_account_id' => $parent->claude_account_id]);
    $child->forceFill(['sandbox_container' => 'yak-thread-' . $child->id])->save();
    stackNewsRun($child, $state, ['finished_at' => now()->subHour()]);

    return stackNewsLimit($child);
}

/** A text that a worker of the previous release left waiting for a person. */
function stackNewsWaiting(Thread $child, PublicTextCheckKind $kind, string $text = 'Use the helper.', array $attributes = []): PublicTextCheck
{
    return PublicTextCheck::factory()->create(['root_thread_id' => $child->root_thread_id, 'from_thread_id' => $child->parent_thread_id, 'to_thread_id' => $child->id, 'kind' => $kind, 'text' => $text, ...$attributes]);
}

/** Counts the turns that the runner starts. */
function stackNewsRunner(): object
{
    $watch = (object) ['turns' => 0];
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('startRunner', 'steer');
    $commands->shouldReceive('turn')->andReturnUsing(fn () => $watch->turns++);

    return $watch;
}

function stackNewsSweep(): void
{
    test()->artisan('yak:deliver-stack-results')->assertSuccessful();
}

it('starts a public sub-thread at once with its brief stored as sent and without naming the private thread', function (): void {
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => [], 'truncated' => false])]);
    $parent = stackNewsPublicParent();
    $person = User::factory()->create();

    $child = app(ChildSpawner::class)->spawn($parent, 'helper', 'Move the flag to the new helper.', ThreadKind::Implement, null, repo: 'acme/open', title: 'Helper', requester: $person);
    app(ChildSpawner::class)->requestStart($child);
    Queue::assertPushed(StartChildThreadJob::class, 1);
    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    $run = TaskRun::query()->where('thread_id', $child->id)->sole();
    expect($child->refresh()->hasPublicRepoLimits())->toBeTrue()
        ->and($child->branch)->toBe('yak/thread-' . $child->id)
        ->and($run->driver_user_id)->toBe($person->id)
        ->and($run->prompt)->toContain("Brief:\nMove the flag to the new helper.", 'You work on one part of a bigger job. Do the work below.')
        ->not->toContain('sub-thread named')
        ->and($run->prompt)->not->toContain('Bluebird')
        ->and(PublicTextCheck::query()->where('to_thread_id', $child->id)->sole())
        ->kind->toBe(PublicTextCheckKind::Brief)
        ->state->toBe(PublicTextCheckState::Sent)
        ->delivered_at->not->toBeNull()
        ->sent_text->toBe("Helper\n\nMove the flag to the new helper.");
});

it('takes no key that Claude can see to a public sub-thread that does not know it', function (): void {
    fakeSettingsBaselineGitHub();
    $parent = stackNewsPublicParent();
    $key = ThreadSecret::factory()->visible()->create(['root_thread_id' => $parent->id, 'value' => 'hunter222!']);
    $spawn = fn (string $repo, string $brief, array $files = []): Thread => app(ChildSpawner::class)->spawn($parent, 'helper', $brief, ThreadKind::Implement, null, repo: $repo, files: $files);

    expect(fn () => $spawn('acme/open', 'Sign in with hunter222!'))->toThrow(StackRuleViolation::class, 'a key that a person shared')
        ->and(fn () => $spawn('acme/open', 'Read the file.', ['hunter222!.md']))->toThrow(StackRuleViolation::class, 'a key that a person shared')
        ->and(Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $parent->id)->exists())->toBeFalse();

    $public = $spawn('acme/open', 'Move the flag.');
    expect(fn () => app(StackMessenger::class)->send($parent, $public, 'The password is hunter222!'))->toThrow(StackRuleViolation::class, 'a key that a person shared');

    // A sub-thread that knows the key hides it and checks its pushes for it, so the brief may name it.
    $private = $spawn('acme/website', 'Sign in with hunter222!');
    expect($private->brief)->toContain('hunter222!')
        ->and(app(ThreadSecrets::class)->bringsUnknownKey('hunter222!', $parent, $private))->toBeFalse();
    $key->update(['is_for_public_repos' => true]);
    expect(app(ThreadSecrets::class)->bringsUnknownKey('hunter222!', $parent, $public))->toBeFalse();
});

it('starts the public part of a plan like the private parts and sends a failed joint test back to it', function (): void {
    $parent = stackNewsPublicParent();
    proposePlan($parent, [planPart('site', ['repo' => 'acme/open']), planPart('api')], ['needs_joint_test' => true]);
    $public = ThreadPlanPart::query()->where('key', 'site')->sole()->childThread;
    $private = ThreadPlanPart::query()->where('key', 'api')->sole()->childThread;

    expect($public->hasPublicRepoLimits())->toBeTrue()
        ->and($public->start_requested_at)->not->toBeNull()
        ->and($private->start_requested_at)->not->toBeNull();
    Queue::assertPushed(StartChildThreadJob::class, 2);

    $sentBack = [];
    $rerun = Mockery::mock(StackActions::class);
    $rerun->shouldReceive('rerun')->twice()->andReturnUsing(function (Thread $thread, $actor, $brief = null, $errorText = null) use (&$sentBack): bool {
        $sentBack[$thread->repo] = $errorText;

        return true;
    });
    app()->instance(StackActions::class, $rerun);
    jointTestTurn($parent);

    $answer = app(YakToolRouter::class)->handle($parent->refresh(), new YakToolCall('c2', 'report_joint_test', ['passed' => false, 'summary' => 'The site and the api disagree.', 'must_change' => ['site', 'api']]));

    expect($answer->isError)->toBeFalse($answer->content)
        ->and($sentBack['acme/open'])->toBe("The test of all parts together failed:\nThe site and the api disagree.");
});

it('keeps the repository and the limits of a public sub-thread whose task is moved before it starts', function (): void {
    $child = stackNewsLimit(stackNewsChild(Thread::factory()->create(), ['repo' => 'acme/open']));
    Repository::factory()->create(['slug' => 'acme/website', 'is_active' => true]);

    app(TaskActions::class)->reroute($child->tasks()->sole(), 'acme/website');

    expect($child->fresh()->repo)->toBe('acme/open')
        ->and($child->fresh()->hasPublicRepoLimits())->toBeTrue();
});

it('sends a text that was left waiting once', function (PublicTextCheckKind $kind, array $attributes): void {
    $watch = stackNewsRunner();
    $child = stackNewsPublicChild();
    $child->rootThread()->forceFill(['name' => 'bluebird'])->save();
    $check = stackNewsWaiting($child, $kind, attributes: $attributes);

    stackNewsSweep();
    stackNewsSweep();

    $prompt = TaskRun::query()->where('thread_id', $child->id)->latest('id')->firstOrFail()->prompt;
    expect($watch->turns)->toBe(1)
        ->and($prompt)->toContain('Use the helper.')
        ->not->toContain('Acme Corp')
        ->and($prompt)->not->toContain('bluebird')
        ->and($check->fresh()->state)->toBe(PublicTextCheckState::Sent)
        ->and($check->fresh()->delivered_at)->not->toBeNull();
})->with([PublicTextCheckKind::Message, PublicTextCheckKind::Rerun])->with([
    'waiting' => [[]],
    'sent by a person, but not delivered' => [fn (): array => ['text' => 'Use the helper of Acme Corp.', 'state' => PublicTextCheckState::Sent, 'sent_text' => 'Use the helper.', 'decided_at' => now()->subMinutes(5)]],
]);

it('leaves a text that a person sent a moment ago to the request that sent it', function (): void {
    Queue::fake();
    $child = stackNewsPublicChild();
    stackNewsWaiting($child, PublicTextCheckKind::Message, attributes: ['state' => PublicTextCheckState::Sent, 'sent_text' => 'Use the helper.', 'decided_at' => now()->subSeconds(59)]);

    stackNewsSweep();
    Queue::assertNotPushed(DeliverPublicTextsJob::class);

    $this->travel(1)->seconds();
    stackNewsSweep();
    Queue::assertPushed(DeliverPublicTextsJob::class, 1);
});

it('starts a sub-thread whose brief was left waiting', function (): void {
    Queue::fake()->except(DeliverPublicTextsJob::class);
    $child = stackNewsLimit(stackNewsChild(Thread::factory()->create()));
    $check = stackNewsWaiting($child, PublicTextCheckKind::Brief, "Title\n\nBrief");

    stackNewsSweep();

    Queue::assertPushed(StartChildThreadJob::class, 1);
    expect($child->fresh()->start_requested_at)->not->toBeNull()
        ->and($check->fresh()->sent_text)->toBe("Title\n\nBrief")
        ->and($check->fresh()->delivered_at)->not->toBeNull();
});

it('gives an answer that was left waiting to the questions of the sub-thread once no step is held there', function (): void {
    stackNewsRunner();
    $child = stackNewsPublicChild(state: TurnState::Completed);
    $child->tasks()->delete();
    $task = YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $child->id]);
    $check = stackNewsWaiting($child, PublicTextCheckKind::Answer, 'Use the bucket of Acme Corp.', [
        'answers' => ['answers' => ['scope' => ['choices' => [], 'other' => 'Use the bucket of Acme Corp.'], 'data' => ['choices' => ['Live'], 'other' => null]], 'note' => null],
        'state' => PublicTextCheckState::Sent, 'sent_text' => 'Use the staging bucket.', 'decided_at' => now()->subMinutes(5),
    ]);
    $hold = StepHold::factory()->create(['thread_id' => $child->id]);

    stackNewsSweep();

    expect($task->refresh()->clarification_rounds[0]['answers'])->toBeNull()
        ->and($check->fresh()->delivered_at)->toBeNull();

    $hold->delete();
    stackNewsSweep();

    $round = $task->refresh()->clarification_rounds[0];
    expect($round['answers']['scope']['other'])->toBe('Use the staging bucket.')
        ->and($round['answers']['data']['choices'])->toBe(['Live'])
        ->and($round['answered_via'])->toBe('agent')
        ->and($check->fresh()->delivered_at)->not->toBeNull();
});

it('leaves a text waiting while the sub-thread is stopped, closed or cannot work', function (string $state): void {
    Exceptions::fake();
    $watch = stackNewsRunner();
    $child = stackNewsPublicChild();
    $check = stackNewsWaiting($child, PublicTextCheckKind::Message);
    $this->travel(2)->minutes();
    $stopped = fn (TurnState $turn) => stackNewsRun($child, $turn, ['finished_at' => now()]);
    match ($state) {
        'stopped stack' => $child->rootThread()->forceFill(['stack_stopped_at' => now()])->save(),
        'stopped turn' => $stopped(TurnState::Interrupted),
        'failed turn' => $stopped(TurnState::Failed),
        'paused queue' => Thread::query()->whereKey($child->id)->update(['queue_paused_reason' => QueuePauseReason::Stopped, 'queue_paused_at' => now()]),
        'closed' => Thread::query()->whereKey($child->id)->update(['status' => ThreadStatus::Closed, 'closed_at' => now()]),
        'on a computer' => Thread::query()->whereKey($child->id)->update(['owner_side' => 'device']),
        'teleport' => Teleport::factory()->create(['thread_id' => $child->id, 'state' => TeleportState::Open]),
    };

    stackNewsSweep();

    expect($watch->turns)->toBe(0)
        ->and($check->fresh()->delivered_at)->toBeNull();
    Exceptions::assertNotReported(ThreadNotOwnedByYak::class);
})->with(['stopped stack', 'stopped turn', 'failed turn', 'paused queue', 'closed', 'on a computer', 'teleport']);

it('keeps a new try, but not a message, away from a blocked sub-thread', function (PublicTextCheckKind $kind, bool $isDelivered): void {
    stackNewsRunner();
    $child = stackNewsPublicChild();
    $check = stackNewsWaiting($child, $kind);
    Thread::query()->whereKey($child->id)->update(['blocked_reason' => ThreadBlockReason::WaitingForSandbox]);

    stackNewsSweep();

    expect($check->fresh()->delivered_at !== null)->toBe($isDelivered);
})->with(['new try' => [PublicTextCheckKind::Rerun, false], 'message' => [PublicTextCheckKind::Message, true]]);

it('keeps a text for the next sweep while it cannot be delivered', function (string $why): void {
    Exceptions::fake();
    $child = stackNewsPublicChild();
    $check = stackNewsWaiting($child, PublicTextCheckKind::Rerun, 'It failed.');
    $deliveredAtDuringDelivery = [];
    $stack = Mockery::mock(StackActions::class);
    $stack->shouldReceive('rerun')->twice()->andReturnUsing(function () use ($why, $check, &$deliveredAtDuringDelivery): bool {
        $deliveredAtDuringDelivery[] = $check->fresh()->delivered_at;

        if (count($deliveredAtDuringDelivery) > 1) {
            return true;
        }

        return $why === 'busy' ? false : throw new RuntimeException('The worker stopped.');
    });
    app()->instance(StackActions::class, $stack);

    stackNewsSweep();
    expect($check->fresh()->delivered_at)->toBeNull();

    $this->travel(2)->minutes();
    stackNewsSweep();

    expect($check->fresh()->delivered_at)->not->toBeNull()
        ->and($deliveredAtDuringDelivery)->toBe([null, null]);
    $why === 'busy' ? Exceptions::assertNothingReported() : Exceptions::assertReported(RuntimeException::class);
})->with(['busy', 'the delivery failed']);

it('runs a new try once when its first start failed after the turn was written', function (): void {
    Exceptions::fake();
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner')->andThrow(new RuntimeException('Redis is away.'));
    $child = stackNewsPublicChild();
    $check = stackNewsWaiting($child, PublicTextCheckKind::Rerun);
    $written = fn (): int => TaskRun::query()->where('thread_id', $child->id)->where('prompt', 'like', '%Use the helper.%')->count()
        + PendingSteeringMessage::query()->where('text', 'like', '%Use the helper.%')->count();

    stackNewsSweep();

    expect($written())->toBe(1)
        ->and($check->fresh()->delivered_at)->toBeNull();

    // The turn that could not start ended.
    TaskRun::query()->where('thread_id', $child->id)->whereNull('finished_at')->update(['turn_state' => TurnState::Failed, 'finished_at' => now()]);
    $this->travel(2)->minutes();
    stackNewsSweep();

    expect($written())->toBe(1)
        ->and($check->fresh()->delivered_at)->not->toBeNull();
});

it('does not send a text that a person left out on the old page while the sweep started', function (): void {
    $watch = stackNewsRunner();
    $child = stackNewsPublicChild();
    $check = stackNewsWaiting($child, PublicTextCheckKind::Message);
    // The ownership check runs between the read and the write of the sweep.
    $this->partialMock(ThreadOwnership::class, fn ($mock) => $mock->shouldReceive('yakMayRunTurns')->andReturnUsing(function () use ($check): bool {
        DB::table($check->getTable())->where('id', $check->id)->update(['state' => PublicTextCheckState::LeftOut->value]);

        return true;
    }));

    stackNewsSweep();

    expect($watch->turns)->toBe(0)
        ->and($check->fresh()->state)->toBe(PublicTextCheckState::LeftOut);
});

it('queues one job for each sub-thread and wakes nothing in the command', function (): void {
    $watch = stackNewsRunner();
    Queue::fake();
    $first = stackNewsPublicChild();
    $second = stackNewsPublicChild();
    stackNewsWaiting($first, PublicTextCheckKind::Message, 'One.');
    stackNewsWaiting($first, PublicTextCheckKind::Message, 'Two.');
    stackNewsWaiting($second, PublicTextCheckKind::Rerun, 'Three.');

    stackNewsSweep();

    expect($watch->turns)->toBe(0)
        ->and(Queue::pushed(DeliverPublicTextsJob::class)->pluck('childThreadId')->sort()->values()->all())->toBe([$first->id, $second->id]);
});
