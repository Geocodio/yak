<?php

use App\DataTransferObjects\RepositorySetupResult;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Jobs\RetryRepositorySetupJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\Repos\ExtraRepositorySetup;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'github_visibility' => 'private']);
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['owner_user_id' => $this->owner->id]);
});

function threadRepositoryRow(Thread $thread, string $state = 'changes', array $attributes = []): ThreadRepository
{
    return ThreadRepository::factory()->{$state}()->create(['thread_id' => $thread->id, 'repo' => 'acme/web', ...$attributes]);
}

it('promotes and demotes through http', function () {
    $row = threadRepositoryRow($this->thread, 'context');

    $this->actingAs($this->owner)->patchJson(route('threads.repositories.update', [$this->thread, $row]), ['role' => 'changes'])->assertRedirect();
    expect($row->fresh()->role)->toBe(RepositoryRole::Changes);

    $this->actingAs($this->owner)->patchJson(route('threads.repositories.update', [$this->thread, $row]), ['role' => 'context'])->assertRedirect();
    expect($row->fresh()->role)->toBe(RepositoryRole::Context);
});

it('refuses to demote a repo with an open pull request', function () {
    $task = YakTask::factory()->create(['thread_id' => $this->thread->id, 'pr_url' => 'https://github.com/acme/web/pull/3']);
    $row = threadRepositoryRow($this->thread, 'changes', ['pull_request_url' => $task->pr_url]);

    $this->actingAs($this->owner)->patchJson(route('threads.repositories.update', [$this->thread, $row]), ['role' => 'context'])
        ->assertStatus(422)->assertJsonValidationErrors(['role' => 'Close the pull request first, then make this repo context only.']);
    expect($row->fresh()->role)->toBe(RepositoryRole::Changes);
});

it('changes no role in a thread with public repo limits', function () {
    Repository::factory()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open', 'github_visibility' => 'public']);
    $thread = Thread::factory()->create(['repo' => 'acme/open', 'owner_user_id' => $this->owner->id]);
    $row = threadRepositoryRow($thread, 'changes');

    $this->actingAs($this->owner)->patchJson(route('threads.repositories.update', [$thread, $row]), ['role' => 'context'])
        ->assertJsonValidationErrors(['role' => RepositoryMix::LIMITED_THREAD_HAS_NO_EXTRAS]);
    expect($row->fresh()->role)->toBe(RepositoryRole::Changes);
});

it('rejects an unknown role', function () {
    $row = threadRepositoryRow($this->thread);

    $this->actingAs($this->owner)->patchJson(route('threads.repositories.update', [$this->thread, $row]), ['role' => 'primary'])->assertStatus(422);
});

it('lets a person a private thread is shared with change and retry repositories, and hides a private thread', function () {
    $row = threadRepositoryRow($this->thread);
    $stranger = User::factory()->create();
    $this->thread->update(['visibility' => 'private']);

    $this->actingAs($stranger)->patchJson(route('threads.repositories.update', [$this->thread, $row]), ['role' => 'context'])->assertNotFound();

    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $stranger->id]);
    $this->actingAs($stranger)->patchJson(route('threads.repositories.update', [$this->thread, $row]), ['role' => 'context'])->assertRedirect();
    assertReachesTheAction($this->actingAs($stranger)->postJson(route('threads.repositories.retry', [$this->thread, $row])));
});

it('does not reach a repository of another thread', function () {
    $row = threadRepositoryRow(Thread::factory()->create());

    $this->actingAs($this->owner)->patchJson(route('threads.repositories.update', [$this->thread, $row]), ['role' => 'context'])->assertNotFound();
    $this->actingAs($this->owner)->postJson(route('threads.repositories.retry', [$this->thread, $row]))->assertNotFound();
});

it('retry resets the row and dispatches the job', function () {
    $row = threadRepositoryRow($this->thread, 'changes', ['setup_status' => RepositorySetupStatus::Failed, 'setup_error' => 'boom']);

    $this->actingAs($this->owner)->postJson(route('threads.repositories.retry', [$this->thread, $row]))->assertRedirect();

    expect($row->fresh()->setup_status)->toBe(RepositorySetupStatus::Pending)->and($row->fresh()->setup_error)->toBeNull();
    Queue::assertPushed(RetryRepositorySetupJob::class);
});

it('rejects a retry of a ready setup', function () {
    $row = threadRepositoryRow($this->thread, 'changes', ['setup_status' => RepositorySetupStatus::Ready]);

    $this->actingAs($this->owner)->postJson(route('threads.repositories.retry', [$this->thread, $row]))->assertUnprocessable();

    expect($row->fresh()->setup_status)->toBe(RepositorySetupStatus::Ready);
    Queue::assertNothingPushed();
});

it('accepts a retry of a setup that already runs and starts nothing', function (RepositorySetupStatus $status) {
    $row = threadRepositoryRow($this->thread, 'changes', ['setup_status' => $status]);

    $this->actingAs($this->owner)->postJson(route('threads.repositories.retry', [$this->thread, $row]))->assertRedirect();

    expect($row->fresh()->setup_status)->toBe($status);
    Queue::assertNothingPushed();
})->with([RepositorySetupStatus::Cloning, RepositorySetupStatus::Setup, RepositorySetupStatus::Pending]);

it('steers the agent after a successful retry', function () {
    $row = threadRepositoryRow($this->thread, 'changes', ['setup_status' => RepositorySetupStatus::Failed, 'setup_error' => 'boom']);
    $this->mock(ExtraRepositorySetup::class)->shouldReceive('setUp')->once()->andReturn(new RepositorySetupResult('acme/web', RepositorySetupStatus::Ready, null, '', 0.0));
    $this->mock(ThreadTurns::class)->shouldReceive('steer')->once()->with(Mockery::type(Thread::class), 'Setup for acme/web finished. You can continue.', null, null);

    (new RetryRepositorySetupJob($this->thread, $row))->handle(app(ExtraRepositorySetup::class), app(ThreadTurns::class));
});

it('stays quiet when the retry fails again', function () {
    $row = threadRepositoryRow($this->thread, 'changes', ['setup_status' => RepositorySetupStatus::Failed, 'setup_error' => 'boom']);
    $this->mock(ExtraRepositorySetup::class)->shouldReceive('setUp')->once()->andReturn(new RepositorySetupResult('acme/web', RepositorySetupStatus::Failed, 'boom', '', 0.0));
    $this->mock(ThreadTurns::class)->shouldNotReceive('steer');

    (new RetryRepositorySetupJob($this->thread, $row))->handle(app(ExtraRepositorySetup::class), app(ThreadTurns::class));
});

it('flips the stored diff flag when a context repo is promoted', function () {
    $row = threadRepositoryRow($this->thread, 'context');
    $diff = ThreadDiff::factory()->for($this->thread)->create();
    $diff->repositories()->create(['repo' => 'acme/web', 'role' => 'context', 'base_sha' => 'a', 'head_sha' => 'b', 'files_count' => 2, 'is_throwaway' => true]);

    $this->actingAs($this->owner)->patchJson(route('threads.repositories.update', [$this->thread, $row]), ['role' => 'changes'])->assertRedirect();

    $this->actingAs($this->owner)->getJson(route('threads.diff.show', $this->thread))
        ->assertJsonPath('diff.throwawayFilesCount', 0)->assertJsonPath('diff.filesCount', 2);
});
