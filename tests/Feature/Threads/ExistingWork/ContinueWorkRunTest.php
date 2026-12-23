<?php

use App\Enums\TaskStatus;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\RunYakJob;
use App\Jobs\Threads\DeleteThreadJob;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->user = User::factory()->admin()->create();
    $this->thread = Thread::factory()->create(['repo' => 'acme/website', 'owner_user_id' => $this->user->id, 'created_by_user_id' => $this->user->id, 'branch' => null]);
});

it('shows the run that checks the pull request on the thread page, until the thread has its branch', function () {
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::Pending, 'dispatched_at' => null]);
    $run = ActionRuns::start($this->thread, ResolveExistingWorkJob::KIND, $this->user);
    $run->forceFill(['result' => ['pullRequest' => 482, 'branch' => null]])->save();
    $open = fn (): mixed => $this->actingAs($this->user)->get(route('threads.show', $this->thread))->assertOk()->inertiaProps('existingWorkRun');

    expect($open())->toMatchArray(['status' => 'pending', 'result' => ['pullRequest' => 482, 'branch' => null]]);

    $run->fail('Pull request #482 is not open.');
    expect($open())->toMatchArray(['status' => 'failed', 'message' => 'Pull request #482 is not open.']);

    $run->forceFill(['status' => 'done'])->save();
    expect($open())->toBeNull();
});

it('refuses a retry when nothing failed, and joins a retry that is already running', function () {
    $this->actingAs($this->user)->post(route('threads.continue-work.retry', $this->thread))->assertStatus(409);

    ActionRuns::start($this->thread, ResolveExistingWorkJob::KIND, $this->user)->fail('Pull request #1 is not open.');
    YakTask::factory()->create(['thread_id' => $this->thread->id]);

    $this->post(route('threads.continue-work.retry', $this->thread))->assertRedirect();
    $this->post(route('threads.continue-work.retry', $this->thread))->assertRedirect();

    Queue::assertPushed(ResolveExistingWorkJob::class, 1);
});

it('ends the run as failed when the job breaks in a way nobody expected', function () {
    $run = ActionRuns::start($this->thread, ResolveExistingWorkJob::KIND, $this->user);
    $job = new ResolveExistingWorkJob($this->thread->id, YakTask::factory()->create(['thread_id' => $this->thread->id])->id, $run->id, 482, null);

    $job->failed(new RuntimeException('boom'));

    expect($run->refresh()->status)->toBe('failed')->and($run->message)->toBe('Yak could not start the thread on it. Try again.');
});

it('answers the repository search of the form without asking GitHub, and queues the read', function () {
    config()->set('yak.channels.github.installation_id', 42);
    Http::preventStrayRequests();

    $admin = User::factory()->admin()->withGitHub()->create();
    $admin->forceFill(['github_access_token' => 'gho_token'])->save();
    $this->actingAs($admin)->getJson(route('repos.github-search'))->assertOk()->assertJsonPath('state', 'loading')->assertJsonPath('repos', []);

    Queue::assertPushed(RefreshRemoteReadJob::class, 1);
});

it('answers the pull requests of the form without asking GitHub, and queues the read', function () {
    config()->set('yak.channels.github.installation_id', 42);
    Repository::factory()->create(['slug' => 'acme/website', 'default_branch' => 'main']);
    Http::preventStrayRequests();

    $this->actingAs($this->user)->getJson(route('threads.existing-work', ['repo' => 'acme/website']))->assertOk()->assertJsonPath('state', 'loading')->assertJsonPath('defaultBranch', 'main');

    Queue::assertPushed(RefreshRemoteReadJob::class, 1);
});

it('starts the thread on a new branch when the person gives up on the pull request or branch', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::Pending, 'dispatched_at' => null]);
    ActionRuns::start($this->thread, ResolveExistingWorkJob::KIND, $this->user)->fail('Pull request #1 is not open.');

    $this->actingAs($this->user)->post(route('threads.continue-work.skip', $this->thread))->assertRedirect();

    expect(ActionRuns::latest($this->thread, ResolveExistingWorkJob::KIND)->status)->toBe('done')
        ->and($this->thread->refresh()->builds_on_existing_branch)->toBeFalse();
    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job): bool => $job->task->is($task));
    $this->get(route('threads.show', $this->thread))->assertOk();
    $this->post(route('threads.continue-work.skip', $this->thread))->assertStatus(409);
});

it('deletes a thread whose pull request or branch could not be continued', function () {
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'status' => TaskStatus::Pending, 'dispatched_at' => null]);
    ActionRuns::start($this->thread, ResolveExistingWorkJob::KIND, $this->user)->fail('Pull request #1 is not open.');

    $this->actingAs($this->user)->delete(route('threads.destroy', $this->thread))->assertRedirect();
    runPushedJobs(DeleteThreadJob::class);

    expect(Thread::query()->withoutGlobalScopes()->whereKey($this->thread->id)->exists())->toBeFalse();
});
