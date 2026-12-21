<?php

use App\Enums\ThreadStatus;
use App\Http\Resources\StepHoldData;
use App\Jobs\Threads\RefreshHoldAnswerersJob;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

function holdStep(Thread $thread, string $id = 'toolu_1'): StepHold
{
    Queue::fake([RefreshHoldAnswerersJob::class]);

    return app(StepHolds::class)->open($thread, null, ['toolUseId' => $id, 'toolName' => 'Bash', 'input' => ['command' => 'npm publish']]) ?? throw new RuntimeException('No hold');
}

beforeEach(function () {
    Http::preventStrayRequests();
    $this->repository = Repository::factory()->create(['slug' => 'acme/storefront']);
    $this->dana = User::factory()->create(['name' => 'Dana Scully', 'github_id' => 701]);
});

it('lets the owner of a workspace thread answer, and nobody who cannot drive it', function () {
    Repository::workspace();
    $thread = Thread::factory()->private($this->dana)->create(['repo' => Repository::WORKSPACE_SLUG]);
    expect(holdStep($thread)->refresh()->answerable_by)->toBe('drivers');

    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, User::factory()->create()))->toBeFalse()
        ->and(HoldAnswerers::names($thread))->toBe(['Dana']);
});

it('lets the owner of a private thread answer when nobody who can see it has write access', function (string $case) {
    $thread = Thread::factory()->private($this->dana)->create(['repo' => $this->repository->slug]);
    $sam = User::factory()->create(['name' => 'Sam Rivera']);
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $sam->id]);

    if ($case === 'read') {
        RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'read');
    } else {
        $this->dana->forceFill(['github_id' => null])->save();
    }

    expect(holdStep($thread)->refresh()->answerable_by)->toBe('drivers');

    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, $sam))->toBeTrue()
        ->and(HoldAnswerers::names($thread))->toBe(['Dana']);
})->with(['read', 'unlinked']);

it('keeps the write rule while anyone who can see the thread might write', function () {
    $team = Thread::factory()->create(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'read');
    $private = Thread::factory()->private($this->dana)->create(['repo' => $this->repository->slug]);
    $unknown = User::factory()->create(['github_id' => 702]);
    ThreadShare::query()->create(['thread_id' => $private->id, 'user_id' => $unknown->id]);
    holdStep($team);
    holdStep($private);

    expect(HoldAnswerers::canAnswer($team, $this->dana))->toBeFalse()
        ->and(HoldAnswerers::canAnswer($private, $this->dana))->toBeFalse();
});

it('refuses a stale write for an answer and still shows the person as an answerer while the refresh is queued', function () {
    $thread = Thread::factory()->create(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'write');
    holdStep($thread);
    $this->travel(11)->minutes();
    RemoteRead::markRefreshing(GitHubWriteAccess::readKey($this->repository, $this->dana));

    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse()
        ->and(HoldAnswerers::names($thread))->toBe(['Dana'])
        ->and(HoldAnswerers::waitsFor($thread, $this->dana))->toBeTrue();

    RemoteRead::clearMarkedRefresh(GitHubWriteAccess::readKey($this->repository, $this->dana));
    expect(HoldAnswerers::names($thread))->toBe([]);
});

it('keeps who may answer as it was when the step was held, whatever the visibility or shares become', function () {
    $sam = User::factory()->create(['name' => 'Sam Rivera', 'github_id' => 703]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $sam), 'write');
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'read');
    $thread = Thread::factory()->private($this->dana)->create(['repo' => $this->repository->slug]);
    $share = ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $sam->id]);
    $hold = holdStep($thread);

    expect($hold->refresh()->answerable_by)->toBe('writers')->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse();

    // Dana takes the writer off the thread: Sam can no longer see it, and Dana still may not answer.
    $share->delete();
    expect(HoldAnswerers::canAnswer($thread->refresh(), $this->dana))->toBeFalse();

    $workspace = Thread::factory()->private($this->dana)->create(['repo' => $this->repository->slug]);
    $drivers = holdStep($workspace, 'toolu_2');
    expect($drivers->refresh()->answerable_by)->toBe('drivers');

    // Opening the thread to the team afterwards neither takes the answer from its driver nor gives it to a teammate.
    $teammate = User::factory()->create(['name' => 'Lee Chen', 'github_id' => 704]);
    $workspace->forceFill(['visibility' => 'team'])->save();
    expect(HoldAnswerers::canAnswer($workspace->refresh(), $this->dana))->toBeTrue()
        ->and(app(ThreadAccess::class)->canDrive($teammate, $workspace))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($workspace, $teammate))->toBeFalse()
        ->and($drivers->answerer_ids)->toBe([$this->dana->id]);
});

it('queues a refresh of the answerers when a step is held, and the job asks GitHub for the owner and participants', function () {
    Queue::fake();
    [$thread] = runningTurnFor();
    $thread->forceFill(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id])->save();

    app(StepHolds::class)->open($thread, null, ['toolUseId' => 'toolu_1', 'toolName' => 'Bash', 'input' => ['command' => 'npm publish']]);

    Queue::assertPushed(RefreshHoldAnswerersJob::class, fn (RefreshHoldAnswerersJob $job): bool => $job->threadId === $thread->id);

    $access = $this->mock(GitHubWriteAccess::class);
    $access->shouldReceive('refresh')->once()->withArgs(fn (Repository $repository, User $person, int $seconds): bool => $person->is($this->dana) && $seconds === RefreshHoldAnswerersJob::REFRESH_AFTER_SECONDS);
    (new RefreshHoldAnswerersJob($thread->id))->handle($access);
});

it('does not ask GitHub when the job finds the hold answered and its answer sent', function () {
    $thread = Thread::factory()->create(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_sent_at' => now()]);
    $access = $this->mock(GitHubWriteAccess::class);
    $access->shouldNotReceive('refresh');

    (new RefreshHoldAnswerersJob($thread->id))->handle($access);
});

it('keeps reading access while an answer has not reached Claude, and the schedule picks such a thread up', function () {
    $thread = Thread::factory()->create(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now(), 'reply_message_uuid' => '0f9b1c4e-6d2a-4b7f-9a53-2c8e5d7f1a01']);
    Queue::fake();

    RefreshHoldAnswerersJob::dispatchForOpenHolds();

    Queue::assertPushed(RefreshHoldAnswerersJob::class, fn (RefreshHoldAnswerersJob $job): bool => $job->threadId === $thread->id);
    $access = $this->mock(GitHubWriteAccess::class);
    $access->shouldReceive('refresh')->once();
    (new RefreshHoldAnswerersJob($thread->id))->handle($access);
});

it('leaves the held steps of a closed thread alone', function () {
    $thread = Thread::factory()->create(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id, 'status' => ThreadStatus::Closed]);
    StepHold::factory()->create(['thread_id' => $thread->id]);
    Queue::fake();

    RefreshHoldAnswerersJob::dispatchForOpenHolds();

    Queue::assertNothingPushed();
});

it('lets nobody answer while the owner\'s access is unknown, and sets the rule once the job read it', function (string $access, string $rule) {
    $thread = Thread::factory()->private($this->dana)->create(['repo' => $this->repository->slug]);
    $hold = holdStep($thread);

    expect($hold->refresh()->answerable_by)->toBe('pending')
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse()
        ->and(HoldAnswerers::isCheckingAccess($thread))->toBeTrue()
        ->and(StepHoldData::for($thread, $this->dana)[0]['isCheckingAccess'])->toBeTrue();

    $reader = $this->mock(GitHubWriteAccess::class);
    $reader->shouldReceive('refresh')->once()->andReturnUsing(fn (Repository $repository, User $person) => RemoteRead::put(GitHubWriteAccess::readKey($repository, $person), $access));
    (new RefreshHoldAnswerersJob($thread->id))->handle($reader);

    expect($hold->refresh()->answerable_by)->toBe($rule)
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(StepHoldData::for($thread, $this->dana)[0]['isCheckingAccess'])->toBeFalse();
})->with([
    'reads only' => ['read', 'drivers'],
    'writes' => ['write', 'writers'],
]);

it('sends a person the card lists as an answerer to its answers instead of saying the step waits for them', function () {
    $thread = Thread::factory()->create(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'write');
    holdStep($thread);
    $sam = User::factory()->create(['name' => 'Sam Rivera', 'github_id' => 705]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $sam), 'read');

    expect(HoldAnswerers::refusal($thread, $this->dana)->getMessage())->toBe('Answer the held step first.')
        ->and(HoldAnswerers::refusal($thread, $sam)->getMessage())->toBe('Waits for Dana');
});

it('sets a pending rule from the people who could see the thread when the step was held, not from later shares', function () {
    $thread = Thread::factory()->private($this->dana)->create(['repo' => $this->repository->slug]);
    $hold = holdStep($thread);
    $writer = User::factory()->create(['name' => 'Lee Chen', 'github_id' => 706]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $writer), 'write');
    $reader = User::factory()->create(['name' => 'Sam Rivera', 'github_id' => 707]);
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $writer->id]);
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $reader->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'read');

    HoldAnswerers::settlePending($thread);

    expect($hold->refresh()->answerable_by)->toBe('drivers')
        ->and($hold->answerer_ids)->toBe([$this->dana->id])
        ->and(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue()
        ->and(HoldAnswerers::canAnswer($thread, $writer))->toBeFalse()
        ->and(HoldAnswerers::canAnswer($thread, $reader))->toBeFalse();
});
