<?php

use App\DataTransferObjects\TaskListFilters;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\TaskListQuery;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Tests\Support\ContractFixture;

/**
 * Four root tasks, newest first: the SDK upgrade (held for a co-owner, PR 41 open), the upload retry (with a follow-up),
 * the endpoint rename and an older README task.
 */
function appTaskListWorld(): User
{
    test()->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    config(['app.url' => 'https://yak.example.com']);
    URL::forceRootUrl('https://yak.example.com');
    URL::forceScheme('https');
    Repository::factory()->create(['slug' => 'example/api']);
    $user = User::factory()->create(['name' => 'Test person']);
    $task = fn (array $attributes): YakTask => YakTask::factory()->create($attributes + [
        'repo' => 'example/api', 'mode' => TaskMode::Fix, 'author_name' => 'Test person', 'responsible_name' => null, 'cost_usd' => 0,
        'thread_id' => null, 'started_by_user_id' => $user->id, 'branch_name' => null, 'pr_url' => null, 'pr_merged_at' => null,
        'pr_closed_at' => null, 'pr_number' => null, 'external_url' => null, 'external_id' => 'dashboard-1', 'source' => 'dashboard',
        'status' => TaskStatus::Success,
    ]);

    $sdk = $task([
        'public_id' => 'k3m9p2qa', 'description' => 'Upgrade the payments SDK', 'source' => 'linear', 'external_id' => 'ENG-12',
        'external_url' => 'https://linear.example.com/issue/ENG-12', 'status' => TaskStatus::AwaitingCoOwner,
        'pr_url' => 'https://github.com/example/api/pull/41', 'pr_number' => 41, 'created_at' => now()->subHour(),
    ]);
    CoOwnerRequest::factory()->create(['task_id' => $sdk->id, 'root_task_id' => $sdk->id, 'asked_user_ids' => [$user->id]]);
    $retry = $task(['public_id' => 'a1b2c3d4', 'description' => 'Retry `failed` uploads', 'branch_name' => 'yak/retry-failed-uploads', 'created_at' => now()->subHours(2)]);
    $task(['public_id' => 'f0110w01', 'description' => '**Handle** the empty batch', 'parent_task_id' => $retry->id, 'branch_name' => 'yak/retry-failed-uploads', 'created_at' => now()->subHour()]);
    $task(['public_id' => 'r3n4m3ep', 'description' => 'Rename the upload endpoint', 'source' => 'slack', 'status' => TaskStatus::Failed, 'created_at' => now()->subHours(3)]);
    $task(['public_id' => 't1dy0ld1', 'description' => 'Tidy the README', 'source' => 'manual', 'created_at' => now()->subDays(2)]);

    return $user;
}

it('lists the pages with counts and options, and finds tasks by description and external id', function () {
    $headers = phoneHeadersFor(appTaskListWorld());

    $this->getJson('/api/app/v1/tasks?colour=blue&search=%20%20', $headers)->assertOk()->assertJsonCount(4, 'tasks');
    $this->getJson('/api/app/v1/tasks?search=payments', $headers)->assertOk()->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.id', 'k3m9p2qa');
    $this->getJson('/api/app/v1/tasks?search=ENG-12', $headers)->assertOk()->assertJsonCount(1, 'tasks')->assertJsonPath('tasks.0.id', 'k3m9p2qa');
    $this->getJson('/api/app/v1/tasks?search=100%25_', $headers)->assertOk()->assertJsonPath('tasks', []);
    // Unescaped, "%_" would match every task.
    $this->getJson('/api/app/v1/tasks?search=%25_', $headers)->assertOk()->assertJsonPath('tasks', []);
    $empty = $this->getJson('/api/app/v1/tasks?tab=setup', $headers)->assertOk()->assertJsonPath('tasks', [])->assertJsonPath('nextPage', null);
    ContractFixture::assertMatches('app', 'tasks-empty', $empty->json());

    app()->instance(TaskListQuery::class, new TaskListQuery(perPage: 3));
    $response = $this->getJson('/api/app/v1/tasks', $headers)->assertOk()
        ->assertJsonPath('nextPage', 2)
        ->assertJsonPath('tasks.0.id', 'k3m9p2qa')
        ->assertJsonPath('tasks.0.askedFirstName', 'Test')
        ->assertJsonPath('tasks.1.id', 'a1b2c3d4')
        ->assertJsonPath('tasks.2.id', 'r3n4m3ep')
        ->assertJsonPath('counts.needsCoOwner', 1);
    expect($response->json('tasks.1.followUps'))->toHaveCount(1);
    ContractFixture::assertMatches('app', 'tasks', $response->json());

    $this->getJson('/api/app/v1/tasks?page=2', $headers)->assertOk()->assertJsonPath('tasks.0.id', 't1dy0ld1')->assertJsonPath('nextPage', null);
    $this->getJson('/api/app/v1/tasks?page=9', $headers)->assertOk()->assertJsonPath('tasks', [])->assertJsonPath('nextPage', null);
});

it('filters and sorts like the web', function () {
    $headers = phoneHeadersFor(appTaskListWorld());
    Repository::factory()->create(['slug' => 'example/web']);
    YakTask::factory()->create(['public_id' => 'w3bt4sk1', 'repo' => 'example/web', 'mode' => TaskMode::Fix, 'thread_id' => null, 'source' => 'slack', 'status' => TaskStatus::Failed, 'pr_url' => 'https://github.com/example/web/pull/3', 'created_at' => now()->subDay()]);

    foreach (['status=failed', 'status=awaiting_co_owner', 'source=slack', 'repo=example/web', 'pr=open', 'pr=none', 'sort=status&direction=asc'] as $query) {
        parse_str($query, $parameters);

        $appIds = array_column($this->getJson('/api/app/v1/tasks?' . $query, $headers)->assertOk()->json('tasks'), 'id');
        $filters = TaskListFilters::fromLenientRequest(Request::create('/tasks', 'GET', $parameters));
        $webIds = array_column(app(TaskListQuery::class)->rows($filters, 1)->items(), 'id');

        expect($appIds)->toBe($webIds, $query)->not->toBeEmpty();
    }
});

it('pages by 50', function () {
    Repository::factory()->create(['slug' => 'example/api']);
    $user = User::factory()->create();
    YakTask::factory()->count(51)->create(['repo' => 'example/api', 'thread_id' => null, 'started_by_user_id' => $user->id, 'mode' => TaskMode::Fix]);
    $headers = phoneHeadersFor($user);

    $this->getJson('/api/app/v1/tasks', $headers)->assertOk()->assertJsonCount(50, 'tasks')->assertJsonPath('nextPage', 2);
    $this->getJson('/api/app/v1/tasks?page=2', $headers)->assertOk()->assertJsonCount(1, 'tasks')->assertJsonPath('nextPage', null);
});

it('answers an empty list for a new user and validates the query', function () {
    $headers = phoneHeadersFor(User::factory()->create());

    $this->getJson('/api/app/v1/tasks', $headers)->assertOk()
        ->assertExactJson(['tasks' => [], 'nextPage' => null, 'counts' => ['tasks' => 0, 'reviews' => 0, 'setup' => 0, 'needsCoOwner' => 0], 'options' => ['repos' => [], 'sources' => []]]);

    foreach (['tab=all', 'status=done', 'pr=maybe', 'sort=cost', 'direction=up', 'page=0', 'page=1001', 'page=abc', 'search=' . str_repeat('a', 101)] as $query) {
        $this->getJson('/api/app/v1/tasks?' . $query, $headers)->assertUnprocessable()
            ->assertJsonPath('error', 'validation_failed')
            ->assertJsonStructure(['details' => ['errors' => [strstr($query, '=', true)]]]);
    }
});
