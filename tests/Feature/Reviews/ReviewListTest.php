<?php

use App\Actions\Repositories\RenameRepositorySlug;
use App\Http\Resources\ReviewListData;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Jobs\Reviews\SyncRepositoryPullRequestsJob;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Reviews\PullRequestSync;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    config(['yak.channels.github.installation_id' => 1, 'yak.channels.github.app_bot_login_override' => 'yak[bot]']);
    Repository::factory()->create(['slug' => 'acme/api', 'pull_requests_synced_at' => now()]);
    $this->me = User::factory()->withGitHub(1, 'Robin')->create(['name' => 'Robin Vale']);
});

/** @return array<string, mixed> */
function listedReviewRow(PullRequest $pullRequest): array
{
    return collect(ReviewListData::for(test()->me)['rows'])->firstWhere('id', $pullRequest->id);
}

it('puts each pull request in its view and in the number', function (Closure $make, array $flags, string $step): void {
    $pullRequest = $make();
    $row = listedReviewRow($pullRequest);

    expect(array_keys(array_filter(Arr::only($row, ['isAsked', 'isMine', 'isNobodys', 'isOthers', 'isReviewed']))))->toBe($flags)
        ->and($row['step'])->toBe($step)
        ->and(ReviewListData::countFor($this->me))->toBe((int) in_array('isAsked', $flags, true));
})->with([
    'asked' => [fn () => PullRequest::factory()->asking('robin')->create(), ['isAsked'], 'asked'],
    'made by Yak and assigned to me' => [fn () => PullRequest::factory()->create(['author_login' => 'yak', 'assignees' => ['robin']]), ['isAsked'], 'asked'],
    'a person assigned me, which does not count' => [fn () => PullRequest::factory()->create(['assignees' => ['robin']]), ['isNobodys'], 'nobody'],
    'nobody' => [fn () => PullRequest::factory()->create(), ['isNobodys'], 'nobody'],
    'asked from others' => [fn () => PullRequest::factory()->asking('ida')->create(), ['isOthers'], 'others'],
    'approved by me, made by Yak and assigned to me' => [fn () => PullRequest::factory()->reviewedBy('robin')->create(['author_login' => 'yak', 'assignees' => ['robin']]), ['isReviewed'], 'reviewed'],
    'approved by me' => [fn () => PullRequest::factory()->reviewedBy('robin')->create(), ['isReviewed'], 'reviewed'],
    'a draft' => [fn () => PullRequest::factory()->draft()->asking('robin')->create(), ['isAsked'], 'asked'],
    'my own' => [fn () => PullRequest::factory()->create(['author_login' => 'robin']), ['isMine'], 'to-self-review'],
    'my own after a self-review' => [fn () => PullRequest::factory()->reviewedBy('robin', 'commented')->create(['author_login' => 'robin']), ['isMine'], 'ask-reviewer'],
    'my own with new commits' => [fn () => PullRequest::factory()->reviewedBy('robin', 'commented', 'old')->create(['author_login' => 'robin']), ['isMine'], 'new-commits'],
    'my own that is approved' => [fn () => PullRequest::factory()->reviewedBy('noor')->create(['author_login' => 'robin']), ['isMine'], 'ready'],
    'my own with changes requested' => [fn () => PullRequest::factory()->reviewedBy('noor', 'changes_requested')->create(['author_login' => 'robin']), ['isMine'], 'changes-requested'],
    'my own that waits' => [fn () => PullRequest::factory()->reviewedBy('robin', 'commented')->asking('noor')->create(['author_login' => 'robin']), ['isMine'], 'waiting'],
]);

it('brings a reviewed pull request back after new commits unless it was approved', function (string $state, bool $comesBack): void {
    $pullRequest = PullRequest::factory()->reviewedBy('robin', $state, 'old', commits: 2)->create(['commits' => 4]);

    expect(listedReviewRow($pullRequest)['isAsked'])->toBe($comesBack)
        ->and(listedReviewRow($pullRequest)['since'])->toBe('2 new commits since your review');

    $pullRequest->update(['requested_reviewers' => ['robin']]);

    expect(listedReviewRow($pullRequest)['isAsked'])->toBeTrue()
        ->and(ReviewListData::countFor($this->me))->toBe(1);
})->with([['approved', false], ['commented', true], ['changes_requested', true]]);

it('says what the list says about a pull request', function (): void {
    User::factory()->withGitHub(2, 'noor')->create(['name' => 'Noor Sand']);
    $pullRequest = PullRequest::factory()->reviewedBy('noor')->asking('robin')->create(['author_login' => 'noor-bot', 'unsent_comments' => ['robin' => 2, 'ida' => 9]]);
    $review = PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => $pullRequest->number]);

    expect(listedReviewRow($pullRequest))->toMatchArray(['approvedBy' => ['Noor Sand'], 'unsentComments' => 2, 'yakReview' => 'ok']);

    PrReviewFinding::factory()->create(['repo' => 'acme/api', 'pr_number' => $pullRequest->number, 'pr_review_id' => $review->id]);

    expect(listedReviewRow($pullRequest)['yakReview'])->toBe('notes');
});

it('shows no verdict of a review that Yak withdrew', function (): void {
    $pullRequest = PullRequest::factory()->asking('robin')->create();
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => $pullRequest->number, 'dismissed_at' => now()]);

    expect(listedReviewRow($pullRequest)['yakReview'])->toBe('none');
});

it('counts the reviews and findings of Yak that the review page counts', function (Closure $change, string $mark): void {
    $pullRequest = PullRequest::factory()->asking('robin')->create();
    $of = ['repo' => 'acme/api', 'pr_number' => $pullRequest->number, 'pr_url' => $pullRequest->url];
    $review = PrReview::factory()->create([...$of, 'review_scope' => 'full', 'verdict' => 'Approve']);
    $finding = PrReviewFinding::factory()->create([...$of, 'pr_review_id' => $review->id, 'resolution_status' => null]);
    expect(listedReviewRow($pullRequest)['yakReview'])->toBe('notes');

    $change($of, $review, $finding);

    expect(listedReviewRow($pullRequest)['yakReview'])->toBe($mark);
})->with([
    'the only review was dismissed' => [fn (array $of, PrReview $review) => $review->update(['dismissed_at' => now()]), 'none'],
    'a later review of everything found nothing' => [fn (array $of) => PrReview::factory()->create([...$of, 'review_scope' => 'full', 'verdict' => 'Approve']), 'ok'],
    'a later review read only the new commits' => [fn (array $of) => PrReview::factory()->create([...$of, 'review_scope' => 'incremental', 'verdict' => 'Approve']), 'notes'],
    'the person called it no problem' => [fn (array $of, PrReview $review, PrReviewFinding $finding) => PrReviewRating::factory()->create(['user_id' => test()->me->id, 'pr_review_finding_id' => $finding->id, 'value' => 'down']), 'ok'],
]);

it('leaves out a closed pull request and a repository that the person cannot open', function (): void {
    askGitHubWhoOpensRepositories();
    PullRequest::factory()->asking('robin')->create(['state' => 'merged']);
    Repository::factory()->create(['slug' => 'acme/secret', 'pull_requests_synced_at' => now()]);
    PullRequest::factory()->asking('robin')->create(['repo' => 'acme/secret']);
    $mine = PullRequest::factory()->asking('robin')->create();
    Repository::query()->withoutVisibilityScope()->where('slug', 'acme/api')->sole()->people()->create(['github_id' => 1, 'permission' => 'read']);
    Repository::query()->withoutVisibilityScope()->where('slug', 'acme/api')->update(['people_read_at' => now()]);

    expect(array_column(ReviewListData::for($this->me)['rows'], 'id'))->toBe([$mine->id])
        ->and(ReviewListData::countFor($this->me))->toBe(1);

    $this->actingAs($this->me)->get('/reviews/acme/secret/' . PullRequest::query()->withoutGlobalScopes()->where('repo', 'acme/secret')->value('number'))->assertNotFound();
});

it('shows the page without asking GitHub and reads an unread repository in a job', function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    Repository::factory()->create(['slug' => 'acme/new']);

    $this->actingAs($this->me)->get('/reviews')->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Reviews/Index')
        ->where('reviewList.state', 'loading')
        ->missing('reviewCount'));

    Queue::assertPushed(SyncRepositoryPullRequestsJob::class, 1);
});

it('says when GitHub did not answer and tries again', function (): void {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'acme/new']);
    Cache::put(PullRequestSync::failedKey($repository), true);

    expect(ReviewListData::for($this->me)['state'])->toBe('unreachable');

    $this->actingAs($this->me)->post('/reviews/sync')->assertRedirect();

    Queue::assertPushed(SyncRepositoryPullRequestsJob::class);
    expect(ReviewListData::for($this->me)['state'])->toBe('loading');
});

it('asks a person without GitHub to connect it', function (): void {
    expect(ReviewListData::for(User::factory()->create())['state'])->toBe('not_connected');
});

it('saves and removes a view of the person', function (): void {
    $view = ['name' => 'Drafts', 'view' => 'all', 'filters' => ['state' => ['draft']], 'group' => 'repo', 'order' => 'newest'];

    $this->actingAs($this->me)->post('/reviews/views', $view)->assertSessionHasNoErrors();
    $saved = $this->me->refresh()->review_list_views;

    expect($saved)->toHaveCount(1)->and($saved[0])->toMatchArray($view);

    $this->actingAs($this->me)->delete("/reviews/views/{$saved[0]['id']}");

    expect($this->me->refresh()->review_list_views)->toBe([]);
});

it('keeps a saved view on its repository when the repository is renamed', function (): void {
    $this->me->forceFill(['review_list_views' => [['id' => 'a', 'name' => 'Mine', 'view' => 'all', 'filters' => ['repo' => ['acme/api', 'other']], 'group' => 'step', 'order' => 'oldest']]])->save();

    app(RenameRepositorySlug::class)->handle(Repository::query()->where('slug', 'acme/api')->sole(), 'acme/core');

    expect($this->me->refresh()->review_list_views[0]['filters']['repo'])->toBe(['acme/core', 'other']);
});

it('counts for a page and not for an image that the page loads', function (string $accept, bool $counts): void {
    PullRequest::factory()->asking('robin')->create();
    // The page queues a job that counts unsent comments, and that one reads the pull requests too.
    Queue::fake();
    DB::enableQueryLog();

    $this->actingAs($this->me)->get(route('reviews'), ['Accept' => $accept]);
    $reads = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'pull_requests`') || str_contains($query['query'], 'pull_requests"'))->count();

    expect($reads > 1)->toBe($counts);
})->with([['text/html,application/xhtml+xml', true], ['image/avif,image/webp,*/*', false]]);

it('gives the phone drawer its counts on the list', function (): void {
    $this->actingAs($this->me)->get(route('reviews'))->assertInertia(fn (AssertableInertia $page) => $page->whereNot('operationsPanel', null));
});

it('reads who can open the repositories again on "Try again" after that failed', function (): void {
    Queue::fake();
    Cache::put(RepositoryPeople::FAILED_KEY, true);

    $this->actingAs($this->me)->post(route('reviews.sync'))->assertRedirect();

    Queue::assertPushed(SyncRepositoryPeopleJob::class);
    expect(Cache::has(RepositoryPeople::FAILED_KEY))->toBeFalse();
});

it('forgets the pull requests of a repository that is deleted', function (): void {
    PullRequest::factory()->create(['repo' => 'acme/api']);

    Repository::query()->where('slug', 'acme/api')->sole()->delete();

    expect(PullRequest::query()->count())->toBe(0);
});

it('tries every repository again, also after one that had not failed', function (): void {
    Queue::fake();
    Repository::query()->where('slug', 'acme/api')->update(['pull_requests_synced_at' => null]);
    $failed = Repository::factory()->create(['slug' => 'acme/web']);
    Cache::put(PullRequestSync::failedKey($failed), true);

    $this->actingAs($this->me)->post(route('reviews.sync'))->assertRedirect();

    expect(Cache::has(PullRequestSync::failedKey($failed)))->toBeFalse();
    Queue::assertPushed(SyncRepositoryPullRequestsJob::class, 2);
});
