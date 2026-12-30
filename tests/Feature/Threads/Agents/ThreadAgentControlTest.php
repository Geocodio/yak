<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\MessageDelivery;
use App\Enums\RunnerState;
use App\Enums\ThreadAgentStatus;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadAgents;
use App\Services\Threads\ThreadMessageSender;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->owner->id, 'runner_state' => RunnerState::Idle]);
    $this->parent = ThreadAgent::factory()->create(['thread_id' => $this->thread->id, 'task_id' => 'aparent', 'description' => 'Research agent']);
});

/** @return list<string> the task ids the runner of the thread was asked to stop */
function stoppedAgentIds(Thread $thread): array
{
    return array_column(array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'stop_agent'), 'taskId');
}

it('stops an agent with every running agent below it, or all of them', function () {
    $child = ThreadAgent::factory()->childOf($this->parent)->create(['task_id' => 'achild']);
    ThreadAgent::factory()->childOf($child)->create(['task_id' => 'agrandchild']);
    $sibling = ThreadAgent::factory()->create(['thread_id' => $this->thread->id, 'task_id' => 'asibling']);
    $finished = ThreadAgent::factory()->finished()->childOf($this->parent)->create(['task_id' => 'adone']);

    $this->actingAs($this->owner)->post(route('threads.agents.stop', [$this->thread, 'aparent']))->assertRedirect()->assertSessionHas('success');

    expect(stoppedAgentIds($this->thread))->toBe(['aparent', 'achild', 'agrandchild'])
        ->and($this->parent->refresh()->stop_requested_at)->not->toBeNull()
        ->and($this->parent->status)->toBe(ThreadAgentStatus::Running)
        ->and($sibling->refresh()->stop_requested_at)->toBeNull()
        ->and($finished->refresh()->stop_requested_at)->toBeNull();

    $this->post(route('threads.agents.stop', [$this->thread, 'asibling']))->assertRedirect();
    expect(array_slice(stoppedAgentIds($this->thread), 3))->toBe(['asibling']);

    $this->post(route('threads.agents.stop-all', $this->thread))->assertRedirect()->assertSessionHas('success');
    expect(array_slice(stoppedAgentIds($this->thread), 4))->toBe(['aparent', 'achild', 'agrandchild', 'asibling']);
});

it('tells the person when there is nothing to stop', function () {
    $this->parent->update(['status' => ThreadAgentStatus::Completed, 'finished_at' => now()]);

    $this->actingAs($this->owner)->post(route('threads.agents.stop-all', $this->thread))->assertSessionHas('error');
    $this->post(route('threads.agents.stop', [$this->thread, 'aparent']))->assertSessionHas('error');

    expect(stoppedAgentIds($this->thread))->toBe([]);
});

it('fails the agents instead of asking a runner that is gone', function () {
    $second = ThreadAgent::factory()->create(['thread_id' => $this->thread->id]);
    $this->thread->forceFill(['runner_state' => RunnerState::None])->save();

    $this->actingAs($this->owner)->post(route('threads.agents.stop-all', $this->thread))->assertRedirect();

    expect(stoppedAgentIds($this->thread))->toBe([])
        ->and(ThreadAgent::query()->running()->count())->toBe(0)
        ->and($second->refresh()->summary)->toBe(ThreadAgents::RUNNER_LOST)
        ->and(ThreadEvent::query()->where('thread_id', $this->thread->id)->where('type', 'agent.finished')->count())->toBe(2);
});

it('answers an agent of another thread as missing', function () {
    $other = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->owner->id, 'runner_state' => RunnerState::Idle]);
    $this->actingAs($this->owner);

    $this->post(route('threads.agents.stop', [$other, 'aparent']))->assertNotFound();
    $this->post(route('threads.agents.messages.store', [$other, 'aparent']), ['message' => 'hi'])->assertNotFound();
    $this->getJson(route('threads.agents.log', [$other, 'aparent']))->assertNotFound();
    $this->getJson(route('threads.agents.log', [$this->thread, 'nope']))->assertNotFound();

    expect(stoppedAgentIds($other))->toBe([])->and(stoppedAgentIds($this->thread))->toBe([]);
});

it('keeps the agents of a private thread closed to a person it is not shared with', function () {
    $this->mock(ThreadMessageSender::class)->shouldNotReceive('send');
    $this->actingAs(User::factory()->create());

    $this->post(route('threads.agents.stop', [$this->thread, 'aparent']))->assertNotFound();
    $this->post(route('threads.agents.stop-all', $this->thread))->assertNotFound();
    $this->postJson(route('threads.agents.messages.store', [$this->thread, 'aparent']), ['message' => 'hi'])->assertNotFound();
    $this->getJson(route('threads.agents.log', [$this->thread, 'aparent']))->assertNotFound();

    expect(stoppedAgentIds($this->thread))->toBe([])->and($this->parent->messages()->count())->toBe(0);
});

it('opens the agents of a private thread to a person it is shared with', function () {
    $viewer = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $viewer->id]);
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturn(new ThreadMessageResult('steered', 'u-1', null));
    $this->actingAs($viewer);

    $this->getJson(route('threads.agents.log', [$this->thread, 'aparent']))->assertOk();
    $this->postJson(route('threads.agents.messages.store', [$this->thread, 'aparent']), ['message' => 'hi'])->assertOk();
    $this->post(route('threads.agents.stop', [$this->thread, 'aparent']))->assertSessionHas('success');
    $this->post(route('threads.agents.stop-all', $this->thread))->assertSessionHas('success');

    expect(stoppedAgentIds($this->thread))->toBe(['aparent', 'aparent']);
});

it('records an agent message and hands Claude the steering text', function () {
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()
        ->withArgs(fn (Thread $thread, User $user, ThreadMessageInput $input): bool => $thread->is($this->thread) && $user->is($this->owner) && $input->delivery === MessageDelivery::Steer && $input->text === 'Pass this to the subagent Research agent (aparent): Also check the config.')
        ->andReturn(new ThreadMessageResult('steered', 'u-1', null));

    $this->actingAs($this->owner)->postJson(route('threads.agents.messages.store', [$this->thread, 'aparent']), ['message' => 'Also check the config.'])
        ->assertOk()->assertJsonPath('text', 'Also check the config.')->assertJsonPath('forwardedAt', null);

    $message = $this->parent->messages()->sole();
    expect($message->user_id)->toBe($this->owner->id)->and($message->forwarded_at)->toBeNull();
});

it('drops the recorded message when Claude cannot be handed it', function () {
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This thread is closed.'));

    $this->actingAs($this->owner)->postJson(route('threads.agents.messages.store', [$this->thread, 'aparent']), ['message' => 'Also check the config.'])
        ->assertStatus(422)->assertJsonPath('message', 'This thread is closed.');

    expect($this->parent->messages()->count())->toBe(0);
});

it('refuses a message for an agent that has finished and an empty message', function () {
    $done = ThreadAgent::factory()->finished()->create(['thread_id' => $this->thread->id, 'task_id' => 'adone']);
    $this->mock(ThreadMessageSender::class)->shouldNotReceive('send');

    $this->actingAs($this->owner)->postJson(route('threads.agents.messages.store', [$this->thread, 'adone']), ['message' => 'late'])->assertStatus(422);
    $this->postJson(route('threads.agents.messages.store', [$this->thread, 'aparent']), ['message' => ''])->assertStatus(422)->assertJsonValidationErrors('message');

    expect($done->messages()->count() + $this->parent->messages()->count())->toBe(0);
});
