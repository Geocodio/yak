<?php

use App\Enums\ConnectionAccess;
use App\Enums\RepositoryPermission;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Tests\Support\FakeReviewGitHub;

/*
 * What the review page keeps from a person who can open the pull request, but not everything around it.
 */
beforeEach(function (): void {
    $this->jane = User::factory()->withGitHub(4242, 'jane')->create(['github_access_token' => 'gho_jane', 'email' => 'jane@example.com']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->github = FakeReviewGitHub::start(str_repeat('a', 40));
    $this->actingAs($this->jane);
});

/** The thread that made the pull request, with a screenshot of its walkthrough. */
function threadWithScreenshot(): Thread
{
    $thread = Thread::factory()->create(['repo' => 'acme/api']);
    $task = YakTask::factory()->success()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'pr_url' => 'https://github.com/acme/api/pull/7']);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'page.png', 'caption' => 'The page']);

    return $thread;
}

function reviewProp(string $name): mixed
{
    return test()->get(route('reviews.show', ['acme/api', 7]))->assertOk()->inertiaProps($name);
}

it('shows no video of a thread that also works in a repository the person cannot open', function (): void {
    $thread = threadWithScreenshot();
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    askGitHubWhoOpensRepositories();
    letOpen($this->repository, RepositoryPermission::Write, $this->jane);
    letOpen($secret, RepositoryPermission::Write, User::factory()->create());

    expect(reviewProp('video.screenshots.0.caption'))->toBe('The page');

    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/secret']);

    expect(reviewProp('video'))->toBeNull();
});

it('shows a video that can hold answers of a sensitive connection only to who may use the connection', function (): void {
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => threadWithScreenshot()->id, 'connection_id' => $connection->id]);

    expect(reviewProp('video'))->toBeNull();

    $connection->users()->attach($this->jane);

    expect(reviewProp('video.screenshots.0.caption'))->toBe('The page');
});
