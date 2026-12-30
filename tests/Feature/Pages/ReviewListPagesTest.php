<?php

use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Services\Reviews\PullRequestSync;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SavedPage;

/*
 * The Reviews list that tests/Pages/reviews/list.test.ts opens. UPDATE_PAGE_FIXTURES=1 saves it again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Queue::fake();
    config(['yak.channels.github.installation_id' => 1, 'yak.channels.github.app_bot_login_override' => 'yak[bot]']);
    $this->jane = User::factory()->withGitHub(1, 'jane')->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
    $this->api = Repository::factory()->create(['slug' => 'plants-api', 'pull_requests_synced_at' => now()]);
});

/** @param array<string, mixed> $attributes */
function listedPullRequest(string $repo, int $number, string $title, int $daysOpen, array $attributes = []): PullRequest
{
    return PullRequest::factory()->create([
        'repo' => $repo, 'number' => $number, 'title' => $title, 'head_sha' => "head{$number}",
        'opened_at' => now()->subDays($daysOpen), 'github_updated_at' => now()->subHours($daysOpen), ...$attributes,
    ]);
}

/** @return array<string, array{state: string, commitSha: string, commits: int, dismissed: bool, name: string}> */
function listedReview(string $login, string $state, string $sha): array
{
    return [$login => ['state' => $state, 'commitSha' => $sha, 'commits' => 1, 'dismissed' => false, 'name' => ucfirst($login)]];
}

it('saves the list with every kind of pull request', function (): void {
    Repository::factory()->create(['slug' => 'plants-web', 'pull_requests_synced_at' => now()]);
    listedPullRequest('plants-web', 41, 'PLANT-12: Remind people before a plant needs water', 6, ['requested_reviewers' => ['jane'], 'linear_issues' => ['PLANT-12'], 'additions' => 83, 'deletions' => 1]);
    listedPullRequest('plants-api', 17, 'PLANT-31 Return the next watering date', 5, ['requested_reviewers' => ['jane'], 'commits' => 3, 'reviews' => listedReview('jane', 'commented', 'old'), 'linear_issues' => ['PLANT-31']]);
    listedPullRequest('plants-web', 44, 'PLANT-28 Say when a plant had water last', 4, ['requested_reviewers' => ['jane'], 'author_login' => 'ida', 'unsent_comments' => ['jane' => 1]]);
    listedPullRequest('plants-web', 12, 'Show when a plant needs water today', 1, ['author_login' => 'yak', 'assignees' => ['jane']]);

    foreach (['Name the watering cans', 'Water the fern on Sundays', 'Sort the shelf by light'] as $index => $title) {
        listedPullRequest('plants-api', 50 + $index, $title, 1, ['requested_reviewers' => ['jane'], 'opened_at' => now()->subHours(3 - $index)]);
    }

    listedPullRequest('plants-web', 39, 'Move the plant picker into a dropdown', 2, ['author_login' => 'jane', 'reviews' => listedReview('jane', 'commented', 'old')]);
    listedPullRequest('plants-api', 15, 'Match the plants inside a radius', 25, ['author_login' => 'jane', 'reviews' => listedReview('jane', 'commented', 'head15')]);
    listedPullRequest('plants-web', 36, 'Stop showing the first photo twice', 12, ['author_login' => 'jane', 'reviews' => listedReview('noor', 'approved', 'head36')]);
    listedPullRequest('plants-web', 45, 'Show photos of a plant in a grid', 1, ['author_login' => 'jane', 'is_draft' => true]);
    listedPullRequest('plants-api', 9, 'Count the leaves', 9);
    listedPullRequest('plants-api', 8, 'Repot the cactus', 8, ['requested_reviewers' => ['ida'], 'is_draft' => true]);

    PrReview::factory()->create(['repo' => 'plants-web', 'pr_number' => 41]);
    PrReview::factory()->create(['repo' => 'plants-api', 'pr_number' => 17]);
    PrReviewFinding::factory()->create(['repo' => 'plants-web', 'pr_number' => 41]);

    SavedPage::matches('reviews/list', $this->get(route('reviews')));
});

it('saves a list where nothing waits', function (): void {
    listedPullRequest('plants-api', 9, 'Count the leaves', 9);

    SavedPage::matches('reviews/nothing-waits', $this->get(route('reviews')));
});

it('saves the list while it is read for the first time', function (): void {
    $this->api->update(['pull_requests_synced_at' => null]);

    SavedPage::matches('reviews/loading', $this->get(route('reviews')));
});

it('saves the list when GitHub did not answer', function (): void {
    $this->api->update(['pull_requests_synced_at' => null]);
    Cache::put(PullRequestSync::failedKey($this->api), true);

    SavedPage::matches('reviews/unreachable', $this->get(route('reviews')));
});

it('saves the list of a person without GitHub', function (): void {
    $this->actingAs(User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']));

    SavedPage::matches('reviews/not-connected', $this->get(route('reviews')));
});
