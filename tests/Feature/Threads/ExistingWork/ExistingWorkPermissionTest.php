<?php

use App\Enums\RepositoryPermission;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['repo' => 'acme/web', 'owner_user_id' => $this->owner->id]);
    $this->row = ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/web']);
    ActionRuns::start($this->thread, ResolveExistingWorkJob::KIND, $this->owner)->fail('Pull request #1 is not open.');
});

it('answers 404 to a person who cannot open the repository or may not see the thread', function (string $method, string $route, array $body) {
    askGitHubWhoOpensRepositories();
    letOpen(Repository::factory()->create(['slug' => 'acme/web']), RepositoryPermission::Write, $this->owner);
    $stranger = User::factory()->create();
    $file = ThreadDiffFile::factory()->create(['thread_diff_id' => ThreadDiff::factory()->for($this->thread)]);
    $parameters = match ($route) {
        'threads.repositories.update', 'threads.repositories.retry' => [$this->thread, $this->row],
        'threads.diff.files.show' => [$this->thread, $file->id],
        default => [$this->thread],
    };

    $this->actingAs($stranger)->json($method, route($route, $parameters), $body)->assertNotFound();

    // The route also asks the thread policy, for whoever gets past the repository.
    $this->partialMock(ThreadAccess::class)->shouldReceive('canSee')->andReturn(false);
    $this->actingAs($this->owner)->json($method, route($route, $parameters), $body)->assertNotFound();

    Queue::assertNothingPushed();
})->with([
    'retry existing work' => ['POST', 'threads.continue-work.retry', []],
    'skip existing work' => ['POST', 'threads.continue-work.skip', []],
    'change a repository role' => ['PATCH', 'threads.repositories.update', ['role' => 'context']],
    'retry a repository setup' => ['POST', 'threads.repositories.retry', []],
    'delete' => ['DELETE', 'threads.destroy', []],
    'save a draft' => ['PUT', 'threads.draft.update', ['body' => 'hi']],
    'diff' => ['GET', 'threads.diff.show', []],
    'diff file' => ['GET', 'threads.diff.files.show', []],
]);

it('refuses an action to a person who may see the thread but not drive it', function (string $method, string $route, array $body) {
    $this->partialMock(ThreadAccess::class)->shouldReceive('canDrive')->andReturn(false);
    $parameters = str_starts_with($route, 'threads.repositories.') ? [$this->thread, $this->row] : [$this->thread];

    $this->actingAs($this->owner)->json($method, route($route, $parameters), $body)->assertForbidden();

    Queue::assertNothingPushed();
})->with([
    'retry existing work' => ['POST', 'threads.continue-work.retry', []],
    'skip existing work' => ['POST', 'threads.continue-work.skip', []],
    'change a repository role' => ['PATCH', 'threads.repositories.update', ['role' => 'context']],
    'retry a repository setup' => ['POST', 'threads.repositories.retry', []],
    'delete' => ['DELETE', 'threads.destroy', []],
]);
