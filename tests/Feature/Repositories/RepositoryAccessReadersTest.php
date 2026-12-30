<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Jobs\SyncSentryAlertsJob;
use App\Jobs\Threads\CloseQuietErrorThreadsJob;
use App\Models\DailyCost;
use App\Models\Observation;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\Repository;
use App\Models\ReviewTuningSuggestion;
use App\Models\Thread;
use App\Models\ThreadListView;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ObservationQuery;
use App\Services\PaletteSearch;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\ExistingWork\ExistingWorkThreads;
use App\Services\Threads\ThreadList;
use App\YakPromptBuilder;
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

it('leaves the errors of a hidden repository out of the open work, its count and its closing', function () {
    foreach (['open', 'secret'] as $name) {
        $error = ['repo' => "acme/{$name}", 'source' => ThreadSource::Sentry];
        Thread::factory()->create([...$error, 'public_id' => "{$name}-asks", 'open_questions' => [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => ['A', 'B']]]]]]);
        Thread::factory()->create([...$error, 'public_id' => "{$name}-quiet", 'created_at' => now()->subDays(3), 'last_activity_at' => now()->subDays(3)]);
        ThreadRepository::factory()->create(['repo' => "acme/{$name}", 'pull_request_state' => 'merged', 'pull_request_closed_at' => now(), 'thread_id' => Thread::factory()->create([...$error, 'public_id' => "{$name}-merged", 'status' => ThreadStatus::Closed, 'close_reason' => 'pr_merged', 'closed_at' => now()])->id]);
    }
    $errors = function (User $person): array {
        $found = [];
        $this->actingAs($person)->get(route('observations.open'))->assertInertia(function (Assert $page) use (&$found): void {
            $page->loadDeferredProps(function (Assert $loaded) use (&$found): void {
                $found = $loaded->toArray()['props']['errorFixes'];
            });
        });

        return [collect($found['rows'])->pluck('id')->sort()->values()->all(), array_column($found['quiet'], 'id'), $found['quietCount']];
    };

    expect($errors($this->priya))->toBe([['open-asks', 'open-merged'], ['open-quiet'], 1])
        ->and($errors($this->jane)[0])->toBe(['open-asks', 'open-merged', 'secret-asks', 'secret-merged'])
        ->and($errors($this->jane)[2])->toBe(2)
        ->and(ThreadList::for($this->priya, withSidebarExtras: true)['quietErrorCount'])->toBe(1);

    Queue::fake();
    $this->actingAs($this->priya)->post(route('observations.close'), ['threads' => ['secret-quiet']])->assertSessionHas('error');
    Queue::assertNotPushed(CloseQuietErrorThreadsJob::class);
});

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
    $thread = Thread::factory()->create(['repo' => 'acme/secret', 'title' => 'Rebuild payroll']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/secret', 'pull_request_number' => 1, 'branch' => 'payroll']);
    $find = fn (User $person): array => app(ExistingWorkThreads::class)->find($person, 'acme/secret', [1], ['payroll']);

    expect($find($this->jane)['pullRequests'][1]['title'])->toBe('Rebuild payroll')
        ->and($find($this->jane)['branches'])->toHaveKey('payroll')
        ->and($find($this->priya))->toBe(['pullRequests' => [], 'branches' => []]);
});

it('leaves the GitHub pull requests of a hidden repository out of the palette', function () {
    RemoteRead::put('open-pull-requests-numbered:7', array_map(fn (string $repo): array => ['number' => 7, 'title' => "Change in {$repo}", 'repo' => $repo, 'url' => "https://github.com/{$repo}/pull/7", 'isDraft' => false], ['acme/open', 'acme/secret']));
    $found = fn (User $person): array => array_column(app(PaletteSearch::class)->pullRequestsOnGitHub($person, '#7', [])['pullRequests'], 'repo');

    expect($found($this->priya))->toBe(['acme/open'])
        ->and($found($this->jane))->toBe(['acme/open', 'acme/secret']);
});

it('draws the costs of somebody who cannot open every repository from the tasks they can see', function () {
    YakTask::factory()->create(['repo' => 'acme/open', 'cost_usd' => 1.5]);
    YakTask::factory()->create(['repo' => 'acme/secret', 'cost_usd' => 40]);
    DailyCost::factory()->create(['date' => now()->toDateString(), 'total_usd' => 41.5]);
    $claudeCode = fn (User $person): float => (float) collect($this->actingAs($person)->get(route('costs'))->assertOk()->inertiaProps('chart.buckets'))->sum('claudeCode');

    expect($claudeCode($this->priya))->toBe(1.5)
        ->and($claudeCode($this->jane))->toBe(41.5);
});

it('tells Claude only about other repositories that everyone who asked in the thread can open', function () {
    Repository::factory()->create(['slug' => 'acme/other', 'github_full_name' => 'acme/other']);
    letOpen(Repository::query()->where('slug', 'acme/other')->sole(), RepositoryPermission::Read, $this->jane, $this->priya);
    $prompt = function (User $person): string {
        $thread = Thread::factory()->create(['repo' => 'acme/open']);
        $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/open', 'source' => 'dashboard', 'author_user_id' => $person->id, 'started_by_user_id' => $person->id]);

        return YakPromptBuilder::retryPrompt($task, null);
    };

    expect($prompt($this->jane))->toContain('- acme/other')->toContain('- acme/secret')
        ->and($prompt($this->priya))->toContain('- acme/other')->not->toContain('acme/secret');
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
