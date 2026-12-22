<?php

use App\Enums\RepositoryPermission;
use App\Jobs\SyncSentryAlertsJob;
use App\Models\Observation;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Models\ThreadListView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ObservationQuery;
use App\Services\Threads\ExistingWork\ExistingWorkThreads;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    askGitHubWhoOpensRepositories();
    $this->jane = User::factory()->admin()->withGitHub(101, 'jane')->create();
    $this->priya = User::factory()->admin()->withGitHub(102, 'priya')->create();
    $this->open = Repository::factory()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    $this->secret = Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    letOpen($this->open, RepositoryPermission::Write, $this->jane, $this->priya);
    letOpen($this->secret, RepositoryPermission::Write, $this->jane);
});

it('leaves a hidden repository out of the palette search', function () {
    PrReview::factory()->create(['repo' => 'acme/secret', 'pr_number' => 7]);
    $found = fn (User $person): array => $this->actingAs($person)->getJson(route('palette.search', ['query' => 'acme']))->json();

    expect(array_column($found($this->priya)['repositories'], 'slug'))->toBe(['acme/open'])
        ->and(json_encode($found($this->priya)['pullRequests']))->not->toContain('secret')
        ->and(array_column($found($this->jane)['repositories'], 'slug'))->toEqualCanonicalizing(['acme/open', 'acme/secret']);
});

it('counts and lists only the work of repositories the person can open', function (string $route, callable $options) {
    YakTask::factory()->create(['repo' => 'acme/open']);
    YakTask::factory()->create(['repo' => 'acme/secret']);
    Observation::factory()->create(['repo' => 'acme/secret']);

    $this->actingAs($this->priya)->get(route($route))->assertInertia(fn (Assert $page): Assert => $options($page));
})->with([
    'analytics' => ['analytics', fn (Assert $page): Assert => $page->where('filters.repos', ['acme/open'])],
    'costs' => ['costs', fn (Assert $page): Assert => $page->where('filters.repos', ['acme/open'])->where('summary.taskCount', 1)],
    'observations' => ['observations', fn (Assert $page): Assert => $page->where('filters.options.repos', [])],
]);

it('answers the page of a pull request in a hidden repository like one of an unknown repository', function () {
    PrReview::factory()->create(['repo' => 'acme/secret', 'pr_number' => 9]);
    $page = fn (string $repo): array => $this->actingAs($this->priya)->get(route('pr-reviews.for-pr', [$repo, 9]))->assertOk()->inertiaProps();

    $hidden = $page('acme/secret');
    $unknown = $page('acme/nothing');

    expect($hidden['runs'])->toBe([])->and($hidden['pr']['repositoryId'])->toBeNull()
        ->and(array_keys($hidden))->toBe(array_keys($unknown));
    $this->actingAs($this->priya)->post(route('pr-reviews.for-pr.rerun', ['acme/secret', 9]))->assertSessionHas('error', 'Repository not found.');
});

it('leaves the reviews, comments and tuning suggestions of a hidden repository out of the feedback page', function () {
    $hiddenReview = PrReview::factory()->create(['repo' => 'acme/secret']);
    PrReviewComment::factory()->create(['pr_review_id' => $hiddenReview->id, 'file_path' => 'app/Secret.php', 'category' => 'security']);
    ReviewTuningSuggestion::factory()->create(['scope' => 'acme/secret', 'title' => 'Tune the secret repository']);
    ReviewTuningSuggestion::factory()->create(['scope' => 'global', 'title' => 'Raise the threshold']);

    $page = $this->actingAs($this->priya)->get(route('pr-reviews'))->assertOk();
    $suggestions = array_column($page->inertiaProps('tuning')['suggestions'], 'title');

    expect($page->inertiaProps('filters')['options']['repos'])->toBe([])
        ->and($page->inertiaProps('filters')['options']['categories'])->toBe([])
        ->and(json_encode($page->inertiaProps('comments')))->not->toContain('Secret.php')
        ->and($suggestions)->toBe(['Raise the threshold']);

    $suggestion = ReviewTuningSuggestion::query()->where('scope', 'acme/secret')->sole();
    $this->actingAs($this->priya)->post(route('pr-reviews.suggestions.dismiss', $suggestion))->assertNotFound();
});

it('shows a shared saved view only to people who can open every repository it filters on', function () {
    ThreadListView::factory()->shared()->create(['user_id' => $this->jane->id, 'name' => 'Secret work', 'repos' => ['acme/secret']]);
    ThreadListView::factory()->shared()->create(['user_id' => $this->jane->id, 'name' => 'Open work', 'repos' => ['acme/open']]);

    expect(array_column(ThreadListView::listFor($this->priya), 'name'))->toBe(['Open work'])
        ->and(array_column(ThreadListView::listFor($this->jane), 'name'))->toBe(['Secret work', 'Open work']);
});

it('tells nothing about the work in a repository that the person cannot open', function () {
    expect(app(ExistingWorkThreads::class)->find($this->priya, 'acme/secret', [1], ['main']))->toBe(['pullRequests' => [], 'branches' => []]);
});

it('lists the follow-ups of an opened thread for somebody whose repositories are checked', function () {
    foreach (['acme/open', 'acme/secret'] as $slug) {
        $task = YakTask::factory()->create(['repo' => $slug]);
        Observation::factory()->create(['repo' => $slug, 'yak_task_id' => $task->id, 'outcome' => Observation::OUTCOME_ACTED, 'created_at' => now()->subHour()]);
        Observation::factory()->create(['repo' => $slug, 'yak_task_id' => $task->id, 'outcome' => Observation::OUTCOME_DECLINED]);
    }

    $this->actingAs($this->priya)->get(route('observations'))->assertOk();
    $openings = Observation::query()->where('outcome', Observation::OUTCOME_ACTED)->get();

    expect($openings)->toHaveCount(1)
        ->and(ObservationQuery::followUps($openings)[$openings[0]->id]['total'])->toBe(1);
});

it('syncs the Sentry alerts of every repository, whoever changes the Sentry automation', function () {
    Queue::fake();
    $this->secret->update(['sentry_projects' => ['payroll']]);
    $this->actingAs($this->priya);

    SyncSentryAlertsJob::dispatchForAll();

    Queue::assertPushed(SyncSentryAlertsJob::class, fn (SyncSentryAlertsJob $job): bool => $job->repositoryId === $this->secret->id);
});
