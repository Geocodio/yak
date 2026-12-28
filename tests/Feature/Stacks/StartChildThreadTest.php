<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Http\Resources\StackData;
use App\Jobs\StartChildThreadJob;
use App\Jobs\Threads\RestoreThreadPreviewJob;
use App\Models\ClaudeAccount;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\ChildSpawner;
use App\Services\Stacks\StackListing;
use App\Services\Stacks\SubThreadState;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSessionFileSync;

beforeEach(function () {
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->sandbox = app(SandboxManager::class);
    $account = ClaudeAccount::factory()->create();
    $this->parent = Thread::factory()->create([
        'title' => 'Ship the widget',
        'branch' => 'yak/parent',
        'sandbox_container' => 'yak-thread-parent',
        'sandbox_state' => ThreadSandboxState::Running,
        'claude_account_id' => $account->id,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $this->parent->id, 'repo' => $this->parent->repo]);
});

function spawnedChild(Thread $parent, ThreadKind $kind): Thread
{
    return app(ChildSpawner::class)->spawn($parent, 'helper', 'Find every caller of the widget.', $kind, null);
}

it('starts a turn with the wrapped brief', function () {
    $child = spawnedChild($this->parent, ThreadKind::Implement);

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    $run = TaskRun::query()->where('thread_id', $child->id)->sole();
    $commands = app(BrokerStreams::class)->commands("threads:{$child->id}");

    expect($run->prompt)->toContain('sub-thread named "helper"')
        ->toContain('Ship the widget')
        ->toContain('cannot approve anything on a person')
        ->toContain('Find every caller of the widget.')
        ->and($run->turn_state)->toBe(TurnState::Running)
        ->and(array_column($commands, 'type'))->toBe(['start_runner', 'turn'])
        ->and($commands[0]['cwd'])->toBe('/workspace')
        ->and($child->fresh()->append_system_prompt)->not->toBeEmpty();
});

it('start of a research child uses the research runner', function () {
    $this->sandbox->queueExecResult(Process::result());
    $this->sandbox->queueExecResult(Process::result());
    $child = spawnedChild($this->parent, ThreadKind::Research);

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    $commands = app(BrokerStreams::class)->commands("threads:{$child->id}");
    $child->refresh();

    expect($child->sharesParentSandbox())->toBeTrue()
        ->and($commands[0]['cwd'])->toBe('/home/yak/research/helper')
        ->and($commands[0]['container'])->toBe('yak-thread-parent')
        ->and(array_column($commands, 'type'))->toBe(['start_runner', 'turn']);
});

it('starts a child once however many times the job runs', function () {
    $child = spawnedChild($this->parent, ThreadKind::General);
    $job = new StartChildThreadJob($child->id);

    $job->handle(app(ChildSpawner::class));
    $job->handle(app(ChildSpawner::class));

    expect(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(1);
});

it('does not start a child in a stopped stack', function () {
    $child = spawnedChild($this->parent, ThreadKind::General);
    $this->parent->update(['stack_stopped_at' => now()]);

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    expect(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(0);
});

it('drives the first turn of an HTTP spawn as the acting user', function () {
    $actor = User::factory()->create();
    $child = app(ChildSpawner::class)->spawn($this->parent, 'helper', 'Find callers.', ThreadKind::Implement, null, null, actor: $actor);

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    expect(TaskRun::query()->where('thread_id', $child->id)->sole()->driver_user_id)->toBe($actor->id);
});

it('leaves a child alone while another worker holds its start claim', function () {
    $child = spawnedChild($this->parent, ThreadKind::Implement);
    $claim = Cache::lock("child-start:{$child->id}", 60);
    $claim->get();

    app(ChildSpawner::class)->start($child);

    expect(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(0);

    $claim->release();
    app(ChildSpawner::class)->start($child->fresh());

    expect(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(1);
});

it('clears the start claim when the job finishes, also when the child got no place and stays queued', function () {
    $child = spawnedChild($this->parent, ThreadKind::Implement);
    $child->forceFill(['start_requested_at' => now()])->save();

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    expect($child->fresh()->start_requested_at)->toBeNull();

    $queued = spawnedChild($this->parent, ThreadKind::Implement);
    $since = now()->subHour()->startOfSecond();
    $queued->forceFill(['start_requested_at' => now(), 'queued_for_slot_at' => $since])->save();
    $this->parent->update(['child_awake_limit' => 1]);
    $job = Mockery::mock(StartChildThreadJob::class, [$queued->id])->makePartial();
    $job->shouldNotReceive('release');
    $job->handle(app(ChildSpawner::class));

    expect($queued->fresh()->start_requested_at)->toBeNull()
        ->and($queued->fresh()->queued_for_slot_at->equalTo($since))->toBeTrue()
        ->and(TaskRun::query()->where('thread_id', $queued->id)->exists())->toBeFalse();
});

it('clears the start claim when the job fails for good', function () {
    $child = spawnedChild($this->parent, ThreadKind::Implement);
    $child->forceFill(['start_requested_at' => now()])->save();

    (new StartChildThreadJob($child->id))->failed(new RuntimeException('gone'));

    expect($child->fresh()->start_requested_at)->toBeNull();
});

it('shows a child whose start failed for good as failed, with the reason', function () {
    $child = spawnedChild($this->parent, ThreadKind::Research);

    (new StartChildThreadJob($child->id))->failed(new RuntimeException('mkdir failed: Permission denied'));

    expect(StackListing::state($child->fresh()))->toBe('failed')
        ->and(StackThreadMessage::query()->where('from_thread_id', $child->id)->value('text'))->toContain('could not start')->toContain('Permission denied');
});

it('says that a sub-thread could not start, lets a person start it again, and says so everywhere', function () {
    $owner = User::factory()->create();
    $this->parent->update(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    $child = spawnedChild($this->parent, ThreadKind::Implement);
    $child->forceFill(['owner_user_id' => $owner->id, 'queued_for_slot_at' => now()])->save();
    $stackChild = fn (): array => collect(StackData::for($this->parent, $owner)['children'])->firstWhere('id', $child->public_id);
    $board = fn (): array => SubThreadState::for(Thread::query()->whereKey($child->id)->get(), $owner)[$child->id];
    $mainRow = fn (): array => collect([...($list = ThreadList::for($owner))['needsYou'], ...$list['threads']])->firstWhere('id', $this->parent->public_id);

    expect($stackChild()['startFailedAt'])->toBeNull();

    (new StartChildThreadJob($child->id))->failed(new RuntimeException('git checkout failed (exit 1)'));

    expect($child->fresh())->queued_for_slot_at->toBeNull()->blocked_reason->toBe(ThreadBlockReason::RestoreFailed)
        ->and($stackChild())->state->toBe('failed')->startFailedAt->not->toBeNull()
        ->and($board())->toMatchArray(['state' => 'failed', 'text' => 'Could not start'])
        ->and($mainRow()['needsYouLabel'])->toBe('Could not start: Helper');

    Queue::fake();
    $this->actingAs($owner)->post(route('threads.restore.retry', $child))->assertSessionHasNoErrors();

    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $child->id);
    expect($stackChild())->state->toBe('starting')->startFailedAt->toBeNull()
        ->and($board())->toMatchArray(['state' => 'starting', 'text' => 'Starting'])
        ->and($mainRow()['needsYouLabel'])->toBeNull();

    (new StartChildThreadJob($child->id))->handle(app(ChildSpawner::class));

    expect(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(1);
});

it('starts a sub-thread again whose failed start left no block', function () {
    $owner = User::factory()->create();
    $this->parent->update(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    $child = spawnedChild($this->parent, ThreadKind::Implement);
    $child->forceFill(['owner_user_id' => $owner->id])->save();
    app(ChildOutcomeRecorder::class)->recordStartFailed($child, 'Instance already exists');
    Queue::fake();

    $this->actingAs($owner)->post(route('threads.restore.retry', $child))->assertSessionHasNoErrors();

    Queue::assertPushed(StartChildThreadJob::class);
});

it('starts a sub-thread whose first start failed from the preview card, instead of only building its sandbox', function () {
    $owner = User::factory()->create();
    $this->parent->update(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    $child = spawnedChild($this->parent, ThreadKind::Implement);
    $child->forceFill(['owner_user_id' => $owner->id, 'queued_for_slot_at' => now()])->save();
    (new StartChildThreadJob($child->id))->failed(new RuntimeException('git checkout failed (exit 1)'));
    Queue::fake();
    $status = fn () => $this->actingAs($owner)->getJson(route('threads.preview.status', $child));

    $status()->assertJsonPath('state', 'create_failed');
    $this->actingAs($owner)->postJson(route('threads.preview.restore', $child))->assertStatus(202);

    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $child->id);
    Queue::assertNotPushed(RestoreThreadPreviewJob::class);
    $status()->assertJsonPath('state', 'not_created');
});

it('tells the person that the sub-thread could not start, not that it could not be restored', function () {
    $push = $this->mock(ThreadPush::class);
    $push->shouldReceive('send')->once()->withArgs(fn (PushEvent $event, Thread $thread, array $people, string $body): bool => $body === 'The sub-thread could not start. Open it to try again.');
    $push->shouldReceive('send')->andReturnNull();

    spawnedChild($this->parent, ThreadKind::Implement)->update(['blocked_reason' => ThreadBlockReason::RestoreFailed]);
});

it('offers no new start for a sub-thread that another reason holds, or that had a turn', function (ThreadBlockReason $reason, bool $hasRun) {
    $child = spawnedChild($this->parent, ThreadKind::Implement);
    $child->forceFill(['blocked_reason' => $reason, 'blocked_at' => now()])->save();
    $hasRun && TaskRun::factory()->create(['thread_id' => $child->id]);

    expect(SubThreadState::failedStarts(collect([$child]), StackListing::states(collect([$child]))))->toBe([]);
})->with([
    'the repository became public' => [ThreadBlockReason::RepositoryBecamePublic, false],
    'its restore failed after a turn' => [ThreadBlockReason::RestoreFailed, true],
]);
