<?php

use App\Events\PullRequestsChanged;
use App\Events\RemoteDataChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Resources\ReviewListData;
use App\Jobs\Reviews\MergeReviewedPullRequestJob;
use App\Jobs\Reviews\SubmitReviewJob;
use App\Jobs\Reviews\SyncPullRequestJob;
use App\Models\ActionRun;
use App\Models\PullRequest;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Reviews\PullRequestSync;
use App\Services\Reviews\ReviewQueue;
use App\Services\Threads\PullRequests\PullRequestMerger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeReviewGitHub;

/*
 * What a person does on the review page shows in the reviews list and its number at once, for a pull request that no
 * thread has. The sync queue runs each job at once.
 */
beforeEach(function (): void {
    config(['yak.channels.github.app_bot_login_override' => 'yak[bot]']);
    $this->head = str_repeat('a', 40);
    $this->jane = User::factory()->withGitHub(4242, 'Jane')->create(['github_access_token' => 'gho_jane']);
    $this->ida = User::factory()->withGitHub(4243, 'ida')->create(['github_access_token' => 'gho_ida']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pull_requests_synced_at' => now()]);
    $this->github = FakeReviewGitHub::start($this->head);
    $this->pull = PullRequest::factory()->asking('jane')->create(['number' => 7, 'head_sha' => $this->head, 'opened_at' => now()->subDays(3)]);
    $this->actingAs($this->jane);
});

function listRow(User $person): ?array
{
    return collect(ReviewListData::for($person)['rows'])->firstWhere('number', 7);
}

function draftCommentAs(User $person, string $place, string $body, ?string $id = null): string
{
    $id ??= (string) Str::uuid();
    test()->actingAs($person)->putJson(route('reviews.comments.save', ['acme/api', 7, $id]), ['place' => $place, 'body' => $body, 'head_sha' => test()->head])->assertOk();

    return $id;
}

/** @return array<string, mixed> */
function reviewPageProps(string $only): array
{
    return test()->get(route('reviews.show', ['acme/api', 7]), reviewPagePartial($only))->assertOk()->json('props');
}

/** @return array<string, string> */
function reviewPagePartial(string $only): array
{
    return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()), 'X-Inertia-Partial-Component' => 'Reviews/Show', 'X-Inertia-Partial-Data' => $only];
}

it('takes a pull request off the list and the number as soon as its review is sent', function (): void {
    $later = PullRequest::factory()->asking('jane')->create(['title' => 'Later', 'opened_at' => now()->subDay()]);
    PullRequest::factory()->create(['title' => 'Made by Yak for Jane', 'author_login' => 'yak', 'assignees' => ['jane'], 'opened_at' => now()->subDays(2), 'number' => 200]);
    $this->get(route('reviews.show', ['acme/api', 7]))->assertOk();

    expect(ReviewListData::countFor($this->jane))->toBe(3)
        ->and(reviewPageProps('next')['next'])->toBe(['title' => 'Made by Yak for Jane', 'repo' => 'api', 'number' => 200, 'url' => '/reviews/acme/api/200']);

    $this->postJson(route('reviews.submit', ['acme/api', 7]), ['event' => 'COMMENT', 'message' => 'Which day?', 'head_sha' => $this->head])->assertStatus(202);

    expect(listRow($this->jane))->toMatchArray(['isAsked' => false, 'isReviewed' => true, 'since' => 'You reviewed it before'])
        ->and(ReviewListData::countFor($this->jane))->toBe(2)
        ->and($later->refresh()->requested_reviewers)->toBe(['jane']);
});

it('has sent a review before it reads the list, and reads the list later when GitHub does not answer', function (): void {
    Queue::fake([SyncPullRequestJob::class]);
    $kind = SubmitReviewJob::kindFor($this->repository->id, 7);
    $whileReading = null;
    $this->mock(PullRequestSync::class)->shouldReceive('sync')->once()->andReturnUsing(function () use ($kind, &$whileReading): never {
        $whileReading = ActionRun::query()->where('kind', $kind)->sole()->status;

        throw new RuntimeException('GitHub did not answer.');
    });

    $this->postJson(route('reviews.submit', ['acme/api', 7]), ['event' => 'COMMENT', 'message' => 'Which day?', 'head_sha' => $this->head])->assertStatus(202);

    expect([$whileReading, ActionRun::query()->where('kind', $kind)->sole()->status])->toBe(['done', 'done']);
    Queue::assertPushed(SyncPullRequestJob::class, 1);
});

it('counts what waits for a reviewer by the rules of the list, in the repositories they can open', function (): void {
    askGitHubWhoOpensRepositories();
    PullRequest::factory()->reviewedBy('ida', 'commented', 'old')->create();
    PullRequest::factory()->reviewedBy('ida', 'approved', 'old')->create();
    Repository::factory()->create(['slug' => 'acme/secret']);
    PullRequest::factory()->asking('ida')->create(['repo' => 'acme/secret', 'opened_at' => now()->subYear()]);

    foreach ([4242, 4243] as $githubId) {
        $this->repository->people()->create(['github_id' => $githubId, 'permission' => 'read']);
    }

    $this->repository->update(['people_read_at' => now()]);

    expect(array_column(ReviewQueue::reviewers($this->jane, $this->repository, ['Jane']), 'waitingReviews', 'login'))->toBe(['ida' => 1])
        ->and(ReviewListData::countFor($this->ida))->toBe(1)
        ->and(ReviewQueue::next($this->ida, $this->repository, 7)['repo'])->toBe('api');
});

it('counts an answer a person turned into a comment as not sent, for that person only', function (): void {
    // The page saves it like any comment. An answer about the whole pull request has no line, so it waits in Yak.
    $this->putJson(route('reviews.comments.save', ['acme/api', 7, (string) Str::uuid()]), ['place' => 'all', 'body' => 'The export leaves out archived invoices.', 'is_kept' => true])->assertOk();

    expect(listRow($this->jane)['unsentComments'])->toBe(1)
        ->and(listRow($this->ida)['unsentComments'])->toBe(0)
        ->and($this->github->mutations)->toBe([]);
});

it('reads how busy the reviewers are with the same queries for one person and for many', function (): void {
    askGitHubWhoOpensRepositories();
    $this->repository->update(['people_read_at' => now()]);
    $queries = function (string $login, int $githubId): int {
        User::factory()->withGitHub($githubId, $login)->create();
        $this->repository->people()->create(['github_id' => $githubId, 'permission' => 'read']);
        PullRequest::factory()->asking($login)->create();
        app(RepositoryPeople::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $reviewers = ReviewQueue::reviewers($this->jane, $this->repository, ['Jane']);

        expect(array_column($reviewers, 'waitingReviews', 'login')[$login])->toBe(1);

        return count(DB::getQueryLog());
    };

    // The first call also reads what the process then remembers, such as the token of the app.
    $queries('eve', 1);
    $two = $queries('ben', 2);

    expect($queries('ada', 3))->toBe($two);
});

it('shows each person only their own comments that are not sent', function (): void {
    draftCommentAs($this->jane, 'code:app/Exports/InvoiceExport.php:RIGHT:4', 'One');
    $kept = draftCommentAs($this->jane, 'pr:3', 'Two');
    draftCommentAs($this->ida, 'code:app/Exports/InvoiceExport.php:RIGHT:9', 'Of Ida');

    expect(listRow($this->jane)['unsentComments'])->toBe(2)
        ->and(listRow($this->ida)['unsentComments'])->toBe(1)
        ->and($this->pull->refresh()->toArray())->not->toHaveKey('unsent_comments');

    $this->actingAs($this->jane)->deleteJson(route('reviews.comments.delete', ['acme/api', 7, $kept]))->assertOk();

    expect(listRow($this->jane)['unsentComments'])->toBe(1);

    $this->postJson(route('reviews.submit', ['acme/api', 7]), ['event' => 'COMMENT', 'head_sha' => $this->head])->assertStatus(202);

    expect(listRow($this->jane)['unsentComments'])->toBe(0)
        ->and(listRow($this->ida)['unsentComments'])->toBe(1);
});

it('follows comments that a person writes and sends on GitHub', function (): void {
    draftCommentAs($this->jane, 'pr:3', 'Only in Yak');
    $comment = fn (string $id): array => ['id' => $id, 'path' => 'a.php', 'side' => 'RIGHT', 'line' => 1, 'startLine' => null, 'body' => 'On GitHub'];
    $this->github->ask('jane')->pending = ['id' => 'PRR_theirs', 'comments' => [$comment('PRRC_a'), $comment('PRRC_b')]];
    $this->travel(2)->minutes();
    Event::fake([PullRequestsChanged::class, RemoteDataChanged::class]);
    $this->get(route('reviews'))->assertOk();

    expect(listRow($this->jane)['unsentComments'])->toBe(3);
    Event::assertDispatched(fn (PullRequestsChanged $event): bool => $event->userId === $this->jane->id && $event->props === ['reviewList']);
    // Every other open page of the person listens to this one, and loads all it has when it names none of its props.
    Event::assertNotDispatched(fn (RemoteDataChanged $event): bool => array_intersect($event->props, ['reviewList', 'reviewCount']) !== [] || $event->props === []);

    $this->github->sendOnGitHub('jane');
    $this->travel(10)->seconds();
    SyncPullRequestJob::dispatch($this->repository->id, 7);

    expect(listRow($this->jane)['unsentComments'])->toBe(1);
});

it('reads only the pull request that a delivery is about for unsent comments', function (): void {
    PullRequest::factory()->asking('jane')->create(['number' => 8, 'head_sha' => $this->head]);
    draftCommentAs($this->jane, 'pr:3', 'Only in Yak');
    $this->travel(2)->minutes();

    SyncPullRequestJob::dispatch($this->repository->id, 7);

    $queries = Http::recorded()->map(fn (array $pair): string => (string) ($pair[0]['query'] ?? ''))->filter(fn (string $query): bool => str_contains($query, 'repository0:'));
    expect($queries)->not->toBeEmpty()
        ->and($queries->implode(' '))->toContain('pull7:')->not->toContain('pull8:');
});

it('groups an own pull request by the self-review of the page', function (): void {
    $this->github->pull = [...$this->github->pull, 'viewerDidAuthor' => true, 'author' => ['__typename' => 'User', 'login' => 'Jane', 'name' => 'Jane', 'avatarUrl' => null], 'reviewRequests' => ['nodes' => []]];
    $this->pull->update(['author_login' => 'jane', 'requested_reviewers' => []]);
    $this->get(route('reviews.show', ['acme/api', 7]))->assertOk();
    draftCommentAs($this->jane, 'pr:3', 'For me');

    expect(listRow($this->jane))->toMatchArray(['step' => 'to-self-review', 'unsentComments' => 1]);

    $this->postJson(route('reviews.self-review', ['acme/api', 7]), ['head_sha' => $this->head])->assertOk();

    expect(listRow($this->jane))->toMatchArray(['step' => 'ask-reviewer', 'unsentComments' => 0]);

    $this->pull->refresh()->update(['head_sha' => str_repeat('b', 40)]);

    expect(listRow($this->jane)['step'])->toBe('new-commits');

    // The page can know a commit before the list does.
    $this->postJson(route('reviews.self-review', ['acme/api', 7]), ['head_sha' => $this->head])->assertOk();

    expect(listRow($this->jane)['step'])->toBe('ask-reviewer');
});

it('takes a merged pull request off the list at once', function (): void {
    $this->mock(PullRequestMerger::class)->shouldReceive('attempt')->andReturnUsing(function (): array {
        $this->github->pull['state'] = 'MERGED';

        return ['outcome' => 'merged', 'method' => 'squash'];
    });

    $this->postJson(route('reviews.merge', ['acme/api', 7]), ['head_sha' => $this->head])->assertStatus(202);

    expect(listRow($this->jane))->toBeNull()
        ->and(ReviewListData::countFor($this->jane))->toBe(0)
        ->and(ActionRun::query()->where('kind', MergeReviewedPullRequestJob::kindFor($this->repository->id, 7))->sole()->status)->toBe('done');
});
