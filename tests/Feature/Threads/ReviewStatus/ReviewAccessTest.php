<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadVisibility;
use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    config()->set('yak.channels.github.installation_id', 99999);
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->owner->id, 'owner_user_id' => $this->owner->id]);
    ThreadRepository::factory()->withPullRequest(42)->create(['thread_id' => $this->thread->id]);
    YakTask::factory()->success()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/widgets', 'branch_name' => 'yak/x']);
    Queue::fake();
});

/** The data and action routes of the review and CI cards answer as if the thread does not exist. */
function expectReviewRoutesHidden(User $person): void
{
    $thread = test()->thread;
    test()->actingAs($person);

    test()->getJson(route('threads.reviews.findings', [$thread, 42]))->assertNotFound();
    test()->getJson(route('threads.reviews.range', [$thread, 42]))->assertNotFound();
    test()->post(route('threads.ci.rerun', $thread))->assertNotFound();
    test()->post(route('threads.ci.sync-branch', $thread))->assertNotFound();
    test()->post(route('threads.ci.refresh', $thread))->assertNotFound();
}

it('hides the review and CI routes of a private thread from everyone but its owner, admins included', function (): void {
    $this->thread->update(['visibility' => ThreadVisibility::Private]);

    $this->withoutVite();

    foreach ([User::factory()->create(), User::factory()->admin()->create()] as $person) {
        expectReviewRoutesHidden($person);
        $this->get(route('threads.show', $this->thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page
            ->component('Threads/Unavailable')
            ->missing('reviews')
            ->missing('ciChecks'));
    }

    Queue::assertNothingPushed();
    expect(ActionRun::query()->count())->toBe(0);
    $this->actingAs($this->owner)->getJson(route('threads.reviews.findings', [$this->thread, 42]))->assertOk();
});

it('hides the review and CI routes of a repository the person cannot open on GitHub', function (): void {
    askGitHubWhoOpensRepositories();
    letOpen($this->repository, RepositoryPermission::Write, $this->owner);

    expectReviewRoutesHidden(User::factory()->create());
    $this->get(route('threads.show', $this->thread))->assertNotFound();

    Queue::assertNothingPushed();
    expect(ActionRun::query()->count())->toBe(0);
    $this->actingAs($this->owner);
    $this->getJson(route('threads.reviews.findings', [$this->thread, 42]))->assertOk();
    $this->getJson(route('threads.reviews.range', [$this->thread, 42]))->assertOk();
    $this->post(route('threads.ci.refresh', $this->thread))->assertRedirect();
});

it('sends a guest to sign in and queues nothing', function (): void {
    $this->getJson(route('threads.reviews.findings', [$this->thread, 42]))->assertUnauthorized();
    $this->getJson(route('threads.reviews.range', [$this->thread, 42]))->assertUnauthorized();
    $this->get(route('threads.show', $this->thread))->assertRedirect(route('login'));
    $this->post(route('threads.ci.rerun', $this->thread))->assertRedirect(route('login'));
    $this->post(route('threads.ci.refresh', $this->thread))->assertRedirect(route('login'));

    Queue::assertNothingPushed();
});

it('queues no CI work for a person who may not drive the thread', function (string $route): void {
    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    $this->actingAs($this->owner)->post(route($route, $this->thread))->assertForbidden();

    Queue::assertNothingPushed();
})->with(['threads.ci.rerun', 'threads.ci.sync-branch', 'threads.ci.refresh']);
