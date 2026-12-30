<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\RepositoryPermission;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\ReviewPagesData;
use App\Http\Resources\ReviewStatusData;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\CiFailure\KnownCiFixes;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;
use Illuminate\Support\Facades\Http;

it('keeps the check of Yak out of CI under its new and its former name', function (string $name) {
    Repository::factory()->create(['slug' => 'acme/website']);
    $thread = Thread::factory()->create();
    $row = ThreadRepository::factory()->for($thread)->create([
        'repo' => 'acme/website',
        'ci_status' => 'failing',
        'ci_checks' => [['name' => $name, 'state' => 'failing'], ['name' => 'tests', 'state' => 'failing']],
    ]);
    $row->update(['pull_request_number' => 7, 'pull_request_state' => 'open', 'pull_request_url' => 'https://github.com/acme/website/pull/7']);
    Http::preventStrayRequests();

    $ci = app(ThreadPullRequestsPanel::class)->build($thread, User::factory()->create())['pullRequests'][0]['ci'];
    $failed = new ReflectionMethod(ReviewStatusData::class, 'failedChecks')->invoke(null, $row);
    $isReviewCheck = new ReflectionMethod(GitHubAppService::class, 'isReviewCheck');

    expect(KnownCiFixes::failingNames($row->ci_checks))->toBe(['tests'])
        ->and(array_column($ci['checks'], 'name'))->toBe(['tests'])
        ->and(array_column($failed, 'name'))->toBe(['tests'])
        ->and($isReviewCheck->invoke(app(GitHubAppService::class), ['name' => $name]))->toBeTrue();
})->with(['Yak check', 'Yak review']);

it('gives the review page of each pull request in a repository that the person can open', function () {
    askGitHubWhoOpensRepositories();
    $viewer = User::factory()->create();
    $website = Repository::factory()->create(['slug' => 'acme/website']);
    Repository::factory()->create(['slug' => 'acme/closed']);
    letOpen($website, RepositoryPermission::Write, $viewer);
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/website'])
        ->update(['pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/website/pull/7']);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/closed'])
        ->update(['pull_request_number' => 8, 'pull_request_url' => 'https://github.com/acme/closed/pull/8']);
    $this->actingAs($viewer);

    expect(ReviewPagesData::for($thread->refresh(), PullRequestLinkData::forFamily($thread, $viewer)))
        ->toBe(['https://github.com/acme/website/pull/7' => '/reviews/acme/website/7']);
});

it('tells the menu whose pull request it is and whether the author reviewed the newest commit', function (string $author, ?string $mark, bool $isOwn, string $selfReview, array $asked = []) {
    Repository::factory()->create(['slug' => 'acme/website']);
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/website'])->update([
        'pull_request_number' => 7,
        'pull_request_state' => 'open',
        'pull_request_url' => 'https://github.com/acme/website/pull/7',
        'pull_request_head_sha' => 'new',
        'pull_request_author_login' => $author,
        'pull_request_reviewed_marks' => $mark === null ? null : ['amorgan' => $mark],
        'pull_request_requested_reviewers' => $asked,
    ]);
    Http::preventStrayRequests();

    $approval = app(ThreadPullRequestsPanel::class)->build($thread, User::factory()->withGitHub(1, 'AMorgan')->create())['pullRequests'][0]['approval'];

    expect($approval)->toMatchArray(['isOwn' => $isOwn, 'selfReview' => $selfReview, 'isAskedOfYou' => $asked !== []]);
})->with([
    'somebody else' => ['noor', 'new', false, 'none'],
    'somebody else who asks for your review' => ['noor', null, false, 'none', ['amorgan']],
    'own, not reviewed' => ['AMorgan', null, true, 'none'],
    'own, reviewed' => ['AMorgan', 'new', true, 'current'],
    'own, new commits since' => ['AMorgan', 'old', true, 'older'],
]);
