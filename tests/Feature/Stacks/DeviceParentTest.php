<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\HeldEventKind;
use App\Enums\StackMessageKind;
use App\Enums\ThreadKind;
use App\Enums\TurnState;
use App\Events\StackThresholdReached;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\FinishResearchTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Models\HeldThreadEvent;
use App\Models\StackMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Stacks\StackToolRouter;
use App\Services\Stacks\StackUsageAlerts;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Mail::fake();
    Queue::fake([FinishResearchTurnJob::class, FinishRunYakTurnJob::class]);
    [$this->device, $this->token] = makeDevice();
    $this->parent = Thread::factory()->ownedByDevice($this->device->id)->create();
});

function stackLifeDeviceChild(Thread $parent, string $name, int $failureRetries = 0): Thread
{
    $child = Thread::factory()->child($parent)->create(['name' => $name, 'kind' => ThreadKind::Research, 'failure_retries' => $failureRetries]);
    YakTask::factory()->create(['thread_id' => $child->id]);

    return $child;
}

function stackLifeDeviceRun(Thread $child, TurnState $state = TurnState::Completed, string $result = 'Found it.'): TaskRun
{
    return TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->value('id'), 'turn_state' => $state, 'last_result_event' => ['result' => $result]]);
}

it('keeps the results of sub-threads for a thread on a computer until no sibling runs', function () {
    $scout = stackLifeDeviceChild($this->parent, 'scout');
    $busy = stackLifeDeviceChild($this->parent, 'busy');
    $busyRun = stackLifeDeviceRun($busy, TurnState::Running);

    event(new TurnCompleted(stackLifeDeviceRun($scout)));
    expect(StackMessage::query()->count())->toBe(0);

    $busyRun->update(['turn_state' => TurnState::Completed]);
    event(new TurnCompleted($busyRun));
    event(new TurnFailed(stackLifeDeviceRun(stackLifeDeviceChild($this->parent, 'broken', 2), TurnState::Failed)));
    app(StackResultBatcher::class)->deliverDue(now()->toImmutable()->addHour());

    $kinds = StackMessage::query()->where('thread_id', $this->parent->id)->pluck('kind');
    expect($kinds->filter(fn (StackMessageKind $kind): bool => $kind === StackMessageKind::Result))->toHaveCount(2)
        ->and($kinds->filter(fn (StackMessageKind $kind): bool => $kind === StackMessageKind::Failure))->toHaveCount(1)
        ->and(StackThreadMessage::query()->whereNull('delivered_at')->count())->toBe(0)
        ->and($scout->fresh()->isOpen())->toBeTrue();
});

it('hands the waiting results to the command line once', function () {
    $child = stackLifeDeviceChild($this->parent, 'scout');
    event(new TurnCompleted(stackLifeDeviceRun($child)));
    $url = "/api/cli/v1/threads/{$this->parent->public_id}/stack-messages";

    $first = $this->getJson($url, cliHeaders($this->token))->assertOk();

    expect($first->json('messages'))->toHaveCount(1)
        ->and($first->json('messages.0.kind'))->toBe('result')
        ->and($first->json('messages.0.text'))->toContain('Found it.')
        ->and($first->json('messages.0.from_thread.id'))->toBe($child->id);

    $this->postJson("{$url}/ack", ['through_id' => $first->json('messages.0.id')], cliHeaders($this->token))->assertOk()->assertJsonPath('acked', 1);
    $this->getJson($url, cliHeaders($this->token))->assertOk()->assertJsonPath('messages', []);
});

it('shows the waiting results to no device of another person', function () {
    event(new TurnCompleted(stackLifeDeviceRun(stackLifeDeviceChild($this->parent, 'scout'))));
    $this->parent->forceFill(['visibility' => 'private', 'owner_user_id' => $this->device->user_id])->save();
    [, $token] = makeDevice();

    $this->getJson("/api/cli/v1/threads/{$this->parent->public_id}/stack-messages", cliHeaders($token))->assertNotFound();

    // Another computer of the same person does not hold the thread.
    [, $second] = makeDevice($this->device->user);
    expect($this->getJson("/api/cli/v1/threads/{$this->parent->public_id}/stack-messages", cliHeaders($second))->isSuccessful())->toBeFalse();
});

it('holds a question of a sub-thread for the person, not for the main thread', function () {
    $child = stackLifeDeviceChild($this->parent, 'scout');

    $result = app(StackToolRouter::class)->handle($child, new YakToolCall('call-1', 'send_message', ['to' => 'parent', 'text' => 'Which cache?']));

    $event = HeldThreadEvent::query()->where('thread_id', $this->parent->id)->sole();
    expect($result->isError)->toBeFalse()
        ->and($event->kind)->toBe(HeldEventKind::Other)
        ->and($event->summary)->toBe('Which cache?')
        ->and($event->payload)->toBe(['child_thread_id' => $child->id])
        ->and(StackMessage::query()->count())->toBe(0)
        ->and(StackThreadMessage::query()->count())->toBe(0);
});

it('announces a stack that reached the number of sub-threads', function () {
    Event::fake([StackThresholdReached::class]);
    config(['yak.threads.stack_alert_children' => 1]);
    stackLifeDeviceChild($this->parent, 'scout');

    app(StackUsageAlerts::class)->check($this->parent);

    Event::assertDispatched(StackThresholdReached::class, fn (StackThresholdReached $event): bool => $event->root->id === $this->parent->id && $event->threshold === 'children');
});
