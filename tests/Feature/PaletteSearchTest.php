<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\GitHubInstallationToken;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ExistingWork\OpenWorkList;
use Database\Factories\ThreadFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->user = User::factory()->create();
});

function paletteSearch(string $query)
{
    return test()->actingAs(test()->user)->getJson(route('palette.search', ['query' => $query]));
}

/** @return list<string> */
function paletteThreadTitles(string $query): array
{
    return array_column(paletteSearch($query)->assertOk()->json('threads'), 'title');
}

test('guests are redirected to login', function () {
    $this->get(route('palette.search', ['query' => 'abc']))->assertRedirect(route('login'));
});

test('an empty or one-character query returns empty lists', function () {
    Thread::factory()->create(['title' => 'a thing']);

    foreach (['', 'a'] as $query) {
        paletteSearch($query)->assertOk()->assertExactJson(['threads' => [], 'repositories' => [], 'pullRequests' => [], 'gitHubPullRequests' => null, 'docs' => []]);
    }
});

test('finds threads by title, repository and branch, case-insensitive', function () {
    Thread::factory()->create(['title' => 'Fix Cache Bug', 'repo' => 'acme/one']);
    Thread::factory()->create(['title' => 'Unrelated', 'repo' => 'acme/Billing-Service']);
    Thread::factory()->create(['title' => 'Other', 'repo' => 'acme/two', 'branch' => 'feature/Login-Rework']);
    Thread::factory()->create(['title' => 'Nothing', 'repo' => 'acme/three']);

    expect(paletteThreadTitles('cache bug'))->toBe(['Fix Cache Bug'])
        ->and(paletteThreadTitles('BILLING'))->toBe(['Unrelated'])
        ->and(paletteThreadTitles('login-rework'))->toBe(['Other']);
});

test('includes closed threads and sub-threads, open ones first, then newest activity', function () {
    $oldOpen = Thread::factory()->create(['title' => 'zed old open', 'last_activity_at' => now()->subDays(3)]);
    Thread::factory()->closed()->create(['title' => 'zed closed', 'last_activity_at' => now()]);
    Thread::factory()->child($oldOpen)->create(['title' => 'zed sub', 'last_activity_at' => now()->subDay()]);

    $threads = paletteSearch('zed')->assertOk()->json('threads');

    expect(array_column($threads, 'title'))->toBe(['zed sub', 'zed old open', 'zed closed'])
        ->and(array_column($threads, 'status'))->toBe(['open', 'open', 'closed']);
});

test('never returns another user\'s private thread, its sub-thread, or its pull request, but returns one shared with the viewer', function () {
    $stranger = User::factory()->create();
    $hidden = Thread::factory()->private($stranger)->create(['title' => 'secret plan', 'public_id' => 'hdzhggy4']);
    Thread::factory()->child($hidden)->create(['title' => 'secret sub']);
    ThreadRepository::factory()->withPullRequest(4242)->create(['thread_id' => $hidden->id]);
    $shared = Thread::factory()->private($stranger)->create(['title' => 'secret shared']);
    ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $this->user->id]);

    // Hidden threads take no place in the list of ten.
    Thread::factory()->count(10)->private($stranger)->create(['title' => 'secret crowd', 'last_activity_at' => now()->addHour()]);

    expect(paletteThreadTitles('secret'))->toBe(['secret shared'])
        ->and(paletteThreadTitles('hdzhggy4'))->toBe([])
        ->and(paletteSearch('4242')->assertOk()->json('pullRequests'))->toBe([]);
});

test('treats %, _ and ! as literal characters', function () {
    Thread::factory()->create(['title' => '100% done']);
    Thread::factory()->create(['title' => '1000 done']);
    Thread::factory()->create(['title' => 'a_b']);
    Thread::factory()->create(['title' => 'axb']);
    Thread::factory()->create(['title' => 'wow!']);
    Thread::factory()->create(['title' => 'wowx']);

    expect(paletteThreadTitles('100%'))->toBe(['100% done'])
        ->and(paletteThreadTitles('a_b'))->toBe(['a_b'])
        ->and(paletteThreadTitles('wow!'))->toBe(['wow!']);
});

test('previewUrl is set for ready and sandbox_asleep previews and null for no_manifest and closed', function () {
    $ready = Thread::factory()->paused()->create(['title' => 'pv ready', 'sandbox_state' => 'running', 'preview_hostname' => 't-ready.yak.test']);
    Cache::put("thread-preview:state:{$ready->id}", 'ready');
    Thread::factory()->paused()->create(['title' => 'pv asleep', 'preview_hostname' => 't-asleep.yak.test']);
    $noManifest = Thread::factory()->paused()->create(['title' => 'pv nomanifest', 'sandbox_state' => 'running', 'preview_hostname' => 't-none.yak.test']);
    Cache::put("thread-preview:state:{$noManifest->id}", 'no_manifest');
    Thread::factory()->paused()->closed()->create(['title' => 'pv closed', 'preview_hostname' => 't-closed.yak.test']);

    $urls = collect(paletteSearch('pv ')->assertOk()->json('threads'))->pluck('previewUrl', 'title');

    expect($urls['pv ready'])->toBe('https://t-ready.yak.test/')
        ->and($urls['pv asleep'])->toBe('https://t-asleep.yak.test/')
        ->and($urls['pv nomanifest'])->toBeNull()
        ->and($urls['pv closed'])->toBeNull();
});

test('finds a repository by name', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/zebra-api', 'name' => 'Zebra API']);
    Repository::factory()->create(['slug' => 'acme/other', 'name' => 'Other']);

    paletteSearch('zebra')->assertOk()->assertJsonCount(1, 'repositories')->assertJsonPath('repositories.0', [
        'slug' => 'acme/zebra-api',
        'name' => 'Zebra API',
        'url' => route('repos.edit', $repository),
        'githubUrl' => $repository->githubUrl(),
        'isActive' => true,
    ]);
});

test('finds a thread pull request and a reviewed pull request by number, with and without #', function () {
    $thread = Thread::factory()->create(['title' => 'Quokka importer', 'repo' => 'acme/widgets']);
    ThreadRepository::factory()->withPullRequest(777)->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets']);
    ThreadRepository::factory()->withPullRequest(778)->create(['thread_id' => $thread->id, 'repo' => 'acme/second']);
    Repository::factory()->create(['slug' => 'acme/api']);
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 888]);
    PrReview::factory()->create(['repo' => 'acme/api', 'pr_number' => 888, 'github_review_id' => 5550001]);

    foreach (['777', '#777'] as $query) {
        paletteSearch($query)->assertOk()->assertJsonCount(1, 'pullRequests')->assertJsonPath('pullRequests.0', [
            'number' => 777,
            'title' => 'Quokka importer',
            'repo' => 'acme/widgets',
            'url' => 'https://github.com/acme/widgets/pull/777',
            'threadId' => $thread->public_id,
            'reviewUrl' => null,
        ]);
    }

    foreach (['888', '#888'] as $query) {
        paletteSearch($query)->assertOk()->assertJsonCount(1, 'pullRequests')->assertJsonPath('pullRequests.0', [
            'number' => 888,
            'title' => 'acme/api #888',
            'repo' => 'acme/api',
            'url' => 'https://github.com/acme/api/pull/888',
            'threadId' => null,
            'reviewUrl' => route('reviews.show', ['acme/api', 888]),
        ]);
    }

    // By thread title there is one row for each repository of the thread.
    expect(array_column(paletteSearch('quokka')->assertOk()->json('pullRequests'), 'number', 'repo'))->toEqual(['acme/widgets' => 777, 'acme/second' => 778]);
});

test('caps each list at 10', function () {
    Thread::factory()->count(12)->create(['title' => 'cap thread']);
    foreach (range(1, 12) as $index) {
        Repository::factory()->create(['slug' => "cap/repo-{$index}", 'name' => "Cap {$index}"]);
        PrReview::factory()->create(['repo' => 'cap/repo', 'pr_number' => 9000 + $index, 'github_review_id' => 7000 + $index]);
    }

    $json = paletteSearch('cap')->assertOk()->json();

    expect($json['threads'])->toHaveCount(10)->and($json['repositories'])->toHaveCount(10);
    expect($json['pullRequests'])->toHaveCount(10);
});

test('runs a fixed number of queries for 10 thread rows', function (bool $areSubThreads) {
    config(['cache.default' => 'database']);
    Cache::forgetDriver('database');

    $count = function (int $rows) use ($areSubThreads): int {
        Thread::query()->delete();
        $parent = $areSubThreads ? Thread::factory()->create(['title' => 'main work']) : null;
        foreach (range(1, $rows) as $index) {
            $thread = Thread::factory()->paused()->when($parent !== null, fn (ThreadFactory $factory) => $factory->child($parent))->create(['title' => "perf {$index}", 'sandbox_state' => 'running', 'preview_hostname' => "t-perf{$index}.yak.test"]);
            Cache::put("thread-preview:state:{$thread->id}", 'ready');
            ThreadRepository::factory()->withPullRequest($index)->create(['thread_id' => $thread->id]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();
        $urls = collect(paletteSearch('perf')->assertOk()->json('threads'))->pluck('previewUrl');
        expect($urls)->toHaveCount($rows)->each->toStartWith('https://t-perf');
        // Telemetry reads its settings, and the shell reads the changelog, from the cache at their own pace.
        $queries = collect(DB::getQueryLog())->reject(fn (array $query): bool => str_contains((string) json_encode($query['bindings']), 'telemetry:directives') || str_contains((string) json_encode($query['bindings']), 'changelog:'))->count();
        DB::disableQueryLog();

        return $queries;
    };

    $one = $count(1);
    $ten = $count(10);

    expect($ten)->toBe($one);
})->with(['main threads' => false, 'sub-threads' => true]);

test('says where each thread stands, with the pull requests of an open and a closed thread', function () {
    $merged = Thread::factory()->create(['title' => 'stand merged']);
    ThreadRepository::factory()->withPullRequest(12)->create(['thread_id' => $merged->id, 'pull_request_state' => 'merged']);
    $parent = Thread::factory()->create(['title' => 'main work']);
    Thread::factory()->child($parent)->create(['title' => 'stand sub']);
    Thread::factory()->closed()->create(['title' => 'stand closed']);

    $rows = collect(paletteSearch('stand')->assertOk()->json('threads'))->pluck('listRow', 'title');

    expect($rows)->toHaveCount(3)
        ->and($rows['stand merged'])->toMatchArray(['status' => 'stopped', 'viewerState' => 'merged'])
        ->and($rows['stand merged']['pullRequests'][0])->toMatchArray(['number' => 12, 'state' => 'merged'])
        ->and($rows['stand sub']['viewerState'])->not->toBe('closed')
        ->and($rows['stand closed'])->toMatchArray(['status' => 'closed', 'viewerState' => 'closed'])
        ->and($rows['stand closed'])->not->toHaveKeys(['isPrivate', 'isShared']);
});

test('says why a thread failed', function () {
    $failed = Thread::factory()->create(['title' => 'broken import', 'created_by_user_id' => $this->user->id]);
    YakTask::factory()->create(['thread_id' => $failed->id, 'status' => TaskStatus::Failed, 'started_by_user_id' => $this->user->id, 'error_log' => 'The sandbox ran out of memory']);

    expect(paletteSearch('broken')->assertOk()->json('threads.0.listRow'))
        ->toMatchArray(['isFailed' => true, 'needsYouLabel' => 'Failed', 'needsYouDetail' => 'The sandbox ran out of memory']);
});

test('never returns the reviewed pull request of a thread the viewer cannot see', function () {
    $hidden = Thread::factory()->private(User::factory()->create())->create(['title' => 'hidden work']);
    ThreadRepository::factory()->withPullRequest(555)->create(['thread_id' => $hidden->id, 'repo' => 'acme/secret', 'pull_request_url' => 'https://github.com/acme/secret/pull/555']);
    PrReview::factory()->create(['repo' => 'acme/secret', 'pr_number' => 555]);
    PrReview::factory()->create(['repo' => 'acme/open', 'pr_number' => 556]);

    expect(paletteSearch('555')->assertOk()->json('pullRequests'))->toBe([])
        ->and(paletteSearch('acme/secret')->assertOk()->json('pullRequests'))->toBe([])
        ->and(paletteSearch('556')->assertOk()->json('pullRequests'))->toHaveCount(1);
});

test('a deleted thread is not found', function () {
    $thread = Thread::factory()->create(['title' => 'Zebra removal']);
    expect(paletteThreadTitles('zebra removal'))->toBe(['Zebra removal']);

    Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->delete();

    expect(paletteThreadTitles('zebra removal'))->toBe([]);
});

test('finds a thread by its id or a pasted thread address, ahead of other matches', function () {
    Thread::factory()->create(['title' => 'mentions hdzhggy4 in its title', 'last_activity_at' => now()]);
    Thread::factory()->create(['public_id' => 'hdzhggy4', 'title' => 'The one', 'last_activity_at' => now()->subWeek()]);
    Thread::factory()->create(['title' => 'Unrelated']);

    foreach ([
        ['hdzhggy4', ['The one', 'mentions hdzhggy4 in its title']],
        [' HDZHGGY4 ', ['The one', 'mentions hdzhggy4 in its title']],
        ['https://yak.example.com/threads/hdzhggy4', ['The one']],
        ['https://yak.example.com/threads/hdzhggy4/', ['The one']],
        ['https://yak.example.com/threads/hdzhggy4#card-co-owner', ['The one']],
        ['https://yak.example.com/threads/hdzhggy4?panel=changes', ['The one']],
    ] as [$query, $titles]) {
        expect(paletteThreadTitles($query))->toBe($titles, $query);
    }
});

test('a number looks up open pull requests on GitHub in a queued job, never in the request', function () {
    Queue::fake();
    Http::preventStrayRequests();
    Repository::factory()->create(['slug' => 'acme/website']);

    paletteSearch('#695')->assertOk()->assertJsonPath('gitHubPullRequests', ['state' => 'loading', 'pullRequests' => []]);
    paletteSearch('fix login')->assertOk()->assertJsonPath('gitHubPullRequests', null);

    Queue::assertPushed(RefreshRemoteReadJob::class, 1);
});

test('a number finds the open pull requests on GitHub that Yak has no thread for', function () {
    Cache::flush();
    config()->set('yak.channels.github.installation_id', 42);
    GitHubInstallationToken::query()->create(['installation_id' => 42, 'token' => 'ghs_x', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'acme/website', 'github_full_name' => 'acme/website']);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    Repository::factory()->create(['slug' => 'acme/fork', 'github_full_name' => 'acme/fork']);
    $thread = Thread::factory()->create(['title' => 'Website change', 'repo' => 'acme/website']);
    ThreadRepository::factory()->withPullRequest(695)->create(['thread_id' => $thread->id, 'repo' => 'acme/website']);
    $node = fn (string $repo, array $overrides = []): array => ['number' => 695, 'title' => "{$repo} change", 'url' => "https://github.com/{$repo}/pull/695", 'state' => 'OPEN', 'isDraft' => false, 'isCrossRepository' => false, 'headRefName' => 'change', 'author' => ['login' => 'sam'], ...$overrides];
    Http::fake(['api.github.com/graphql' => Http::response([
        'data' => [
            'r0' => ['pullRequest' => $node('acme/website')],
            'r1' => ['pullRequest' => $node('acme/api', ['isDraft' => true])],
            'r2' => ['pullRequest' => $node('acme/docs', ['state' => 'MERGED'])],
            'r3' => ['pullRequest' => $node('acme/fork', ['isCrossRepository' => true])],
        ],
    ])]);

    paletteSearch('695')->assertOk()->assertJsonPath('gitHubPullRequests.state', 'loading');

    paletteSearch('695')->assertOk()
        ->assertJsonPath('pullRequests.0.threadId', $thread->public_id)
        ->assertJsonPath('gitHubPullRequests', ['state' => 'ready', 'pullRequests' => [
            ['number' => 695, 'title' => 'acme/api change', 'repo' => 'acme/api', 'url' => 'https://github.com/acme/api/pull/695', 'isDraft' => true],
        ]]);

    Http::assertSentCount(1);
});

test('leaves out a repository, and its pull requests on GitHub, that the person cannot open', function () {
    askGitHubWhoOpensRepositories();
    $this->user = User::factory()->withGitHub(102, 'priya')->create();
    $open = Repository::factory()->create(['slug' => 'acme/zoo-open', 'name' => 'Zoo open', 'github_full_name' => 'acme/zoo-open', 'github_visibility' => 'private']);
    $secret = Repository::factory()->create(['slug' => 'acme/zoo-secret', 'name' => 'Zoo secret', 'github_full_name' => 'acme/zoo-secret', 'github_visibility' => 'private']);
    letOpen($open, RepositoryPermission::Write, $this->user);
    letOpen($secret, RepositoryPermission::Write, User::factory()->withGitHub(101, 'jane')->create());

    expect(array_column(paletteSearch('zoo')->assertOk()->json('repositories'), 'slug'))->toBe(['acme/zoo-open']);

    // The answer of GitHub is shared by everyone who asks for the number.
    $found = fn (string $repo): array => ['number' => 31, 'title' => "{$repo} change", 'repo' => $repo, 'url' => "https://github.com/{$repo}/pull/31", 'isDraft' => false];
    $this->mock(OpenWorkList::class)->shouldReceive('readByNumber')->andReturn(['state' => 'ready', 'data' => [$found('acme/zoo-open'), $found('acme/zoo-secret')]]);

    paletteSearch('31')->assertOk()->assertJsonPath('gitHubPullRequests.pullRequests', [$found('acme/zoo-open')]);
});
