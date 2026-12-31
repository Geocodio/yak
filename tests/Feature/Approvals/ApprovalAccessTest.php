<?php

use App\Enums\RepositoryPermission;
use App\Jobs\CheckOpenPullRequestApprovalsJob;
use App\Models\ActionRun;
use App\Models\ApprovalPreview;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

const STACK_VIEW_APPROVAL_CHANGES = [
    'change the level' => ['put', 'repos.approvals.update', ['level' => 2, 'mode' => 'shadow']],
    'check the open pull requests' => ['post', 'repos.approvals.check', []],
    'request a review' => ['post', 'repos.approvals.review', []],
];

beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    askGitHubWhoOpensRepositories();
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->send = function (User $person, string $change) {
        [$method, $route, $payload] = STACK_VIEW_APPROVAL_CHANGES[$change];

        return $this->actingAs($person)->{$method}(route($route, $route === 'repos.approvals.review' ? [$this->repository, 7] : $this->repository), $payload);
    };
});

it('lets only an administrator of the repository change its approvals', function (string $change) {
    $writer = User::factory()->create();
    letOpen($this->repository, RepositoryPermission::Write, $writer);
    $level = $this->repository->approvalLevel();

    ($this->send)($writer, $change)->assertForbidden();

    Queue::assertNothingPushed();
    expect(ActionRun::query()->count())->toBe(0)
        ->and($this->repository->fresh()->approvalLevel())->toBe($level);

    letOpen($this->repository, RepositoryPermission::Admin, $writer);
    ($this->send)($writer, $change)->assertRedirect();
})->with(array_keys(STACK_VIEW_APPROVAL_CHANGES));

it('shows the approvals page to a person who can open the repository, and hides it from everybody else', function () {
    ApprovalPreview::factory()->done()->create(['repository_id' => $this->repository->id, 'title' => 'Hidden pull request']);
    $reader = User::factory()->create();
    letOpen($this->repository, RepositoryPermission::Read, $reader);

    $this->actingAs($reader)->get(route('repos.approvals.show', $this->repository))->assertOk()->assertSee('Hidden pull request');

    $stranger = User::factory()->admin()->create();
    $page = $this->actingAs($stranger)->get(route('repos.approvals.show', $this->repository))->assertNotFound();
    expect($page->getContent())->not->toContain('Hidden pull request');
    foreach (array_keys(STACK_VIEW_APPROVAL_CHANGES) as $change) {
        ($this->send)($stranger, $change)->assertNotFound();
    }
    Queue::assertNotPushed(CheckOpenPullRequestApprovalsJob::class);
});
