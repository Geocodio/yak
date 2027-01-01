<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Tests\Support\ContractFixture;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    config(['app.url' => 'https://yak.example.com']);
    URL::forceRootUrl('https://yak.example.com');
    URL::forceScheme('https');
    $this->repository = Repository::factory()->create(['slug' => 'example/api', 'github_full_name' => 'example/api']);
    $this->user = User::factory()->withGitHub(login: 'test-person')->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user);
});

/** @param  array<string, mixed>  $attributes */
function appShownTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + [
        'public_id' => 'k3m9p2qa', 'repo' => 'example/api', 'mode' => TaskMode::Fix, 'description' => 'Upgrade the payments SDK',
        'source' => 'linear', 'external_id' => 'ENG-12', 'external_url' => 'https://linear.example.com/issue/ENG-12',
        'author_name' => 'Test person', 'responsible_name' => null, 'cost_usd' => 0, 'branch_name' => 'yak/upgrade-payments-sdk',
        'pr_url' => 'https://github.com/example/api/pull/41', 'pr_number' => 41, 'pr_merged_at' => null, 'pr_closed_at' => null,
        'result_summary' => 'Yak moved the SDK to the new major version.', 'thread_id' => null, 'started_by_user_id' => test()->user->id,
    ]);
}

function appHeldRequestFor(YakTask $task): void
{
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'repository_id' => test()->repository->id, 'asked_user_ids' => [test()->user->id]]);
}

it('shows a held task inside a thread to a person who can decide', function () {
    $thread = Thread::factory()->create(['public_id' => 'd0e515ef', 'created_by_user_id' => $this->user->id, 'title' => 'Retry failed uploads']);
    $task = appShownTask(['status' => TaskStatus::AwaitingCoOwner, 'thread_id' => $thread->id]);
    appHeldRequestFor($task);
    $this->mock(GitHubWriteAccess::class)->shouldReceive('forPage')->andReturn('write');

    $response = $this->getJson(appTaskPath($task), $this->headers)->assertOk()
        ->assertJsonPath('threadId', 'd0e515ef')->assertJsonPath('canDrive', true)
        ->assertJsonPath('coOwner.status', 'pending')->assertJsonPath('coOwner.viewer.access', 'write');

    foreach (['runs', 'attempts', 'activitySummary', 'activity', 'debug', 'transcriptLogId'] as $key) {
        expect($response->json())->not->toHaveKey($key);
    }
    expect($response->json('coOwner.connectUrl'))->toStartWith('https://yak.example.com/');
    ContractFixture::assertMatches('app', 'task', $response->json(), ['coOwner.id']);
});

it('shows a task outside any thread with open questions', function () {
    $task = YakTask::factory()->withClarificationQuestions([[
        'id' => 'on_failure', 'header' => 'On failure', 'question' => 'When all retries fail, what should happen to the row?',
        'options' => [['label' => 'Mark the row as failed', 'description' => ''], ['label' => 'Fail the whole batch', 'description' => '']], 'multi_select' => false,
    ]])->create([
        'public_id' => 'k3m9p2qa', 'repo' => 'example/api', 'mode' => TaskMode::Fix, 'description' => 'Upgrade the payments SDK',
        'source' => 'linear', 'external_id' => 'ENG-12', 'external_url' => 'https://linear.example.com/issue/ENG-12',
        'author_name' => 'Test person', 'cost_usd' => 0, 'branch_name' => null, 'pr_url' => null, 'pr_number' => null,
        'session_id' => 'session-1', 'thread_id' => null, 'started_by_user_id' => $this->user->id,
    ]);

    $response = $this->getJson(appTaskPath($task), $this->headers)->assertOk()
        ->assertJsonPath('threadId', null)->assertJsonPath('canDrive', true);
    expect($response->json('questions'))->not->toBeEmpty();
    ContractFixture::assertMatches('app', 'task-question', $response->json(), ['coOwner.id']);
});

it('shows a private thread task to a share recipient, who can drive it', function () {
    $thread = privateThreadOf($this->user, ['public_id' => 'd0e515ef', 'title' => 'Retry failed uploads']);
    $task = appShownTask(['status' => TaskStatus::Success, 'thread_id' => $thread->id]);
    $recipient = shareThreadWith($thread, $this->user);

    $response = $this->getJson(appTaskPath($task), phoneHeadersFor($recipient))->assertOk()
        ->assertJsonPath('canDrive', true)->assertJsonPath('threadId', 'd0e515ef');
    ContractFixture::assertMatches('app', 'task-shared-person', $response->json(), ['coOwner.id']);
});

it('answers a child task id with its root, without reading the activity log', function () {
    $root = appShownTask(['status' => TaskStatus::Success]);
    $child = appShownTask(['public_id' => 'f0110w01', 'status' => TaskStatus::Success, 'parent_task_id' => $root->id]);
    DB::enableQueryLog();

    $this->getJson(appTaskPath($child), $this->headers)->assertOk()
        ->assertJsonPath('task.id', 'k3m9p2qa')->assertHeaderMissing('Location');

    $activityQueries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'task_logs') && preg_match('/metadata|limit|aggregate|max\(/', $sql) === 1);
    expect($activityQueries->all())->toBe([]);
});

it('answers checking while GitHub is read in the background, then error without its text', function () {
    configureFakeGitHubApp();
    $task = appShownTask(['status' => TaskStatus::AwaitingCoOwner]);
    appHeldRequestFor($task);
    Queue::fake();

    $this->getJson(appTaskPath($task), $this->headers)->assertOk()->assertJsonPath('coOwner.viewer.access', 'checking');
    Queue::assertPushed(RefreshRemoteReadJob::class);

    Http::fake(gitHubTokenFake() + ['api.github.com/*' => fn () => throw new ConnectionException('cURL error 28 for https://api.github.com ghs_secret_token')]);
    runPushedJobs(RefreshRemoteReadJob::class);
    $response = $this->getJson(appTaskPath($task), $this->headers)->assertOk()->assertJsonPath('coOwner.viewer.access', 'error');
    expect($response->getContent())->not->toContain('ghs_secret_token');
});
