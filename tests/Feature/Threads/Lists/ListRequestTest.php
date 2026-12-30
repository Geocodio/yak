<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadSource;
use App\Enums\TurnState;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadListView;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

function listsPullRequestThread(User $user, int $number, array $repository = [], array $thread = []): Thread
{
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, ...$thread]);
    ThreadRepository::factory()->withPullRequest($number)->create(['thread_id' => $thread->id, 'pull_request_head_sha' => 'head1', ...$repository]);

    return $thread;
}

it('turns guests away from the list, the new thread form and seen', function () {
    $this->get(route('threads.list'))->assertRedirect(route('login'));
    $this->getJson(route('threads.new.form'))->assertUnauthorized();
    $this->postJson(route('threads.seen', 1))->assertUnauthorized();
});

it('lists my threads by default and every visible one for everyone, never a private thread of somebody else', function () {
    $user = User::factory()->create();
    $owner = User::factory()->create();
    $mine = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $theirs = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $private = Thread::factory()->private($owner)->create(['created_by_user_id' => $owner->id]);
    Thread::factory()->child($private)->create();
    $shared = Thread::factory()->private($owner)->create(['created_by_user_id' => $owner->id]);
    ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $user->id]);

    $this->actingAs($user)->getJson(route('threads.list'))->assertOk()->assertJsonCount(1, 'threads')->assertJsonPath('threads.0.id', $mine->public_id);

    $everyone = $this->getJson(route('threads.list', ['filter' => 'everyone']))->assertOk();

    expect(array_column($everyone->json('threads'), 'id'))->toEqualCanonicalizing([$mine->public_id, $theirs->public_id, $shared->public_id]);
});

it('leaves out a thread whose repository the viewer cannot open on GitHub', function () {
    $repositories = [Repository::factory()->create(['slug' => 'acme/open']), Repository::factory()->create(['slug' => 'acme/closed'])];
    askGitHubWhoOpensRepositories();
    $user = User::factory()->create();
    letOpen($repositories[0], RepositoryPermission::Write, $user);
    letOpen($repositories[1], RepositoryPermission::Write, User::factory()->create());
    $open = Thread::factory()->create(['repo' => 'acme/open', 'created_by_user_id' => $user->id]);
    Thread::factory()->create(['repo' => 'acme/closed', 'created_by_user_id' => $user->id]);

    $list = ThreadList::for($user->refresh(), ThreadListFilter::Everyone);

    expect(array_column($list['threads'], 'id'))->toBe([$open->public_id])
        ->and($list['facets']['repos'])->toBe([['key' => 'acme/open', 'count' => 1, 'workingCount' => 0]]);
});

it('neither lists nor counts a private thread the viewer worked in and is no longer shared with', function () {
    $user = User::factory()->create(['github_login' => 'alex']);
    $owner = User::factory()->create();
    $thread = listsPullRequestThread($owner, 1, [], ['visibility' => 'private', 'owner_user_id' => $owner->id]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $user->id]);

    $list = ThreadList::for($user);

    expect($list['threads'])->toBe([])
        ->and($list['needsYou'])->toBe([])
        ->and($list['reviewCount'])->toBe(0)
        ->and($list['hasAnyThreads'])->toBeFalse();
});

it('rejects filters it does not know with 422', function (array $query) {
    $this->actingAs(User::factory()->create())->getJson(route('threads.list', $query))->assertUnprocessable();
})->with([
    'an unknown tab' => [['filter' => 'bogus']],
    'sources as a string' => [['sources' => 'slack']],
    'starters as a string' => [['starters' => 'yak']],
    'repos as a string' => [['repos' => 'acme/yak']],
]);

it('lists what Yak started, and keeps the new thread form data at an address of its own', function () {
    $user = User::factory()->create();
    $repository = Repository::factory()->create(['is_active' => true]);
    Thread::factory()->create(['created_by_user_id' => null, 'title' => 'From Sentry']);

    $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'yak']))
        ->assertOk()
        ->assertJsonPath('threads.0.title', 'From Sentry')
        ->assertJsonPath('hasAnyThreads', true);
    $this->getJson(route('threads.new.form'))
        ->assertOk()
        ->assertJsonPath('repos.0.slug', $repository->slug)
        ->assertJsonPath('hasLinear', false)
        ->assertJsonStructure(['repos', 'picker' => ['accounts', 'defaultsByRepo', 'models'], 'defaultRepo', 'defaultVisibility', 'lastPicks']);
    $this->withoutVite()->get(route('threads.log'))->assertInertia(fn ($page) => $page->missing('newThread'));
});

it('narrows by source and starter together, and lists nothing for an unknown source', function () {
    $user = User::factory()->create();
    $thread = fn (ThreadSource $source, string $starter) => Thread::factory()->create(['source' => $source, 'created_by_user_id' => null, 'starter_name' => $starter]);
    $match = $thread(ThreadSource::Slack, 'Jane: Doe');
    $thread(ThreadSource::Slack, 'Other');
    $thread(ThreadSource::Linear, 'Jane: Doe');

    $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'everyone', 'sources' => ['slack'], 'starters' => ['name:Jane: Doe']]))
        ->assertOk()
        ->assertJsonCount(1, 'threads')
        ->assertJsonPath('threads.0.id', $match->public_id)
        ->assertJsonStructure(['facets' => ['sources', 'starters']]);
    $this->getJson(route('threads.list', ['filter' => 'everyone', 'sources' => ['nope']]))->assertOk()->assertJsonCount(0, 'threads');
});

it('narrows by repository, counts each one, and keeps a picked repository without threads', function () {
    $user = User::factory()->create();
    $yak = Thread::factory()->create(['repo' => 'acme/yak', 'created_by_user_id' => null]);
    Thread::factory()->count(2)->create(['repo' => 'acme/docs', 'created_by_user_id' => null]);

    $response = $this->actingAs($user)->getJson(route('threads.list', ['filter' => 'everyone', 'repos' => ['acme/yak']]))
        ->assertOk()
        ->assertJsonCount(1, 'threads')
        ->assertJsonPath('threads.0.id', $yak->public_id);
    expect(array_column($response->json('facets.repos'), 'count', 'key'))->toBe(['acme/docs' => 2, 'acme/yak' => 1]);

    $this->getJson(route('threads.list', ['filter' => 'everyone', 'repos' => ['acme/gone']]))
        ->assertJsonCount(0, 'threads')
        ->assertJsonFragment(['key' => 'acme/gone', 'count' => 0, 'workingCount' => 0]);
});

it('searches titles without case, with percent and underscore taken literally', function () {
    $user = User::factory()->create();
    foreach (['Raise LIMIT to 100%_', 'Raise limit to 1000', 'Other'] as $title) {
        Thread::factory()->create(['created_by_user_id' => $user->id, 'title' => $title]);
    }
    $titles = fn (string $search): array => array_column(ThreadList::for($user, ThreadListFilter::Everyone, $search)['threads'], 'title');

    expect($titles('limit'))->toEqualCanonicalizing(['Raise LIMIT to 100%_', 'Raise limit to 1000'])
        ->and($titles('100%_'))->toBe(['Raise LIMIT to 100%_']);
});

it('finds a thread by its pull request number, also through a sub-thread', function () {
    $user = User::factory()->create();
    listsPullRequestThread($user, 695, [], ['title' => 'Direct']);
    $parent = Thread::factory()->create(['created_by_user_id' => $user->id, 'title' => 'Parent']);
    ThreadRepository::factory()->withPullRequest(695)->create(['thread_id' => Thread::factory()->child($parent)->create()->id]);
    listsPullRequestThread($user, 696, [], ['title' => 'Other']);

    foreach (['695', '#695'] as $search) {
        expect(array_column(ThreadList::for($user, ThreadListFilter::Everyone, $search)['threads'], 'title'))->toEqualCanonicalizing(['Direct', 'Parent']);
    }
});

it('groups the review tab by review state and counts what waits for the viewer, whatever is searched', function () {
    $user = User::factory()->create(['github_login' => 'alex']);
    $reviews = fn (string $state): array => ['pull_request_reviews' => ['alex' => ['state' => $state, 'commitSha' => 'head1']]];
    $backToYou = listsPullRequestThread($user, 1, $reviews('commented'), ['title' => 'Alpha']);
    $notReviewed = listsPullRequestThread($user, 2);
    $approved = listsPullRequestThread($user, 3, $reviews('approved'));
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

    expect(ThreadList::for($user, ThreadListFilter::Mine, 'Alpha')['reviewCount'])->toBe(2)
        ->and(ThreadList::for($user, ThreadListFilter::Review, 'Alpha')['reviewCount'])->toBe(2)
        ->and(ThreadList::for($user, withReviewCount: false)['reviewCount'])->toBe(0);
});

it('asks a viewer without a GitHub login to link it on the review tab', function () {
    $user = User::factory()->create(['github_login' => null]);
    listsPullRequestThread($user, 1);

    $list = ThreadList::for($user, ThreadListFilter::Review);

    expect($list['review'])->toBe(['needsGitHubLink' => true, 'backToYou' => [], 'notReviewed' => [], 'withYak' => [], 'approved' => []]);
});

it('counts a queued turn as with Yak on the review tab, not as a review to do', function () {
    $user = User::factory()->create(['github_login' => 'alex']);
    $thread = listsPullRequestThread($user, 1);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Pending]);

    $list = ThreadList::for($user, ThreadListFilter::Review);

    expect(array_column($list['review']['withYak'], 'id'))->toBe([$thread->public_id])
        ->and($list['review']['notReviewed'])->toBe([])
        ->and($list['reviewCount'])->toBe(0)
        ->and(ThreadList::for($user)['reviewCount'])->toBe(0);
});

it('offers delete on a private thread to its owner and to a person it is shared with', function () {
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $thread = Thread::factory()->private($owner)->create();
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $guest->id]);

    foreach ([$owner, $guest] as $person) {
        $row = collect(ThreadList::for($person, ThreadListFilter::Everyone)['threads'])->firstWhere('id', $thread->public_id);

        expect($row['canDelete'])->toBeTrue();
    }
});

it('answers the list without asking GitHub and queues the read of open pull requests', function () {
    Queue::fake();
    $user = User::factory()->withGitHub()->create();

    $this->actingAs($user)->getJson(route('threads.list'))->assertOk()->assertJsonPath('unthreadedPullRequests.items', []);

    Queue::assertPushed(RefreshRemoteReadJob::class);
});

// ThreadReviews reads the stored settings of each pull request's repository on its own, so that table is not counted.
it('asks the database the same number of times for one row and for several, apart from repository settings', function (ThreadListFilter $filter) {
    Queue::fake();
    $user = User::factory()->create(['github_login' => 'alex']);
    $add = function (int $number) use ($user, $filter): void {
        $slug = "acme/repo-{$number}";
        Repository::factory()->create(['slug' => $slug]);
        $creator = $filter === ThreadListFilter::Everyone ? User::factory()->create() : $user;
        $thread = listsPullRequestThread($creator, $number, ['repo' => $slug], ['repo' => $slug]);
        YakTask::factory()->create(['thread_id' => $thread->id]);
        Thread::factory()->child($thread)->create(['created_by_user_id' => User::factory()->create()->id]);
        ThreadListView::factory()->shared()->create(['repos' => [$slug]]);
    };
    $queries = function () use ($user, $filter): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $list = ThreadList::for($user, $filter, withSidebarExtras: true);
        ThreadListView::listFor($user);
        DB::disableQueryLog();
        expect($list['hasAnyThreads'])->toBeTrue();

        return count(array_filter(DB::getQueryLog(), fn (array $query): bool => ! str_contains($query['query'], 'repository_config_files')));
    };
    $add(1);
    $one = $queries();
    $add(2);
    $add(3);

    expect($queries())->toBe($one);
})->with(['mine' => ThreadListFilter::Mine, 'everyone' => ThreadListFilter::Everyone, 'review' => ThreadListFilter::Review]);
