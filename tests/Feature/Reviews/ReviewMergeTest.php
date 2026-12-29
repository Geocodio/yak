<?php

use App\Models\ActionRun;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeReviewGitHub;

/*
 * The merge button of the review page, for a pull request that no thread holds.
 */
beforeEach(function (): void {
    $this->head = str_repeat('a', 40);
    $this->jane = User::factory()->withGitHub(4242, 'jane')->create(['github_access_token' => 'gho_jane']);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    RemoteRead::put('merge-settings:acme/api', ['squash' => true, 'merge' => true, 'rebase' => false, 'deletesBranchOnMerge' => false]);
    $this->github = FakeReviewGitHub::start($this->head);
    $this->github->pull += ['mergeStateStatus' => 'CLEAN', 'reviewDecision' => null, 'viewerCanMergeAsAdmin' => true];
    $this->actingAs($this->jane);
});

function mergeFromReview(): ActionRun
{
    test()->postJson(route('reviews.merge', ['acme/api', 7]), ['head_sha' => test()->head])->assertStatus(202);

    return ActionRun::query()->sole();
}

function mergesOnGitHub(): int
{
    return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/7/merge'))->count();
}

it('merges the commit on screen as the person', function (): void {
    Http::fake(['api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['merged' => true])]);

    expect(mergeFromReview())->toMatchArray(['status' => 'done', 'result' => ['method' => 'squash']]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls/7/merge') && $request['sha'] === $this->head && $request->hasHeader('Authorization', 'Bearer gho_jane'));
});

it('does not merge past a rule or a new commit, not even for an administrator', function (array $pull, string $message): void {
    $this->github->pull = [...$this->github->pull, ...$pull];

    $run = mergeFromReview();

    expect($run->status)->toBe('failed')
        ->and($run->message)->toContain($message)
        ->and(mergesOnGitHub())->toBe(0);
})->with([
    'a missing approval' => [['mergeStateStatus' => 'BLOCKED', 'reviewDecision' => 'REVIEW_REQUIRED'], 'approv'],
    'a new commit' => [['headRefOid' => str_repeat('c', 40)], 'There are new commits. Look at them before you merge.'],
    'merged by somebody else' => [['state' => 'MERGED'], 'This pull request is already merged.'],
]);

it('says why GitHub refused the merge', function (): void {
    Http::fake(['api.github.com/repos/acme/api/pulls/7/merge' => Http::response(['message' => 'Merges are paused.'], 405)]);

    expect(mergeFromReview())->toMatchArray(['status' => 'failed', 'message' => 'Merges are paused.']);
});

it('asks for a GitHub account first', function (): void {
    $this->jane->forceFill(['github_access_token' => null])->save();

    expect(mergeFromReview())->toMatchArray(['status' => 'failed', 'message' => 'Connect your GitHub account to do this as yourself.']);
});
