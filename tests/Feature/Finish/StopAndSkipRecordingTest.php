<?php

use App\DataTransferObjects\SandboxWake;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\RepositoryRole;
use App\Enums\RunnerState;
use App\Enums\TaskStatus;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Http\Resources\ThreadWalkthroughData;
use App\Jobs\AfterTurn\FinishStoppedRecordingJob;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestBodyUpdater;
use App\Services\Stacks\StopStack;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use App\Services\Threads\UnpushedCommits;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->fakes = fakeTurnCollaborators();
    $this->fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt')->byDefault();
    [$this->thread, $this->task] = threadWithTask();
    $this->thread->update(['branch' => 'yak/work']);
    ThreadRepository::factory()->withPullRequest(5)->create(['thread_id' => $this->thread->id, 'repo' => $this->thread->repo, 'role' => RepositoryRole::Primary]);
    $this->person = User::factory()->create();
    $this->walkthrough = app(WalkthroughTurn::class);
    $this->walkthrough->request($this->thread);
    $this->walkthrough->startAfterPullRequest($this->thread->refresh());
    $this->recording = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $this->recording->update(['turn_state' => TurnState::Running, 'agent_started_at' => now()]);
    $this->thread->refresh()->update(['runner_state' => RunnerState::Busy, 'steps' => [['title' => 'The note shows on hover', 'state' => 'active'], ['title' => 'Film the walkthrough', 'state' => 'pending']]]);
    $this->updater = Mockery::mock(PullRequestBodyUpdater::class);
    app()->instance(PullRequestBodyUpdater::class, $this->updater);
});

function skipFilming(): TestResponse
{
    return test()->actingAs(test()->person)->post(route('threads.walkthrough.skip-filming', test()->thread));
}

it('does not start a recording again that a person stopped', function () {
    $this->actingAs($this->person)->post(route('threads.stop', $this->thread))->assertRedirect();

    expect($this->recording->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($this->thread->refresh()->walkthrough_requested_at)->toBeNull();
    Queue::assertPushed(FinishStoppedRecordingJob::class, fn (FinishStoppedRecordingJob $job): bool => $job->taskRunId === $this->recording->id);

    $this->walkthrough->startAfterPullRequest($this->thread);

    expect(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe(1);
});

it('keeps a recording due that only gives way to a message', function () {
    app(ThreadMessageSender::class)->send($this->thread->refresh(), $this->person, new ThreadMessageInput('Rename the button', null, null, null, MessageDelivery::Steer, null));

    expect($this->recording->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($this->thread->refresh()->walkthrough_requested_at)->not->toBeNull();
    Queue::assertNotPushed(FinishStoppedRecordingJob::class);
});

it('takes the promised video back and pushes the committed fixes after a stop', function () {
    $this->actingAs($this->person)->post(route('threads.stop', $this->thread));
    $this->updater->shouldReceive('setWalkthroughUnavailable')->once();
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn')->once()->withArgs(fn (Thread $thread, bool $commitsLooseFiles = true): bool => ! $commitsLooseFiles);

    app()->call([new FinishStoppedRecordingJob($this->recording->id), 'handle']);
});

it('queues the push after the artifacts were copied out of the sandbox, whoever stopped the recording', function (Closure $stop) {
    $wasPushed = null;
    $this->mock(ThreadArtifacts::class)->shouldReceive('collect')->once()->andReturnUsing(function () use (&$wasPushed): void {
        $wasPushed = Queue::pushed(FinishStoppedRecordingJob::class)->isNotEmpty();
    });

    $stop->call($this);

    expect($wasPushed)->toBeFalse();
    Queue::assertPushed(FinishStoppedRecordingJob::class, 1);
})->with([
    'a person' => [fn () => app(ThreadTurns::class)->stop($this->thread, $this->person)],
    'a channel' => [fn () => app(ThreadTurns::class)->stop($this->thread, pausesQueue: false)],
    'the whole stack' => [fn () => app(StopStack::class)->stop($this->thread)],
]);

it('leaves a recording alone that a newer turn asked for before the job ran', function () {
    app(ThreadTurns::class)->stop($this->thread, $this->person);
    $this->walkthrough->request($this->thread);
    $this->updater->shouldNotReceive('setWalkthroughUnavailable');
    $this->mock(UnpushedCommits::class)->shouldReceive('pushAfterTurn')->once();

    app()->call([new FinishStoppedRecordingJob($this->recording->id), 'handle']);

    expect($this->thread->refresh()->walkthrough_requested_at)->not->toBeNull();
});

it('leaves the push to a newer turn that works in the thread', function () {
    app(ThreadTurns::class)->stop($this->thread, $this->person);
    TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);
    $this->updater->shouldReceive('setWalkthroughUnavailable');
    $this->mock(UnpushedCommits::class)->shouldNotReceive('pushAfterTurn');

    app()->call([new FinishStoppedRecordingJob($this->recording->id), 'handle']);
});

it('tries the push again later while the sandbox is not awake', function () {
    app(ThreadTurns::class)->stop($this->thread, $this->person);
    $this->updater->shouldReceive('setWalkthroughUnavailable');
    $this->fakes['sandbox']->shouldReceive('ensureAwake')->andReturn(SandboxWake::waitingForSlot());
    $this->mock(UnpushedCommits::class)->shouldNotReceive('pushAfterTurn');
    $job = (new FinishStoppedRecordingJob($this->recording->id))->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $job->assertReleased(30);
});

it('queues no push for a thread that goes away', function () {
    $this->fakes['commands']->shouldReceive('kill');

    app(ThreadTurns::class)->endForRemoval($this->thread);

    expect($this->recording->refresh()->turn_state)->toBe(TurnState::Interrupted);
    Queue::assertNotPushed(FinishStoppedRecordingJob::class);
});

it('keeps a recording due that was lost with its worker', function () {
    $this->task->update(['status' => TaskStatus::Running]);
    YakTask::query()->whereKey($this->task->id)->toBase()->update(['updated_at' => now()->subMinutes(30)]);

    $this->artisan('yak:reap-orphaned-tasks', ['--minutes' => 15])->assertSuccessful();

    expect($this->recording->refresh()->turn_state)->toBe(TurnState::Interrupted)
        ->and($this->thread->refresh()->walkthrough_requested_at)->not->toBeNull();
    Queue::assertNotPushed(FinishStoppedRecordingJob::class);
});

it('pushes nothing that the end of the turn would not push', function (Closure $change) {
    $this->actingAs($this->person)->post(route('threads.stop', $this->thread));
    $change->call($this);
    $this->updater->shouldReceive('setWalkthroughUnavailable');
    $this->mock(UnpushedCommits::class)->shouldNotReceive('pushAfterTurn');

    app()->call([new FinishStoppedRecordingJob($this->recording->id), 'handle']);
})->with([
    'Claude never started' => [fn () => $this->recording->refresh()->update(['agent_started_at' => null])],
    'work that only answers' => [fn () => $this->task->update(['answer_only' => true])],
    'a pull request of somebody else' => [fn () => $this->task->update(['targets_external_pr' => true])],
    'a task that moved away' => [fn () => $this->task->update(['thread_id' => Thread::factory()->create()->id])],
]);

it('tells the running recording to skip the filming and shows it on the page', function () {
    $this->fakes['commands']->shouldReceive('steer')->once()->withArgs(fn ($thread, string $uuid, string $text): bool => str_contains($text, 'SKIP THE FILMING') && str_contains($text, '.yak-artifacts/screenshots/<id>.png'));

    expect(ThreadWalkthroughData::for($this->thread))->toMatchArray(['canSkipFilming' => true, 'isFilmingSkipped' => false]);

    skipFilming()->assertSessionHas('success');
    // A second click changes nothing.
    skipFilming()->assertSessionHas('success');

    expect(ThreadWalkthroughData::for($this->thread->refresh()))->toMatchArray(['isRecording' => true, 'canSkipFilming' => false, 'isFilmingSkipped' => true, 'recordingSteps' => [['title' => 'The note shows on hover', 'state' => 'active'], ['title' => 'Take the screenshots', 'state' => 'pending']]])
        ->and(collect(ThreadMessagesData::for($this->thread))->pluck('text')->implode(' '))->not->toContain('SKIP THE FILMING');
});

it('does not carry an unread skip into the next turn', function (Closure $end) {
    $this->fakes['commands']->shouldReceive('steer')->once();
    skipFilming()->assertSessionHas('success');

    $end->call($this);

    expect(PendingSteeringMessage::query()->where('intent', WalkthroughTurn::SKIP_INTENT)->count())->toBe(0)
        ->and(PendingSteeringMessage::yakNotesFor($this->task)->count())->toBe(0);
})->with([
    'stopped' => [fn () => app(ThreadTurns::class)->stop($this->thread, $this->person)],
    'gave way' => [fn () => $this->walkthrough->giveWay($this->thread)],
]);

it('hands the skip to a recording that still waits for its sandbox, also when it starts a new runner', function () {
    $this->recording->update(['turn_state' => TurnState::WaitingForSandbox]);
    $this->thread->update(['runner_state' => RunnerState::None]);

    skipFilming()->assertSessionHas('success');

    expect($this->thread->refresh()->walkthrough_filming_skipped_at)->not->toBeNull()
        ->and(PendingSteeringMessage::query()->count())->toBe(0);

    $this->fakes['commands']->shouldReceive('startRunner')->once();
    $this->fakes['commands']->shouldReceive('turn')->once()->withArgs(fn ($thread, string $uuid, string $text): bool => str_contains($text, 'PHASE B') && str_contains($text, 'SKIP THE FILMING'));

    app(ThreadTurns::class)->dispatchTurn($this->thread, $this->recording);
});

it('refuses to skip once filming has started or the recording has ended', function (Closure $change, string $sentence) {
    $change->call($this);

    skipFilming()->assertSessionHas('error', $sentence);

    expect($this->thread->refresh()->walkthrough_filming_skipped_at)->toBeNull();
})->with([
    'filming' => [fn () => $this->thread->update(['steps' => [['title' => 'Film the walkthrough', 'state' => 'active']]]), 'Filming has already started. Use Stop to end it.'],
    'filming under another name' => [fn () => $this->thread->update(['steps' => [['title' => 'The note shows', 'state' => 'done'], ['title' => 'Record the video', 'state' => 'active']]]), 'Filming has already started. Use Stop to end it.'],
    'ended' => [fn () => $this->recording->update(['turn_state' => TurnState::Completed]), 'The recording has already ended.'],
]);

it('takes the choice back when the running recording could not be told', function () {
    $this->thread->update(['runner_state' => RunnerState::None]);

    skipFilming()->assertSessionHas('error', 'Yak could not take that in right now. Try again, or use Stop.');

    expect($this->thread->refresh()->walkthrough_filming_skipped_at)->toBeNull()
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('remembers the skip when the recording starts again after a message, and not for a new recording', function () {
    $this->thread->update(['walkthrough_filming_skipped_at' => now(), 'lock_holder' => ThreadLockHolder::None]);
    $this->recording->update(['turn_state' => TurnState::Interrupted]);

    $this->walkthrough->startAfterPullRequest($this->thread->refresh());
    $second = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();

    expect($second->prompt)->toContain('SKIP THE FILMING');

    $second->update(['turn_state' => TurnState::Completed]);
    $this->thread->refresh()->update(['lock_holder' => ThreadLockHolder::None]);
    app(ThreadMessageSender::class)->send($this->thread->refresh(), $this->person, new ThreadMessageInput('Record a walkthrough', null, 'record_walkthrough', null, MessageDelivery::Steer, null));

    expect(TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first()->prompt)->not->toContain('SKIP THE FILMING')
        ->and($this->thread->refresh()->walkthrough_filming_skipped_at)->toBeNull();
});

it('promises no video in the pull request after a person\'s recording without one', function () {
    ThreadTurnMessage::query()->where('task_run_id', $this->recording->id)->update(['source' => 'thread', 'author_user_id' => $this->person->id]);
    $this->thread->update(['walkthrough_filming_skipped_at' => now()]);
    $this->recording->update(['turn_state' => TurnState::Completed]);
    $this->updater->shouldReceive('setWalkthroughUnavailable')->once();

    $this->walkthrough->afterTurn($this->thread->refresh(), $this->recording);
});

it('keeps a recording that a person started their own after they skip the filming', function () {
    ThreadTurnMessage::query()->where('task_run_id', $this->recording->id)->update(['source' => 'thread', 'author_user_id' => $this->person->id]);
    $this->fakes['commands']->shouldReceive('steer')->once();

    skipFilming()->assertSessionHas('success');

    expect(ThreadTurnMessage::query()->where('intent', WalkthroughTurn::SKIP_INTENT)->count())->toBe(1)
        ->and(TurnOrigin::for($this->thread)->isPerson())->toBeTrue();
});
