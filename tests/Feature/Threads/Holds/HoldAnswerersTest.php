<?php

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
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

beforeEach(function () {
    Http::preventStrayRequests();
    $this->repository = Repository::factory()->create(['slug' => 'acme/storefront']);
    $this->dana = User::factory()->create(['name' => 'Dana Scully', 'github_id' => 701]);
});

it('lets the owner of a workspace thread answer, and nobody who cannot drive it', function () {
    Repository::workspace();
    $thread = Thread::factory()->private($this->dana)->create(['repo' => Repository::WORKSPACE_SLUG]);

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

    expect(HoldAnswerers::canAnswer($team, $this->dana))->toBeFalse()
        ->and(HoldAnswerers::canAnswer($private, $this->dana))->toBeFalse();
});

it('counts a stale write while its refresh is queued, and not after', function () {
    $thread = Thread::factory()->create(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id]);
    RemoteRead::put(GitHubWriteAccess::readKey($this->repository, $this->dana), 'write');
    $this->travel(11)->minutes();

    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse();

    RemoteRead::markRefreshing(GitHubWriteAccess::readKey($this->repository, $this->dana));
    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBeTrue();

    RemoteRead::clearRefreshing(GitHubWriteAccess::readKey($this->repository, $this->dana));
    expect(HoldAnswerers::canAnswer($thread, $this->dana))->toBeFalse();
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

it('does not ask GitHub when the job finds the hold answered', function () {
    $thread = Thread::factory()->create(['repo' => $this->repository->slug, 'owner_user_id' => $this->dana->id]);
    StepHold::factory()->create(['thread_id' => $thread->id, 'answer' => 'allow_once', 'answered_at' => now()]);
    $access = $this->mock(GitHubWriteAccess::class);
    $access->shouldNotReceive('refresh');

    (new RefreshHoldAnswerersJob($thread->id))->handle($access);
});
