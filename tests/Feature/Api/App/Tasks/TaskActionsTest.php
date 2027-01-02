<?php

use App\Console\Commands\TimeoutAwaitingCiCommand;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RenderVideoJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\RunYakReviewJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\VideoRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ContractFixture;

/** @param  array<string, mixed>  $attributes */
function appDetailActionTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + [
        'public_id' => 'k3m9p2qa', 'repo' => 'example/api', 'mode' => TaskMode::Fix, 'status' => TaskStatus::Failed,
        'description' => 'Upgrade the payments SDK', 'started_by_user_id' => test()->user->id, 'thread_id' => null, 'pr_url' => null,
    ]);
}

/** Retry and Re-run review read GitHub, so they answer 202 with a run; the queue is faked, so this runs the job. */
function appRunTaskAction(string $route, YakTask $task): ActionRun
{
    test()->postJson(appTaskPath($task, "/{$route}"), [], test()->headers)->assertStatus(202)->assertJsonPath('status', 'queued');
    runPushedJobs(RunThreadTaskActionJob::class);

    return ActionRun::query()->where('kind', "task.{$route}")->latest('id')->firstOrFail();
}

function appCiTimeoutTask(): YakTask
{
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'example/api', 'github_full_name' => 'example/api', 'ci_system' => 'github_actions']);

    return appDetailActionTask(['branch_name' => 'yak/upgrade-payments-sdk', 'attempts' => 1, 'error_log' => TimeoutAwaitingCiCommand::TIMEOUT_ERROR_PREFIX . ' 30 minutes']);
}

/**
 * What GitHub answers about the branch of the CI timeout task. An override replaces the answer with the same pattern.
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<string>  $conclusions  one workflow run for each
 */
function appCiGitHub(array $overrides = [], array $conclusions = ['failure']): void
{
    $runs = array_map(fn (int $index, string $conclusion): array => ['id' => $index + 2, 'head_sha' => 'new222', 'status' => 'completed', 'conclusion' => $conclusion], array_keys($conclusions), $conclusions);

    Http::fake($overrides + [
        'api.github.com/repos/example/api/branches/*' => Http::response(['commit' => ['sha' => 'new222']]),
        'api.github.com/repos/example/api/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/example/api/actions/runs?*' => Http::response(['workflow_runs' => $runs]),
    ]);
}

/** @param  array<string, mixed>  $attributes */
function appReviewRunTask(array $attributes = []): YakTask
{
    return appDetailActionTask($attributes + ['mode' => TaskMode::Review, 'status' => TaskStatus::Success, 'context' => json_encode(['pr_number' => 41])]);
}

function appReviewGitHub(mixed $answer): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + ['api.github.com/repos/*' => $answer]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    Queue::fake();
    $this->user = User::factory()->create(['name' => 'Test person']);
    $this->headers = phoneHeadersFor($this->user);
});

it('retries a failed task once, in the background', function () {
    $task = appDetailActionTask();

    $first = $this->postJson(appTaskPath($task, '/retry'), [], $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued')->assertJsonPath('run.status', 'pending');
    expect($task->fresh()->status)->toBe(TaskStatus::Failed);
    runPushedJobs(RunThreadTaskActionJob::class);
    appRunTaskAction('retry', $task);
    Queue::assertPushed(RunYakJob::class, 1);

    $task->refresh()->update(['status' => TaskStatus::Running]);
    appRunTaskAction('retry', $task);
    Queue::assertPushed(RunYakJob::class, 1);
    ContractFixture::assertMatches('app', 'task-retry', $first->json(), ['run.id', 'run.startedAt', 'run.finishedAt']);
});

it('runs the action on each of two tasks of a thread, and joins a repeat on the same task', function (string $route) {
    $thread = Thread::factory()->create(['created_by_user_id' => $this->user->id]);
    $earlier = appDetailActionTask(['thread_id' => $thread->id]);
    $head = appDetailActionTask(['public_id' => 'q2w3e4rt', 'thread_id' => $thread->id]);
    $press = fn (YakTask $task): array => $this->postJson(appTaskPath($task, "/{$route}"), [], $this->headers)->assertStatus(202)->json('run');

    $earlierRun = $press($earlier);
    $headRun = $press($head);

    expect($press($earlier)['id'])->toBe($earlierRun['id'])
        ->and($press($head)['id'])->toBe($headRun['id'])
        ->and($earlierRun['kind'])->toBe("task.{$route}:t{$earlier->id}")
        // The thread page finds the run of its head task by the plain kind.
        ->and($headRun['kind'])->toBe("task.{$route}");
    expect(Queue::pushed(RunThreadTaskActionJob::class)->pluck('taskId')->all())->toBe([$earlier->id, $head->id]);
})->with(['retry', 'rerun-review']);

it('refuses to retry or cancel a finished task', function () {
    $task = appDetailActionTask(['status' => TaskStatus::Success]);

    expect(appRunTaskAction('retry', $task))->status->toBe('failed')->result->toMatchArray(['reason' => 'task_not_retryable']);
    $this->postJson(appTaskPath($task, '/cancel'), [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'task_not_cancellable');

    Queue::assertNotPushed(RunYakJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::Success);
});

it('resumes on the pushed branch and keeps the work', function () {
    $task = appDetailActionTask(['branch_name' => 'yak/upgrade-payments-sdk', 'attempts' => 2]);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);

    appRunTaskAction('retry', $task);
    appRunTaskAction('retry', $task);

    Queue::assertPushed(RetryYakJob::class, 1);
    Queue::assertNotPushed(RunYakJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::Retrying)->and($task->fresh()->attempts)->toBe(3);
});

it('uses a green build after a CI timeout, and checks the build once', function () {
    $task = appCiTimeoutTask();
    appCiGitHub(conclusions: ['success']);

    // The request asks GitHub nothing: the job does.
    $this->postJson(appTaskPath($task, '/retry'), [], $this->headers)->assertStatus(202);
    Http::assertNothingSent();
    appRunTaskAction('retry', $task);
    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi)->and($task->fresh()->error_log)->toBeNull();
    appRunTaskAction('retry', $task);

    Queue::assertPushed(ProcessCIResultJob::class, 1);
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job) => $job->passed && $job->commitSha === 'new222');
    Queue::assertNotPushed(RunYakJob::class);
});

it('reruns or falls back once when a second retry starts while the first reads GitHub', function (int $rerunStatus, TaskStatus $status, int $agentRetries) {
    $task = appCiTimeoutTask();
    $isNested = false;
    $reruns = 0;
    appCiGitHub([
        'api.github.com/repos/example/api/actions/runs/*/rerun-failed-jobs' => function () use (&$reruns, $rerunStatus) {
            $reruns++;

            return Http::response([], $rerunStatus);
        },
        'api.github.com/repos/example/api/actions/runs?*' => function () use (&$isNested, $task) {
            if (! $isNested) {
                $isNested = true;
                appRunTaskAction('retry', $task);
            }

            return Http::response(['workflow_runs' => [['id' => 2, 'head_sha' => 'new222', 'status' => 'completed', 'conclusion' => 'failure']]]);
        },
    ]);

    appRunTaskAction('retry', $task);

    expect($reruns)->toBe(1)->and($task->fresh()->status)->toBe($status);
    Queue::assertPushed(RetryYakJob::class, $agentRetries);
    Queue::assertNotPushed(RunYakJob::class);
})->with([
    'GitHub reruns' => [201, TaskStatus::AwaitingCi, 0],
    'GitHub refuses' => [403, TaskStatus::Retrying, 1],
]);

it('falls back to the agent retry on the branch when GitHub refuses the rerun for good, once', function (int $refusal) {
    $task = appCiTimeoutTask();
    appCiGitHub(['api.github.com/repos/example/api/actions/runs/*/rerun-failed-jobs' => Http::response(['message' => 'refused'], $refusal)]);

    appRunTaskAction('retry', $task);
    appRunTaskAction('retry', $task);

    expect($task->fresh()->status)->toBe(TaskStatus::Retrying)->and($task->fresh()->attempts)->toBe(2);
    expect(Http::recorded(fn ($request): bool => str_ends_with($request->url(), '/rerun-failed-jobs')))->toHaveCount(1);
    Queue::assertPushed(RetryYakJob::class, 1);
})->with([403, 404, 422]);

it('keeps waiting for CI when GitHub accepts one rerun and refuses another for good', function () {
    $task = appCiTimeoutTask();
    appCiGitHub([
        'api.github.com/repos/example/api/actions/runs/2/rerun-failed-jobs' => Http::response([], 201),
        'api.github.com/repos/example/api/actions/runs/3/rerun-failed-jobs' => Http::response(['message' => 'disabled'], 403),
    ], ['failure', 'failure']);

    appRunTaskAction('retry', $task);

    expect($task->fresh()->status)->toBe(TaskStatus::AwaitingCi);
    Queue::assertNotPushed(RetryYakJob::class);
    Queue::assertNotPushed(RunYakJob::class);
});

it('puts the task back when the rerun fails in passing', function (int $status, array $headers) {
    $task = appCiTimeoutTask();
    appCiGitHub(['api.github.com/repos/example/api/actions/runs/*/rerun-failed-jobs' => Http::response(['message' => 'busy'], $status, $headers)]);

    expect(appRunTaskAction('retry', $task)->status)->toBe('failed');

    expect($task->fresh()->status)->toBe(TaskStatus::Failed)->and($task->fresh()->error_log)->toStartWith(TimeoutAwaitingCiCommand::TIMEOUT_ERROR_PREFIX);
    Queue::assertNotPushed(RetryYakJob::class);
    Queue::assertNotPushed(RunYakJob::class);
})->with([
    'server error' => [500, []],
    'bad gateway' => [502, []],
    'too many requests' => [429, []],
    'rate limit with a wait' => [403, ['retry-after' => '30']],
    'rate limit used up' => [403, ['x-ratelimit-remaining' => '0']],
]);

it('leaves the task failed when the resume job cannot be queued', function () {
    $task = appDetailActionTask(['branch_name' => 'yak/upgrade-payments-sdk', 'attempts' => 2, 'error_log' => 'CI failed']);
    TaskLog::factory()->create(['yak_task_id' => $task->id, 'message' => ProcessCIResultJob::RESULT_LOG_MESSAGE]);
    $this->postJson(appTaskPath($task, '/retry'), [], $this->headers)->assertStatus(202);
    $jobs = Queue::pushed(RunThreadTaskActionJob::class);
    Queue::shouldReceive('push')->andThrow(new RuntimeException('redis down'));
    Queue::shouldReceive('connection')->andReturnSelf();

    $jobs->each->handle();

    expect(ActionRun::query()->where('kind', 'task.retry')->latest('id')->first())->status->toBe('failed');
    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Failed)->and($task->attempts)->toBe(2)->and($task->error_log)->toBe('CI failed')
        ->and($task->logs()->where('message', 'Could not restart the task, it stays failed')->exists())->toBeTrue();
});

it('cancels once and answers the same for a repeat', function () {
    $this->partialMock(IncusSandboxManager::class)->shouldReceive('destroy')->once();
    $task = appDetailActionTask(['status' => TaskStatus::Running]);

    $first = $this->postJson(appTaskPath($task, '/cancel'), [], $this->headers)->assertOk()->assertExactJson(['status' => 'cancelled']);
    $this->postJson(appTaskPath($task, '/cancel'), [], $this->headers)->assertOk()->assertExactJson(['status' => 'cancelled']);

    Queue::assertPushed(SendNotificationJob::class, 1);
    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
    ContractFixture::assertMatches('app', 'task-cancel', $first->json());
});

it('queues the review again, in the background', function () {
    linkGitHubPerson();
    appReviewGitHub(Http::response([
        'number' => 41, 'head' => ['sha' => 'abc123', 'ref' => 'feature/x', 'repo' => ['full_name' => 'acme/api']], 'base' => ['sha' => 'def456', 'ref' => 'main'],
        'user' => ['login' => 'test-person', 'id' => TEST_GITHUB_PERSON_ID], 'title' => 'Upgrade the payments SDK', 'body' => 'Body',
    ]));
    $task = appReviewRunTask();

    $response = $this->postJson(appTaskPath($task, '/rerun-review'), [], $this->headers)->assertStatus(202)->assertJsonPath('status', 'queued');
    Queue::assertNotPushed(RunYakReviewJob::class);
    runPushedJobs(RunThreadTaskActionJob::class);

    Queue::assertPushed(RunYakReviewJob::class, 1);
    expect($task->fresh()->status)->toBe(TaskStatus::Pending);
    ContractFixture::assertMatches('app', 'task-rerun-review', $response->json(), ['run.id', 'run.startedAt', 'run.finishedAt']);
});

it('refuses to re-run what is not a review, is queued already or has an unknown pull request', function () {
    expect(appRunTaskAction('rerun-review', appDetailActionTask())->result['reason'])->toBe('not_a_review');
    expect(appRunTaskAction('rerun-review', appReviewRunTask(['public_id' => 'q2w3e4rt', 'status' => TaskStatus::Pending]))->result['reason'])->toBe('review_already_queued');
    expect(appRunTaskAction('rerun-review', appReviewRunTask(['public_id' => 'z8x7c6vb', 'context' => json_encode([])]))->result['reason'])->toBe('pull_request_unknown');

    Queue::assertNotPushed(RunYakReviewJob::class);
});

it('fails the review run when GitHub does not answer and leaves the task alone', function (string $case) {
    appReviewGitHub($case === 'error' ? Http::response('boom', 500) : fn () => throw new ConnectionException('timed out'));
    $task = appReviewRunTask();

    $run = appRunTaskAction('rerun-review', $task);

    expect($run)->status->toBe('failed')->and(json_encode($run->toArray()))->not->toContain('timed out');
    Queue::assertNotPushed(RunYakReviewJob::class);
    expect($task->fresh()->status)->toBe(TaskStatus::Success);
})->with(['error', 'timeout']);

it('queues one render for the same footage until that render ends', function () {
    $task = appDetailActionTask(['status' => TaskStatus::Success]);
    $path = appTaskPath($task, '/retry-render');
    $this->postJson($path, [], $this->headers)->assertStatus(409)->assertJsonPath('error', 'nothing_to_render');
    Queue::assertNothingPushed();
    $raw = Artifact::factory()->for($task, 'task')->create(['role' => 'raw', 'type' => 'video']);

    $first = $this->postJson($path, [], $this->headers)->assertOk()->assertExactJson(['status' => 'rendering']);
    ContractFixture::assertMatches('app', 'task-retry-render', $first->json());
    $this->travel(29)->minutes();
    $this->postJson($path, [], $this->headers)->assertOk()->assertExactJson(['status' => 'rendering']);
    Queue::assertPushed(RenderVideoJob::class, 1);

    // Older than thirty minutes counts as gone.
    $this->travel(2)->minutes();
    $this->postJson($path, [], $this->headers)->assertOk();
    Queue::assertPushed(RenderVideoJob::class, 2);

    // A render that ran, and one that failed for good, both free the footage.
    $this->mock(VideoRenderer::class)->shouldNotReceive('render');
    (new RenderVideoJob($raw->id))->handle(app(VideoRenderer::class));
    expect($raw->fresh()->render_requested_at)->toBeNull();
    $this->postJson($path, [], $this->headers)->assertOk();
    Queue::assertPushed(RenderVideoJob::class, 3);
    (new RenderVideoJob($raw->id))->failed(new RuntimeException('renderer crashed'));
    expect($raw->fresh()->render_requested_at)->toBeNull();
});

it('keeps the render request while a failed attempt waits for its second try', function () {
    Storage::fake('artifacts');
    $task = appDetailActionTask(['status' => TaskStatus::Success]);
    $raw = Artifact::factory()->for($task, 'task')->create(['role' => 'raw', 'type' => 'video', 'filename' => 'walkthrough.webm', 'disk_path' => "{$task->id}/walkthrough.webm"]);
    Storage::disk('artifacts')->put("{$task->id}/walkthrough.webm", 'webm-bytes');
    Storage::disk('artifacts')->put("{$task->id}/storyboard.json", json_encode(['version' => 1, 'plan' => (object) [], 'events' => []]));
    $this->mock(VideoRenderer::class)->shouldReceive('render')->andThrow(new RuntimeException('renderer crashed'));
    $this->postJson(appTaskPath($task, '/retry-render'), [], $this->headers)->assertOk();

    expect(fn () => (new RenderVideoJob($raw->id))->handle(app(VideoRenderer::class)))->toThrow(RuntimeException::class);

    $this->postJson(appTaskPath($task, '/retry-render'), [], $this->headers)->assertOk()->assertExactJson(['status' => 'rendering']);
    Queue::assertPushed(RenderVideoJob::class, 1);
});

it('answers 503 and releases the render claim when the render cannot be queued', function () {
    $task = appDetailActionTask(['status' => TaskStatus::Success]);
    $raw = Artifact::factory()->for($task, 'task')->create(['role' => 'raw', 'type' => 'video']);
    Queue::shouldReceive('push')->andThrow(new RuntimeException('redis down'));
    Queue::shouldReceive('connection')->andReturnSelf();

    $this->postJson(appTaskPath($task, '/retry-render'), [], $this->headers)->assertStatus(503)->assertJsonPath('error', 'unavailable');

    expect($raw->fresh()->render_requested_at)->toBeNull();
});

it('moves a task to another active repository, once', function () {
    Repository::factory()->create(['slug' => 'example/web', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'example/old', 'is_active' => false]);
    $task = appDetailActionTask(['status' => TaskStatus::Running]);
    $this->partialMock(IncusSandboxManager::class)->shouldReceive('destroy')->once();
    $path = appTaskPath($task, '/reroute');

    foreach ([['repo' => 'example/old'], ['repo' => str_repeat('a', 256)], []] as $body) {
        $this->postJson($path, $body, $this->headers)->assertStatus(422)->assertJsonPath('error', 'validation_failed')->assertJsonStructure(['details' => ['errors' => ['repo']]]);
    }
    $response = $this->postJson($path, ['repo' => 'example/web'], $this->headers)->assertOk()->assertExactJson(['status' => 'moved']);
    $this->postJson($path, ['repo' => 'example/web'], $this->headers)->assertOk()->assertExactJson(['status' => 'moved']);

    Queue::assertPushed(RunYakJob::class, 1);
    expect($task->fresh()->repo)->toBe('example/web')->and($task->fresh()->status)->toBe(TaskStatus::Pending);
    ContractFixture::assertMatches('app', 'task-reroute', $response->json());
});

it('refuses to move a task that has a pull request', function () {
    Repository::factory()->create(['slug' => 'example/web', 'is_active' => true]);
    $task = appDetailActionTask(['pr_url' => 'https://github.com/example/api/pull/41']);

    $this->postJson(appTaskPath($task, '/reroute'), ['repo' => 'example/web'], $this->headers)->assertStatus(409)->assertJsonPath('error', 'task_not_reroutable');
});

it('answers 503 unavailable when a write waits too long for the task lock', function () {
    $task = appDetailActionTask(['status' => TaskStatus::Running]);
    YakTask::updating(fn () => throw tap(new QueryException('mysql', 'select 1', [], new PDOException('Lock wait timeout exceeded')), fn ($exception) => $exception->errorInfo = [null, 1205, 'Lock wait timeout exceeded']));

    $this->postJson(appTaskPath($task, '/cancel'), [], $this->headers)->assertStatus(503)
        ->assertJsonPath('error', 'unavailable')
        ->assertJsonPath('message', 'Yak is still handling another request for this task. Try again in a moment.');
});

it('answers a task that vanished before the lock like a missing one', function () {
    $task = appDetailActionTask();
    $missing = $this->postJson(appTaskPath((clone $task)->forceFill(['public_id' => 'nope0000']), '/retry'), [], $this->headers)->assertNotFound();
    YakTask::retrieved(fn () => YakTask::withoutGlobalScopes()->whereKey($task->id)->delete());

    $vanished = $this->postJson(appTaskPath($task, '/cancel'), [], $this->headers)->assertNotFound();

    expect($vanished->json())->toBe($missing->json());
});
