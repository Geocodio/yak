<?php

use App\Jobs\CreatePullRequestJob;
use App\Jobs\Threads\OpenThreadPullRequestJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/merging_helpers.php';

function openPullRequestBranch(Thread $thread, ?string $branch = 'yak/work'): YakTask
{
    return YakTask::factory()->create(['thread_id' => $thread->id, 'branch_name' => $branch]);
}

beforeEach(function () {
    Queue::fake();
});

it('asks for the acknowledgement on a private thread, its sub-thread and a shared one', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    $child = Thread::factory()->child($thread)->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id]);
    openPullRequestBranch($thread);
    openPullRequestBranch($child);

    foreach ([$thread, $child] as $target) {
        $this->actingAs($owner)->post(route('threads.pull-request.store', $target))
            ->assertStatus(302)->assertSessionHasErrors(['acknowledged_private_publish' => ThreadPublishGuard::MESSAGE]);
    }

    Queue::assertNothingPushed();
});

it('lets only the owner publish a private thread, then everybody it is shared with', function () {
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $guest = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);
    $task = openPullRequestBranch($thread);
    $open = fn (User $user) => $this->actingAs($user)->post(route('threads.pull-request.store', $thread), ['acknowledged_private_publish' => true]);

    $open($guest)->assertStatus(409)->assertSee('This thread is private. Only Jane Cooper can publish it to GitHub.');
    Queue::assertNothingPushed();
    expect($thread->fresh()->publish_acknowledged_at)->toBeNull();

    // The job refuses the same person by itself.
    $run = ActionRuns::start($thread, 'pull-request.open', $guest);
    (new OpenThreadPullRequestJob($run->id, $thread->id, $guest->id, true))->handle();

    expect($run->refresh()->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'This thread is private. Only Jane Cooper can publish it to GitHub.'])
        ->and($thread->fresh()->publish_acknowledged_at)->toBeNull();
    Queue::assertNothingPushed();

    $open($owner)->assertRedirect();
    Queue::assertNotPushed(CreatePullRequestJob::class);
    runPushedJobs(OpenThreadPullRequestJob::class);

    Queue::assertPushed(CreatePullRequestJob::class, 1);
    Queue::assertPushed(CreatePullRequestJob::class, fn (CreatePullRequestJob $job): bool => $job->task->is($task));
    $open($guest)->assertRedirect();
});

it('opens the pull request of a team thread for any teammate, from the branch of the thread', function () {
    $thread = Thread::factory()->create(['branch' => 'yak/teleported']);
    $task = openPullRequestBranch($thread, null);

    $this->actingAs(User::factory()->create())->post(route('threads.pull-request.store', $thread))->assertRedirect();
    runPushedJobs(OpenThreadPullRequestJob::class);

    expect($task->fresh()->branch_name)->toBe('yak/teleported');
    Queue::assertPushed(CreatePullRequestJob::class, fn (CreatePullRequestJob $job): bool => $job->task->is($task));
});

it('fails the run when the thread has nothing to publish, and keeps no agreement for it', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    $child = Thread::factory()->child($thread)->create();
    openPullRequestBranch($thread, null);

    $this->actingAs($owner)->post(route('threads.pull-request.store', $thread), ['acknowledged_private_publish' => true])->assertRedirect();
    runPushedJobs(OpenThreadPullRequestJob::class);

    expect(ActionRun::query()->sole()->only('status', 'message'))->toBe(['status' => 'failed', 'message' => 'This thread has no changes to publish yet.'])
        ->and(ThreadPublishGuard::holdsBack($thread->refresh()))->toBeTrue()
        ->and(ThreadPublishGuard::holdsBack($child))->toBeTrue();
    Queue::assertNotPushed(CreatePullRequestJob::class);
});

it('hides a private thread and refuses who cannot drive it, before any input is read', function () {
    $owner = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    openPullRequestBranch($thread);
    $open = fn (User $user) => $this->actingAs($user)->post(route('threads.pull-request.store', $thread), ['acknowledged_private_publish' => 'nope']);

    $open(User::factory()->create())->assertNotFound();
    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());
    $open($owner)->assertForbidden();

    Queue::assertNothingPushed();
});
