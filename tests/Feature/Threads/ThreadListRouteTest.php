<?php

use App\Enums\ThreadListFilter;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\ThreadView;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\DB;

test('guests are redirected', function () {
    $this->get(route('threads.list'))->assertRedirect(route('login'));
    $this->postJson(route('threads.seen', 1))->assertUnauthorized();
});

test('returns the mine list by default', function () {
    $user = User::factory()->create();
    $mine = Thread::factory()->create(['created_by_user_id' => $user->id, 'title' => 'My thread']);
    Thread::factory()->create(['created_by_user_id' => User::factory()->create()->id, 'title' => 'Not mine']);

    $this->actingAs($user)->getJson(route('threads.list'))
        ->assertOk()
        ->assertJsonPath('threads.0.id', $mine->public_id)
        ->assertJsonCount(1, 'threads');
});

test('the everyone filter applies', function () {
    $user = User::factory()->create();
    Thread::factory()->create(['title' => 'Fix the cache']);
    Thread::factory()->create(['title' => 'Other work']);

    $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'everyone']))
        ->assertOk()
        ->assertJsonCount(2, 'threads');
});

test('rejects an unknown filter with 422', function () {
    $this->actingAs(User::factory()->create());

    $this->getJson(route('threads.list', ['filter' => 'bogus']))->assertUnprocessable();
});

test('seen creates then updates the view row', function () {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();

    $this->actingAs($user)->postJson(route('threads.seen', $thread))->assertNoContent();
    $first = ThreadView::query()->where('user_id', $user->id)->where('thread_id', $thread->id)->firstOrFail();

    $this->travel(5)->minutes();
    $this->postJson(route('threads.seen', $thread))->assertNoContent();

    expect(ThreadView::query()->count())->toBe(1)
        ->and(ThreadView::query()->firstOrFail()->last_seen_at->greaterThan($first->last_seen_at))->toBeTrue();
});

test('seen on a private thread of someone else answers 404 and creates no row', function () {
    $thread = Thread::factory()->private(User::factory()->create())->create();

    $this->actingAs(User::factory()->create())->postJson(route('threads.seen', $thread))->assertNotFound();

    expect(ThreadView::query()->count())->toBe(0);
});

test("list never includes another user's private thread", function () {
    $thread = Thread::factory()->private(User::factory()->create())->create();

    $this->actingAs(User::factory()->create())->getJson(route('threads.list', ['filter' => 'everyone']))
        ->assertOk()
        ->assertJsonMissing(['id' => $thread->public_id]);
});

test('the yak filter is accepted and the new thread data loads only on request', function () {
    $user = User::factory()->create();
    Thread::factory()->create(['created_by_user_id' => null, 'title' => 'From Sentry']);

    $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'yak']))
        ->assertOk()
        ->assertJsonPath('threads.0.title', 'From Sentry')
        ->assertJsonPath('hasAnyThreads', true);

    $this->actingAs($user)->get(route('threads.log'))
        ->assertInertia(fn ($page) => $page->missing('newThread'));
});

test('the new thread form has its data at an address of its own', function () {
    $user = User::factory()->create();
    $repository = Repository::factory()->create(['is_active' => true]);

    $this->getJson(route('threads.new.form'))->assertUnauthorized();
    $this->actingAs($user)->getJson(route('threads.new.form'))
        ->assertOk()
        ->assertJsonPath('repos.0.slug', $repository->slug)
        ->assertJsonPath('hasLinear', false)
        ->assertJsonStructure(['repos', 'picker' => ['accounts', 'defaultsByRepo', 'models'], 'defaultRepo', 'defaultVisibility', 'lastPicks']);
});

test('the thread list endpoint narrows by sources and starters', function () {
    $user = User::factory()->create();
    $match = Thread::factory()->create(['source' => ThreadSource::Slack, 'created_by_user_id' => null, 'starter_name' => 'Jane: Doe']);
    Thread::factory()->create(['source' => ThreadSource::Slack, 'created_by_user_id' => null, 'starter_name' => 'Other']);
    Thread::factory()->create(['source' => ThreadSource::Linear, 'created_by_user_id' => null, 'starter_name' => 'Jane: Doe']);

    $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'everyone', 'sources' => ['slack'], 'starters' => ['name:Jane: Doe']]))
        ->assertOk()
        ->assertJsonCount(1, 'threads')
        ->assertJsonPath('threads.0.id', $match->public_id)
        ->assertJsonStructure(['facets' => ['sources', 'starters']]);
});

test('an unknown source key returns an empty list, not the full list', function () {
    $user = User::factory()->create();
    Thread::factory()->create(['created_by_user_id' => $user->id]);

    $this->actingAs($user)->getJson(route('threads.list', ['sources' => ['nope']]))
        ->assertOk()
        ->assertJsonCount(0, 'threads');
});

test('sources must be an array of strings', function () {
    $this->actingAs(User::factory()->create());

    $this->getJson(route('threads.list', ['sources' => 'slack']))->assertUnprocessable();
    $this->getJson(route('threads.list', ['starters' => 'yak']))->assertUnprocessable();
});

test('the review filter groups threads by review state', function () {
    $user = User::factory()->create(['github_login' => 'alex']);
    $makeThread = function (array $repository) use ($user): Thread {
        $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
        ThreadRepository::factory()->create([
            'thread_id' => $thread->id,
            'pull_request_state' => 'open',
            'pull_request_number' => 1,
            'pull_request_head_sha' => 'head1',
            ...$repository,
        ]);

        return $thread;
    };
    $backToYou = $makeThread(['pull_request_reviews' => ['alex' => ['state' => 'commented', 'commitSha' => 'head1']]]);
    $notReviewed = $makeThread([]);
    $approved = $makeThread(['pull_request_reviews' => ['alex' => ['state' => 'approved', 'commitSha' => 'head1']]]);
    Thread::factory()->create(['created_by_user_id' => $user->id]);

    $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'review']))
        ->assertOk()
        ->assertJsonPath('reviewCount', 2)
        ->assertJsonPath('review.needsGitHubLink', false)
        ->assertJsonPath('review.backToYou.0.id', $backToYou->public_id)
        ->assertJsonPath('review.backToYou.0.review.state', 'back_to_you')
        ->assertJsonPath('review.notReviewed.0.id', $notReviewed->public_id)
        ->assertJsonPath('review.approved.0.id', $approved->public_id)
        ->assertJsonCount(0, 'review.withYak')
        ->assertJsonCount(0, 'threads');

    $this->getJson(route('threads.list'))->assertJsonPath('reviewCount', 2)->assertJsonMissingPath('review');
});

test('the review filter asks a viewer without a github login to link it', function () {
    $user = User::factory()->create(['github_login' => null]);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_state' => 'open', 'pull_request_number' => 1]);

    $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'review']))
        ->assertOk()
        ->assertJsonPath('review.needsGitHubLink', true)
        ->assertJsonCount(0, 'review.backToYou')
        ->assertJsonCount(0, 'review.notReviewed');
});

test('reviewCount ignores the search box on every filter', function () {
    $user = User::factory()->create(['github_login' => 'alex']);
    foreach (['Alpha work', 'Beta work'] as $title) {
        $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'title' => $title]);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_state' => 'open', 'pull_request_number' => 1]);
    }

    foreach (['mine', 'review'] as $filter) {
        $this->actingAs($user)->getJson(route('threads.list', ['filter' => $filter, 'search' => 'Alpha']))
            ->assertOk()
            ->assertJsonPath('reviewCount', 2);
    }
});

test('the review count adds only a few queries and builds no rows', function () {
    $user = User::factory()->create(['github_login' => 'alex']);
    $countQueries = function () use ($user): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($user)->getJson(route('threads.list'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::flushQueryLog();

        return $count;
    };
    foreach (range(1, 5) as $number) {
        $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_state' => 'merged', 'pull_request_number' => $number]);
    }
    $baseline = $countQueries();

    ThreadRepository::query()->update(['pull_request_state' => 'open']);
    $withOpenPullRequests = $countQueries();

    expect($withOpenPullRequests - $baseline)->toBeLessThanOrEqual(4);
});

test('every tab reads pull request data once for the viewer state, and callers can skip the review count', function () {
    $user = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_state' => 'open', 'pull_request_number' => 1]);
    $reviewQueries = function (callable $load): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $load();
        $count = count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'pull_request_reviews')));
        DB::flushQueryLog();

        return $count;
    };

    expect($reviewQueries(fn () => ThreadList::for($user, withReviewCount: false)))->toBeLessThanOrEqual(3)
        ->and($reviewQueries(fn () => ThreadList::for($user)))->toBeLessThanOrEqual(5)
        ->and($reviewQueries(fn () => ThreadList::for($user, ThreadListFilter::Review)))->toBeGreaterThanOrEqual(1);
    expect(ThreadList::for($user, withReviewCount: false)['reviewCount'])->toBe(0);
});

test('a queued turn counts as with yak in the review tab and not as a review count entry', function () {
    $user = User::factory()->create(['github_login' => 'alex']);
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_state' => 'open', 'pull_request_number' => 1]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Pending]);

    $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'review']))
        ->assertOk()
        ->assertJsonPath('review.withYak.0.id', $thread->public_id)
        ->assertJsonCount(0, 'review.notReviewed')
        ->assertJsonPath('reviewCount', 0);
    $this->getJson(route('threads.list'))->assertJsonPath('reviewCount', 0);
});

it('offers delete on a private root row to the owner and to a person it is shared with, who can both delete it', function () {
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    foreach ([$owner, $guest] as $person) {
        $row = collect(ThreadList::for($person, ThreadListFilter::Everyone)['threads'])->firstWhere('id', $thread->public_id);

        expect($row['canDelete'])->toBeTrue();
    }
});

test('the thread list endpoint narrows by repository and counts each repository with its working threads', function () {
    $user = User::factory()->create();
    $yak = Thread::factory()->create(['repo' => 'acme/yak', 'created_by_user_id' => null]);
    Thread::factory()->create(['repo' => 'acme/docs', 'created_by_user_id' => null]);
    Thread::factory()->create(['repo' => 'acme/docs', 'created_by_user_id' => null]);

    $response = $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'everyone', 'repos' => ['acme/yak']]))
        ->assertOk()
        ->assertJsonCount(1, 'threads')
        ->assertJsonPath('threads.0.id', $yak->public_id);

    expect(collect($response->json('facets.repos'))->keyBy('key')->map(fn (array $facet): int => $facet['count'])->all())
        ->toBe(['acme/docs' => 2, 'acme/yak' => 1]);
});

test('a picked repository without threads in the tab stays in the facets with count zero', function () {
    $user = User::factory()->create();
    Thread::factory()->create(['repo' => 'acme/yak', 'created_by_user_id' => $user->id]);

    $this->actingAs($user)->getJson(route('threads.list', ['repos' => ['acme/gone']]))
        ->assertOk()
        ->assertJsonCount(0, 'threads')
        ->assertJsonFragment(['key' => 'acme/gone', 'count' => 0, 'workingCount' => 0]);
});

test('repos must be an array of strings', function () {
    $this->actingAs(User::factory()->create());

    $this->getJson(route('threads.list', ['repos' => 'acme/yak']))->assertUnprocessable();
});

test('the thread list search finds a thread by its pull request number, also through a sub-thread', function () {
    $user = User::factory()->create();
    $author = User::factory()->create();
    $direct = Thread::factory()->create(['created_by_user_id' => $author->id, 'title' => 'Direct']);
    ThreadRepository::factory()->withPullRequest(695)->create(['thread_id' => $direct->id]);
    $parent = Thread::factory()->create(['created_by_user_id' => $author->id, 'title' => 'Parent']);
    $child = Thread::factory()->child($parent)->create(['created_by_user_id' => $author->id]);
    ThreadRepository::factory()->withPullRequest(695)->create(['thread_id' => $child->id]);
    $other = Thread::factory()->create(['created_by_user_id' => $author->id, 'title' => 'Other']);
    ThreadRepository::factory()->withPullRequest(696)->create(['thread_id' => $other->id]);

    foreach (['695', '#695'] as $search) {
        $titles = array_column(ThreadList::for($user, ThreadListFilter::Everyone, $search)['threads'], 'title');

        expect($titles)->toEqualCanonicalizing(['Direct', 'Parent']);
    }
});
