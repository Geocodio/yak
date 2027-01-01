<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Tests\Support\FakeReviewGitHub;

beforeEach(function (): void {
    $this->head = str_repeat('a', 40);
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->github = FakeReviewGitHub::start($this->head);
    $this->github->pull['viewerDidAuthor'] = true;
    $this->row = ThreadRepository::factory()->for(Thread::factory()->create(['repo' => 'acme/api']))->changes()->withPullRequest(7)->create(['repo' => 'acme/api']);
});

it('keeps the commit that an author without a GitHub login calls good, and marks no thread with an empty name', function (): void {
    $author = User::factory()->create(['github_login' => null, 'github_access_token' => 'gho_nobody']);
    $this->actingAs($author)->get(route('reviews.show', ['acme/api', 7]))->assertOk();

    $this->postJson(route('reviews.self-review', ['acme/api', 7]), ['head_sha' => $this->head])
        ->assertOk()
        ->assertJsonPath('selfReview.sha', $this->head);

    $draft = ReviewDraft::query()->sole();
    expect($draft->user_id)->toBe($author->id)
        ->and($draft->self_reviewed_sha)->toBe($this->head)
        ->and($draft->self_reviewed_at?->toIso8601String())->toBe(now()->toIso8601String())
        ->and($this->row->refresh()->pull_request_reviewed_marks)->toBeNull()
        ->and($this->github->sent)->toBe([]);
});

it('takes no self-review from a person who cannot open the repository', function (): void {
    $author = User::factory()->withGitHub(4242, 'jane')->create(['github_access_token' => 'gho_jane']);
    $this->actingAs($author)->get(route('reviews.show', ['acme/api', 7]))->assertOk();
    askGitHubWhoOpensRepositories();
    letOpen($this->repository, RepositoryPermission::Write, User::factory()->create());

    $this->postJson(route('reviews.self-review', ['acme/api', 7]), ['head_sha' => $this->head])->assertNotFound();

    expect(ReviewDraft::query()->whereNotNull('self_reviewed_sha')->exists())->toBeFalse()
        ->and($this->row->refresh()->pull_request_reviewed_marks)->toBeNull();
});
