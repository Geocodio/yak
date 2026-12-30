<?php

use App\Enums\RepositoryPermission;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * @param  array<string, mixed>  $query
 * @return array<string, mixed>
 */
function threadRuntimeLog(User $viewer, array $query = []): array
{
    $response = test()->actingAs($viewer)->get(route('threads.log', $query))->assertOk();

    return Assert::fromTestResponse($response)->toArray()['props'];
}

/**
 * @param  array<string, mixed>  $query
 * @return list<string>
 */
function threadRuntimeTitles(User $viewer, array $query = []): array
{
    return array_column(threadRuntimeLog($viewer, $query)['rows']['data'], 'title');
}

it('sends guests to the login page and shows an empty log at its own address', function (): void {
    $this->get(route('threads.log'))->assertRedirect(route('login'));
    expect(route('threads.log'))->toEndWith('/threads/log');

    $this->actingAs(User::factory()->create())->get('/threads/log')->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Log')
        ->has('rows.data', 0)
        ->where('counts.total', 0));
});

it('lists root threads from every source that the viewer may see, newest activity first', function (): void {
    $viewer = User::factory()->create();
    $parent = Thread::factory()->create(['title' => 'Old', 'source' => 'slack', 'last_activity_at' => now()->subDays(2)]);
    Thread::factory()->create(['title' => 'New', 'source' => 'linear', 'source_reference' => 'ENG-1', 'starter_name' => 'Ada', 'last_activity_at' => now()]);
    Thread::factory()->child($parent)->create(['title' => 'Child']);
    Thread::factory()->create(['title' => 'Research', 'source' => 'repository_research']);
    Thread::factory()->private(User::factory()->create())->create(['title' => 'Secret']);
    Thread::factory()->private($viewer)->create(['title' => 'Mine', 'last_activity_at' => now()->subDays(3)]);
    $shared = Thread::factory()->private(User::factory()->create())->create(['title' => 'Shared with me', 'last_activity_at' => now()->subDays(4)]);
    ThreadShare::query()->create(['thread_id' => $shared->id, 'user_id' => $viewer->id]);
    Thread::factory()->closed()->create(['title' => 'Closed one', 'last_activity_at' => now()->subDays(5)]);
    Thread::factory()->create(['title' => 'Legacy', 'is_legacy' => true, 'last_activity_at' => '2026-03-02 10:00:00']);
    Thread::factory()->create(['title' => 'No repo', 'repo' => Thread::UNKNOWN_REPOSITORY, 'last_activity_at' => now()->subDays(6)]);

    $props = threadRuntimeLog($viewer);
    $rows = collect($props['rows']['data'])->keyBy('title');

    expect($rows->keys()->all())->toBe(['New', 'Old', 'Mine', 'Shared with me', 'Closed one', 'No repo', 'Legacy'])
        ->and($props['counts']['total'])->toBe(7)
        ->and($rows['New']['source']['key'])->toBe('linear')
        ->and($rows['New']['source']['reference'])->toBe('ENG-1')
        ->and($rows['New']['starter']['name'])->toBe('Ada')
        ->and($rows['Legacy']['lastActivityAt'])->toStartWith('2026-03-02')
        ->and($rows['No repo']['repo'])->toBeNull()
        ->and($rows['Closed one']['status']['key'])->toBe('closed');
});

it('leaves out threads of a repository that the viewer cannot open on GitHub, also from the counts', function (): void {
    askGitHubWhoOpensRepositories();
    $viewer = User::factory()->create();
    $open = Repository::factory()->create(['slug' => 'acme/open']);
    $closed = Repository::factory()->create(['slug' => 'acme/closed']);
    letOpen($open, RepositoryPermission::Read, $viewer);
    letOpen($closed, RepositoryPermission::Read, User::factory()->create());
    Thread::factory()->create(['title' => 'Visible', 'repo' => 'acme/open', 'source' => 'slack']);
    $hidden = Thread::factory()->create(['title' => 'Hidden', 'repo' => 'acme/closed', 'source' => 'linear']);
    CoOwnerRequest::factory()->create(['task_id' => YakTask::factory()->awaitingCoOwner()->create(['thread_id' => $hidden->id, 'repo' => 'acme/closed'])->id]);

    $props = threadRuntimeLog($viewer->fresh());

    expect(array_column($props['rows']['data'], 'title'))->toBe(['Visible'])
        ->and($props['counts'])->toBe(['total' => 1, 'needsCoOwner' => 0])
        ->and(array_column($props['facets']['sources'], 'key'))->toBe(['slack'])
        ->and($props['facets']['repos'])->toBe(['acme/open']);
});

it('filters by source, starter, repository and title and counts the facets under the other filters', function (): void {
    $viewer = User::factory()->create();
    $ada = User::factory()->create(['name' => 'Ada Lovelace']);
    Thread::factory()->create(['title' => 'A 100% cache', 'source' => 'slack', 'repo' => 'acme/api', 'created_by_user_id' => $ada->id]);
    Thread::factory()->create(['title' => 'B queue', 'source' => 'linear', 'repo' => 'acme/api', 'created_by_user_id' => $ada->id]);
    Thread::factory()->create(['title' => 'C', 'source' => 'linear', 'repo' => 'acme/web']);
    Thread::factory()->create(['title' => 'D', 'source' => 'slack', 'repo' => 'acme/api', 'starter_name' => 'Grace']);
    Thread::factory()->create(['title' => 'E', 'source' => 'sentry', 'repo' => 'acme/api', 'created_by_user_id' => null, 'starter_name' => null]);
    Thread::factory()->create(['title' => str_repeat('a', 200), 'source' => 'sentry', 'repo' => 'acme/web']);
    Thread::factory()->private(User::factory()->create())->create(['title' => 'Secret', 'source' => 'email', 'repo' => 'acme/secret']);
    $long = str_repeat('a', 200);

    foreach ([
        'sources are alternatives' => [['sources' => ['slack', 'sentry']], ['A 100% cache', 'D', 'E', $long]],
        'starters are alternatives' => [['starters' => ['user:' . $ada->id, 'yak']], ['A 100% cache', 'B queue', 'C', 'E', $long]],
        'a named starter' => [['starters' => ['name:Grace']], ['D']],
        'both filters must match' => [['sources' => ['slack'], 'starters' => ['user:' . $ada->id]], ['A 100% cache']],
        'unknown source' => [['sources' => ['bogus']], []],
        'unknown starter' => [['starters' => ['bogus']], []],
        'unknown status' => [['status' => ['bogus']], []],
        'repository' => [['repo' => 'acme/web'], ['C', $long]],
        'search ignores case' => [['search' => 'B QUE'], ['B queue']],
        'search with a percent sign' => [['search' => '100%'], ['A 100% cache']],
        'percent sign alone' => [['search' => '%'], ['A 100% cache']],
        'underscore alone' => [['search' => '_'], []],
        'search is cut at 200 characters' => [['search' => $long . 'zzz'], [$long]],
    ] as $case => [$query, $titles]) {
        expect(collect(threadRuntimeTitles($viewer, $query))->sort()->values()->all())->toBe($titles, $case);
    }

    $facets = threadRuntimeLog($viewer, ['sources' => ['github'], 'repo' => 'acme/api'])['facets'];

    expect(collect($facets['sources'])->pluck('count', 'key')->all())->toBe(['github' => 0, 'linear' => 1, 'sentry' => 1, 'slack' => 2])
        ->and(collect($facets['starters'])->pluck('count', 'key')->all())->toBe(['user:' . $ada->id => 2, 'name:Grace' => 1, 'yak' => 1])
        ->and(collect($facets['starters'])->firstWhere('key', 'user:' . $ada->id)['name'])->toBe('Ada Lovelace')
        ->and($facets['repos'])->toBe(['acme/api', 'acme/web']);
});

it('sorts by last activity, source, starter and repository and falls back for a hand-edited address', function (): void {
    $viewer = User::factory()->create();
    Thread::factory()->create(['title' => 'One', 'source' => 'sentry', 'repo' => 'acme/c', 'starter_name' => 'Zed', 'last_activity_at' => now()->subDay()]);
    Thread::factory()->create(['title' => 'Two', 'source' => 'github', 'repo' => 'acme/b', 'starter_name' => 'Amy', 'last_activity_at' => now()->subDays(2)]);
    Thread::factory()->create(['title' => 'Three', 'source' => 'slack', 'repo' => 'acme/a', 'starter_name' => 'Max', 'last_activity_at' => now()->subDays(3)]);

    expect(threadRuntimeTitles($viewer))->toBe(['One', 'Two', 'Three'])
        ->and(threadRuntimeTitles($viewer, ['sort' => 'last_activity', 'direction' => 'asc']))->toBe(['Three', 'Two', 'One'])
        ->and(threadRuntimeTitles($viewer, ['sort' => 'source', 'direction' => 'asc']))->toBe(['Two', 'One', 'Three'])
        ->and(threadRuntimeTitles($viewer, ['sort' => 'starter', 'direction' => 'asc']))->toBe(['Two', 'Three', 'One'])
        ->and(threadRuntimeTitles($viewer, ['sort' => 'repo', 'direction' => 'desc']))->toBe(['One', 'Two', 'Three'])
        ->and(threadRuntimeTitles($viewer, ['sort' => 'title', 'direction' => 'sideways']))->toBe(['One', 'Two', 'Three'])
        ->and(threadRuntimeLog($viewer, ['sort' => 'title', 'pull_request' => 'maybe', 'status' => 'working'])['filters']['sort'])->toBe('last_activity');
});

it('filters by status and by the pull request of the first repository, the same ones the rows show', function (): void {
    $viewer = User::factory()->create();
    $thread = fn (string $title, bool $isClosed = false): Thread => ($isClosed ? Thread::factory()->closed() : Thread::factory())->create(['title' => $title]);
    $pullRequest = fn (Thread $of, int $number, string $state, string $role = 'primary') => ThreadRepository::factory()->create([
        'thread_id' => $of->id, 'role' => $role, 'repo' => 'acme/' . $role, 'sandbox_path' => '/workspace/' . $role, 'pull_request_url' => 'https://github.com/acme/widgets/pull/' . $number, 'pull_request_number' => $number, 'pull_request_state' => $state,
    ]);
    YakTask::factory()->running()->create(['thread_id' => $thread('Working')->id]);
    YakTask::factory()->awaitingClarification()->create(['thread_id' => $thread('Asking')->id]);
    YakTask::factory()->success()->create(['thread_id' => $thread('Done')->id]);
    $thread('Closed without', true);
    $pullRequest($thread('Open PR'), 7, 'open');
    $pullRequest($thread('Merged PR', true), 8, 'merged');
    $pullRequest($thread('Closed PR', true), 9, 'closed');
    $mixed = $thread('Mixed');
    $pullRequest($mixed, 10, 'open');
    $pullRequest($mixed, 11, 'merged', 'changes');
    $pullRequest($thread('Changes only'), 12, 'merged', 'changes');
    CoOwnerRequest::factory()->create(['task_id' => YakTask::factory()->awaitingCoOwner()->create(['thread_id' => $thread('Held')->id])->id]);
    $sorted = fn (array $query): array => collect(threadRuntimeTitles($viewer, $query))->sort()->values()->all();

    expect($sorted(['status' => ['working']]))->toBe(['Working'])
        ->and($sorted(['status' => ['needs_you', 'closed']]))->toBe(['Asking', 'Closed PR', 'Closed without', 'Merged PR'])
        ->and($sorted(['status' => ['done']]))->toBe(['Changes only', 'Done', 'Mixed', 'Open PR'])
        ->and($sorted(['pull_request' => 'open']))->toBe(['Mixed', 'Open PR'])
        ->and($sorted(['pull_request' => 'merged']))->toBe(['Changes only', 'Merged PR'])
        ->and($sorted(['pull_request' => 'closed']))->toBe(['Closed PR'])
        ->and($sorted(['pull_request' => 'held']))->toBe(['Held'])
        ->and($sorted(['pull_request' => 'none']))->toBe(['Asking', 'Closed without', 'Done', 'Working'])
        ->and($sorted(['pull_request' => 'bogus']))->toBe([]);

    $rows = collect(threadRuntimeLog($viewer)['rows']['data'])->keyBy('title');
    expect($rows['Working']['status']['key'])->toBe('working')
        ->and($rows['Asking']['status']['key'])->toBe('needs_you')
        ->and($rows['Asking']['statusLine'])->toBe('Asked a question')
        ->and($rows['Done']['statusLine'])->toBe('Done')
        ->and($rows['Closed without']['statusLine'])->toBe('Closed without a PR')
        ->and($rows['Open PR']['pullRequest'])->toBe(['number' => 7, 'url' => 'https://github.com/acme/widgets/pull/7', 'state' => 'open'])
        ->and($rows['Merged PR']['pullRequest']['state'])->toBe('merged')
        ->and($rows['Mixed']['pullRequest']['number'])->toBe(10)
        ->and($rows['Mixed']['pullRequest']['state'])->toBe('open')
        ->and($rows['Changes only']['pullRequest']['number'])->toBe(12)
        ->and($rows['Held']['pullRequest'])->toBe(['number' => null, 'url' => null, 'state' => 'held'])
        ->and($rows['Done']['pullRequest'])->toBeNull();
});

it('counts the visible threads that wait for a co-owner and filters to them', function (): void {
    $viewer = User::factory()->create();
    $asked = User::factory()->create(['name' => 'Dana Whitfield']);
    $held = Thread::factory()->create(['title' => 'Held']);
    $task = YakTask::factory()->awaitingCoOwner()->create(['thread_id' => $held->id]);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [$asked->id]]);
    $hidden = Thread::factory()->private(User::factory()->create())->create();
    CoOwnerRequest::factory()->create(['task_id' => YakTask::factory()->awaitingCoOwner()->create(['thread_id' => $hidden->id])->id]);
    Thread::factory()->create(['title' => 'Plain']);

    expect(threadRuntimeLog($viewer)['counts']['needsCoOwner'])->toBe(1);
    $props = threadRuntimeLog($viewer, ['needs_co_owner' => 1]);

    expect(array_column($props['rows']['data'], 'title'))->toBe(['Held'])
        ->and($props['rows']['data'][0]['statusLine'])->toBe('Waiting for a co-owner: Dana');
});

it('sums the cost of the runs of a row and counts its follow-ups', function (): void {
    $viewer = User::factory()->create();
    $thread = Thread::factory()->create();
    $first = YakTask::factory()->success()->create(['thread_id' => $thread->id]);
    YakTask::factory()->success()->create(['thread_id' => $thread->id, 'parent_task_id' => $first->id]);
    foreach ([0.25, 0.5] as $cost) {
        TaskRun::factory()->create(['yak_task_id' => $first->id, 'thread_id' => $thread->id, 'cost_usd' => $cost, 'turn_state' => 'completed']);
    }

    $row = threadRuntimeLog($viewer)['rows']['data'][0];

    expect($row['costUsd'])->toBe(0.75)
        ->and($row['followUpCount'])->toBe(1)
        ->and($row['statusLine'])->toBe('Done, 1 follow-up');
});

it('costs the same number of queries for 7 rows and for 15', function (): void {
    $viewer = User::factory()->create();
    $countQueries = function () use ($viewer): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get(route('threads.log'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $seed = function (int $count): void {
        foreach (range(1, $count) as $index) {
            $thread = Thread::factory()->create(['source' => $index % 2 === 0 ? 'slack' : 'linear', 'created_by_user_id' => $index % 3 === 0 ? User::factory()->create()->id : null]);
            $task = match ($index % 4) {
                0 => YakTask::factory()->running(),
                1 => YakTask::factory()->success(),
                2 => YakTask::factory()->awaitingClarification(),
                default => YakTask::factory()->awaitingCoOwner(),
            };
            $task = $task->create(['thread_id' => $thread->id]);
            $index % 4 === 3 && CoOwnerRequest::factory()->create(['task_id' => $task->id, 'asked_user_ids' => [User::factory()->create()->id]]);
            ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_url' => 'https://github.com/a/b/pull/' . $index, 'pull_request_number' => $index, 'pull_request_state' => 'open']);
            TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);
        }
    };

    // Seven rows have every kind of thread, also one without an owner that asks a co-owner.
    $seed(7);
    $this->actingAs($viewer)->get(route('threads.log'));
    $few = $countQueries();
    $seed(8);

    expect($countQueries())->toBe($few);
});

it('holds 50 rows on a page', function (): void {
    $viewer = User::factory()->create();
    Thread::factory()->count(53)->create();

    $props = threadRuntimeLog($viewer);

    expect($props['rows']['data'])->toHaveCount(50)
        ->and($props['counts']['total'])->toBe(53);
});
