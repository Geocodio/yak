<?php

use App\Enums\RepositoryPermission;
use App\Enums\TurnState;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\DB;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->headers = phoneHeadersFor($this->user);
});

function appUploadsRepository(): Repository
{
    return Repository::factory()->create(['slug' => 'example/uploads', 'name' => 'Uploads', 'git_url' => 'https://github.com/example/uploads.git']);
}

function appSearch(string $query, ?array $headers = null): array
{
    return test()->getJson('/api/app/v1/search?q=' . $query, $headers ?? test()->headers)->assertOk()->json('results');
}

it('finds threads, repositories and pull requests as one list', function () {
    $thread = Thread::factory()->create(['title' => 'Retry failed uploads', 'repo' => 'example/web', 'branch' => 'yak/retry-uploads', 'created_by_user_id' => $this->user->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'example/web', 'pull_request_number' => 12, 'pull_request_url' => 'https://github.com/example/web/pull/12']);
    appUploadsRepository();
    PrReview::factory()->create(['repo' => 'example/billing', 'pr_number' => 7, 'pr_url' => 'https://github.com/example/billing/pull/7']);

    $response = $this->getJson('/api/app/v1/search?q=upload', $this->headers)->assertOk()
        ->assertJsonPath('results.0.type', 'thread')
        ->assertJsonPath('results.0.id', $thread->public_id)
        ->assertJsonPath('results.0.threadId', $thread->public_id)
        ->assertJsonPath('results.0.subtitle', 'example/web / yak/retry-uploads');
    expect(array_column($response->json('results'), 'type'))->toContain('thread', 'repository', 'pull_request');
    ContractFixture::assertMatches('app', 'search', $response->json(), ['results.*.id', 'results.*.threadId', 'results.*.path']);

    $reviewed = appSearch('billing')[0];
    expect($reviewed)->toMatchArray(['type' => 'pull_request', 'threadId' => null, 'url' => 'https://github.com/example/billing/pull/7'])
        ->and($reviewed['path'])->toStartWith('/');
});

it('keeps another person private thread and its pull request out of the results', function () {
    $owner = User::factory()->create();
    $thread = privateThreadOf($owner, ['title' => 'Secret uploads plan', 'repo' => 'example/hidden']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'example/hidden', 'pull_request_number' => 5, 'pull_request_url' => 'https://github.com/example/hidden/pull/5']);
    PrReview::factory()->create(['repo' => 'example/hidden', 'pr_number' => 5, 'pr_url' => 'https://github.com/example/hidden/pull/5']);
    Thread::factory()->create(['title' => 'Public uploads plan']);
    $ownerHeaders = phoneHeadersFor($owner);

    expect(array_column(appSearch('uploads', $ownerHeaders), 'title'))->toContain('Secret uploads plan', 'Public uploads plan')
        ->and(array_column(appSearch('hidden', $ownerHeaders), 'type'))->toContain('pull_request')
        ->and(array_column(appSearch('uploads'), 'title'))->toBe(['Public uploads plan'])
        ->and(appSearch('hidden'))->toBe([]);
});

it('finds nothing of a repository that the person cannot open', function () {
    $repository = appUploadsRepository();
    $thread = Thread::factory()->create(['title' => 'Uploads work', 'repo' => 'example/uploads']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'example/uploads', 'pull_request_number' => 5, 'pull_request_url' => 'https://github.com/example/uploads/pull/5']);
    PrReview::factory()->create(['repo' => 'example/uploads', 'pr_number' => 9, 'pr_url' => 'https://github.com/example/uploads/pull/9']);
    letOpen($repository, RepositoryPermission::Write, User::factory()->create());
    askGitHubWhoOpensRepositories();

    expect(appSearch('uploads'))->toBe([]);

    letOpen($repository, RepositoryPermission::Read, $this->user);
    askGitHubWhoOpensRepositories();
    expect(array_column(appSearch('uploads'), 'type'))->toContain('thread', 'repository', 'pull_request');
});

it('returns at most ten threads', function () {
    Thread::factory()->count(11)->create(['title' => 'Uploads work']);

    expect(appSearch('uploads'))->toHaveCount(10);
});

it('needs two characters and allows 30 searches a minute in a bucket of its own', function () {
    foreach (['', '?q=', '?q=a', '?q=%20a%20'] as $query) {
        $this->getJson('/api/app/v1/search' . $query, $this->headers)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['q']]]);
    }
    // The four refused requests count too.
    foreach (range(1, 26) as $ignored) {
        $this->getJson('/api/app/v1/search?q=uploads', $this->headers)->assertOk();
    }

    $this->getJson('/api/app/v1/search?q=uploads', $this->headers)->assertTooManyRequests();
    $this->getJson('/api/app/v1/threads/new/repository-access', $this->headers)->assertStatus(422);
});

it('gives a thread result the list status and privacy of its row, and none to other types', function () {
    $running = Thread::factory()->create(['title' => 'Uploads running', 'created_by_user_id' => $this->user->id]);
    $task = YakTask::factory()->create(['thread_id' => $running->id]);
    TaskRun::factory()->create(['thread_id' => $running->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    $closed = Thread::factory()->closed()->create(['title' => 'Uploads closed', 'created_by_user_id' => $this->user->id]);
    $private = privateThreadOf($this->user, ['title' => 'Uploads private']);
    $child = Thread::factory()->child($private)->create(['title' => 'Uploads child', 'created_by_user_id' => $this->user->id]);
    appUploadsRepository();

    $response = $this->getJson('/api/app/v1/search?q=uploads', $this->headers)->assertOk();
    $results = collect($response->json('results'));
    $rows = collect($this->getJson('/api/app/v1/threads?filter=everyone', $this->headers)->json('threads'))->flatMap(fn (array $row) => [$row, ...$row['children']])->keyBy('id');

    expect($results->firstWhere('id', $running->public_id))->toMatchArray(['status' => 'running', 'isPrivate' => false])
        ->and($results->firstWhere('id', $closed->public_id))->toMatchArray(['status' => 'closed', 'isPrivate' => false])
        ->and($results->firstWhere('id', $private->public_id)['isPrivate'])->toBeTrue()
        ->and($results->firstWhere('id', $child->public_id)['isPrivate'])->toBeTrue()
        ->and($results->firstWhere('type', 'repository'))->not->toHaveKeys(['status', 'isPrivate']);
    foreach ($results->where('type', 'thread') as $result) {
        if ($rows->has($result['id'])) {
            expect($result['status'])->toBe($rows[$result['id']]['status'])->and($result['isPrivate'])->toBe($rows[$result['id']]['isPrivate']);
        }
    }
    ContractFixture::assertMatches('app', 'search-threads-state', $response->json(), ['results.*.id', 'results.*.threadId', 'results.*.path']);
});

it('runs the same number of queries however many threads match, and no status query without a thread', function () {
    appUploadsRepository();
    $queries = function (): array {
        appSearch('uploads');
        DB::flushQueryLog();
        appSearch('uploads');

        return array_map(fn (array $entry): string => str_replace('`', '"', $entry['query']), DB::getQueryLog());
    };
    DB::enableQueryLog();

    $without = implode("\n", $queries());
    expect($without)->not->toContain('"turn_state"');
    expect($without)->not->toContain('thread_agents');

    $root = Thread::factory()->create(['title' => 'Uploads root', 'created_by_user_id' => $this->user->id]);
    Thread::factory()->child($root)->create(['title' => 'Uploads first child', 'created_by_user_id' => $this->user->id]);
    $withOne = count($queries());
    Thread::factory()->child($root)->count(2)->create(['title' => 'Uploads child', 'created_by_user_id' => $this->user->id]);
    Thread::factory()->count(2)->create(['title' => 'Uploads more', 'created_by_user_id' => $this->user->id])->each(function (Thread $thread): void {
        $task = YakTask::factory()->create(['thread_id' => $thread->id]);
        TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    });

    $sql = collect($queries());
    expect($sql)->toHaveCount($withOne);
    // The thread status costs one read of the latest runs, one of the running agents and one of the roots of
    // sub-thread results; a second pass over the threads would show here.
    expect($sql->filter(fn (string $query): bool => str_starts_with($query, 'select "id", "thread_id", "turn_state"'))->count())->toBeLessThanOrEqual(1)
        ->and($sql->filter(fn (string $query): bool => str_contains($query, 'from "thread_agents"'))->count())->toBeLessThanOrEqual(1)
        ->and($sql->filter(fn (string $query): bool => str_contains($query, 'from "threads" where "threads"."id" in'))->count())->toBeLessThanOrEqual(1);
});
