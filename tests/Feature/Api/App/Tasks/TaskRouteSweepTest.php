<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Models\Artifact;
use App\Models\CoOwnerRequest;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\VisibilityRoutes;

/**
 * Probes for every app route that takes `{task}`, except the signed media routes (they carry no phone token).
 *
 * @return array<string, array{method: string, path: string, isDrive: bool, body: array<string, mixed>}>
 */
function appTaskProbes(): array
{
    $probe = VisibilityRoutes::probe(...);

    return [
        'app.tasks.show' => $probe('GET', '/tasks/{task}', false),
        'app.tasks.co-owner.candidates' => $probe('GET', '/tasks/{task}/co-owner/candidates', false),
        'app.tasks.retry' => $probe('POST', '/tasks/{task}/retry', true),
        'app.tasks.cancel' => $probe('POST', '/tasks/{task}/cancel', true),
        'app.tasks.rerun-review' => $probe('POST', '/tasks/{task}/rerun-review', true),
        'app.tasks.retry-render' => $probe('POST', '/tasks/{task}/retry-render', true),
        'app.tasks.reroute' => $probe('POST', '/tasks/{task}/reroute', true, ['repo' => 'example/web']),
        'app.tasks.co-owner.approve' => $probe('POST', '/tasks/{task}/co-owner/approve', true),
        'app.tasks.co-owner.request-changes' => $probe('POST', '/tasks/{task}/co-owner/request-changes', true, ['feedback' => 'Please add a test.']),
        'app.tasks.co-owner.reject' => $probe('POST', '/tasks/{task}/co-owner/reject', true),
        'app.tasks.co-owner.withdraw' => $probe('POST', '/tasks/{task}/co-owner/withdraw', true),
        'app.tasks.co-owner.tag' => $probe('POST', '/tasks/{task}/co-owner/tag', true, ['user_id' => 1]),
        'app.tasks.co-owner.decline' => $probe('POST', '/tasks/{task}/co-owner/decline', true),
        'app.tasks.clarification-answers.store' => $probe('POST', '/tasks/{task}/clarification-answers', true, ['answers' => [], 'note' => 'Use the second option.']),
    ];
}

/**
 * A task on a private thread with a co-owner request and a requested render.
 *
 * @return array{owner: User, thread: Thread, task: YakTask}
 */
function appSweepTask(): array
{
    $owner = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($owner, ['title' => 'Retry failed uploads', 'repo' => 'example/api']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'example/api', 'started_by_user_id' => $owner->id, 'public_id' => 'k3m9p2qa']);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'repository_id' => Repository::query()->where('slug', 'example/api')->value('id') ?? Repository::factory()->create(['slug' => 'example/api'])->id]);
    Artifact::factory()->create(['yak_task_id' => $task->id]);

    return ['owner' => $owner, 'thread' => $thread, 'task' => $task];
}

function appSweepRequest(array $probe, string $taskKey, array $headers): TestResponse
{
    $path = '/api/app/v1' . str_replace('{task}', $taskKey, $probe['path']);

    return test()->json($probe['method'], $path, $probe['body'], $headers);
}

/** Every task route answers this person exactly like a task that does not exist, by public and by numeric id. */
function assertAppTaskIsMissingFor(YakTask $task, User $person): void
{
    $headers = phoneHeadersFor($person);

    foreach (appTaskProbes() as $name => $probe) {
        $missing = appSweepRequest($probe, 'zzzzzzzz', $headers)->json();

        foreach ([$task->public_id, (string) $task->id] as $key) {
            $response = appSweepRequest($probe, $key, $headers);
            expect($response->status())->toBe(404, $name)->and($response->json())->toBe($missing, $name);
        }
    }
}

it('probes every app task route, and guards each action with drive rights', function () {
    $routes = VisibilityRoutes::applicationRoutes();
    $taskRoutes = collect(array_keys($routes))
        ->filter(fn (string $name): bool => str_starts_with($name, 'app.tasks.') || in_array($name, ['app.observations.index', 'app.media.task-attachments', 'app.media.pr-images'], true))
        ->values()->all();

    expect(array_values(array_diff($taskRoutes, VisibilityRoutes::groupNames('classified'))))->toBe([]);

    $needsTask = collect($taskRoutes)
        ->filter(fn (string $name): bool => str_contains($routes[$name]->uri(), '{task}') && ! str_starts_with($name, 'app.media.'))
        ->values()->all();

    expect(array_values(array_diff($needsTask, array_keys(appTaskProbes()))))->toBe([])
        ->and(array_values(array_diff(array_keys(appTaskProbes()), $taskRoutes)))->toBe([]);

    $unguarded = collect($needsTask)
        ->reject(fn (string $name): bool => in_array('GET', $routes[$name]->methods(), true) || in_array('task.drive', $routes[$name]->gatherMiddleware(), true))
        ->values()->all();

    expect($unguarded)->toBe([]);
});

it('answers a stranger on a private thread task exactly like a missing task, and changes nothing', function () {
    Queue::fake();
    ['task' => $task] = appSweepTask();
    $state = fn (): array => [DB::table('tasks')->pluck('status', 'id')->all(), DB::table('co_owner_requests')->pluck('status', 'id')->all(), DB::table('artifacts')->pluck('render_requested_at', 'id')->all()];
    $before = $state();

    assertAppTaskIsMissingFor($task, User::factory()->create());

    expect($state())->toBe($before);
    Queue::assertNothingPushed();
});

it('hides a task in a repository that the person cannot open, whatever the thread allows', function (string $case) {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'example/api']);
    ['owner' => $owner, 'thread' => $thread, 'task' => $task] = appSweepTask();
    $person = $case === 'shared private thread' ? shareThreadWith($thread, $owner) : User::factory()->create();
    if ($case === 'team thread') {
        $thread->update(['visibility' => 'team']);
    }
    if ($case === 'no thread') {
        $task->update(['thread_id' => null]);
    }
    letOpen($repository, RepositoryPermission::Write, $owner);
    askGitHubWhoOpensRepositories();

    assertAppTaskIsMissingFor($task, $person);
    Queue::assertNothingPushed();

    letOpen($repository, RepositoryPermission::Read, $person);
    askGitHubWhoOpensRepositories();
    $this->getJson(appTaskPath($task), phoneHeadersFor($person))->assertOk();
})->with(['team thread', 'shared private thread', 'no thread']);

it('lets a share recipient through to every task route', function () {
    Queue::fake();
    ['owner' => $owner, 'thread' => $thread, 'task' => $task] = appSweepTask();
    $headers = phoneHeadersFor(shareThreadWith($thread, $owner));

    foreach (appTaskProbes() as $name => $probe) {
        // A co-owner to tag must exist, or validation answers before the requester check.
        if (array_key_exists('user_id', $probe['body'])) {
            $probe['body']['user_id'] = $owner->id;
        }
        $response = appSweepRequest($probe, $task->public_id, $headers);

        if (! $probe['isDrive']) {
            expect($response->status())->toBe(200, $name);

            continue;
        }
        // Withdrawing, tagging and declining belong to the person who asked: the drive check passes and the requester check answers.
        assertReachesTheAction($response, in_array($name, ['app.tasks.co-owner.withdraw', 'app.tasks.co-owner.tag', 'app.tasks.co-owner.decline'], true) ? 'not_requester' : null);
    }
});

it('refuses every task action without drive rights', function () {
    Queue::fake();
    ['owner' => $owner, 'task' => $task] = appSweepTask();
    $this->partialMock(ThreadAccess::class)->shouldReceive('canDrive')->andReturn(false);
    $headers = phoneHeadersFor($owner);

    foreach (array_filter(appTaskProbes(), fn (array $probe): bool => $probe['isDrive']) as $name => $probe) {
        expect(appSweepRequest($probe, $task->public_id, $headers)->status())->toBe(403, $name);
    }
    Queue::assertNothingPushed();
});

it('keeps hidden tasks out of the lists, counts and options', function (string $why) {
    $secret = Repository::factory()->create(['slug' => 'example/secret']);
    $open = Repository::factory()->create(['slug' => 'example/api']);
    $viewer = User::factory()->create();
    $owner = User::factory()->create();
    $thread = $why === 'private thread' ? privateThreadOf($owner, ['repo' => 'example/secret']) : Thread::factory()->create(['repo' => 'example/secret']);
    $task = YakTask::factory()->create(['public_id' => 'k3m9p2qa', 'thread_id' => $thread->id, 'started_by_user_id' => $owner->id, 'description' => 'Hidden upgrade', 'repo' => 'example/secret', 'source' => 'secretsource']);
    YakTask::factory()->create(['public_id' => 'v1s1bl3x', 'started_by_user_id' => $viewer->id, 'description' => 'Visible cleanup', 'repo' => 'example/api', 'source' => 'slack', 'thread_id' => null]);
    // One hidden task for each of the other tabs, so that their lists and counts have something to leave out.
    foreach ([TaskMode::Review, TaskMode::Setup] as $mode) {
        YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $owner->id, 'description' => 'Hidden upgrade', 'repo' => 'example/secret', 'mode' => $mode]);
    }
    Observation::factory()->create(['yak_task_id' => $task->id, 'repo' => 'example/api', 'summary' => 'Visible observation']);
    $secrets = ['Hidden upgrade', 'k3m9p2qa', 'secretsource'];
    if ($why === 'closed repository') {
        Observation::factory()->create(['repo' => 'example/secret', 'summary' => 'Hidden upgrade observation']);
        letOpen($secret, RepositoryPermission::Write, $owner);
        letOpen($open, RepositoryPermission::Write, $viewer);
        askGitHubWhoOpensRepositories();
        $secrets[] = 'example/secret';
    }
    $headers = phoneHeadersFor($viewer);

    foreach (['tasks', 'tasks?tab=reviews', 'tasks?tab=setup', 'tasks?search=Hidden', 'observations'] as $path) {
        $content = str_replace('\\/', '/', (string) $this->getJson("/api/app/v1/{$path}", $headers)->assertOk()->getContent());

        foreach ($secrets as $text) {
            expect($content)->not->toContain($text);
        }
    }
    $this->getJson('/api/app/v1/tasks', $headers)->assertJsonPath('counts.tasks', 1)->assertJsonPath('counts.reviews', 0)->assertJsonPath('counts.setup', 0)->assertJsonPath('tasks.0.id', 'v1s1bl3x');
    $this->getJson('/api/app/v1/observations', $headers)->assertJsonPath('observations.0.summary', 'Visible observation')->assertJsonPath('observations.0.taskId', null);
})->with(['private thread', 'closed repository']);
