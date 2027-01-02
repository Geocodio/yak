<?php

use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadStatus;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadStar;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

/**
 * The action routes of one group as [method, suffix, body, on the sub-thread]. A delete comes last, so the routes
 * before it still find the thread.
 *
 * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: bool}>
 */
function guardedThreadRoutes(string $group, int $userId): array
{
    $route = fn (string $method, string $suffix, array $body = [], bool $onChild = false): array => [$method, $suffix, $body, $onChild];

    return match ($group) {
        'stack' => [
            $route('GET', '/stack'),
            $route('GET', '/stack', onChild: true),
            $route('POST', '/stack/children', ['name' => 'scout', 'brief' => 'Look around.', 'kind' => 'research', 'send_key' => '3f6d2c1a-5b7e-4d89-a1c2-9e8f7a6b5c4d']),
            $route('PATCH', '/stack/limit', ['limit' => 1]),
            $route('POST', '/stack/take-over', onChild: true),
            $route('POST', '/stack/split', onChild: true),
            $route('POST', '/stack/drop', onChild: true),
            $route('POST', '/stack/stop'),
            $route('POST', '/stack/stop', onChild: true),
        ],
        'turn and management' => [
            $route('POST', '/stop'),
            $route('POST', '/continue'),
            $route('POST', '/restore/retry'),
            $route('POST', '/star', ['starred' => true]),
            $route('POST', '/close'),
            $route('DELETE', ''),
        ],
        'task' => [
            $route('GET', '/co-owner/candidates'),
            $route('POST', '/retry'),
            $route('POST', '/setup-and-continue'),
            $route('POST', '/request-review'),
            $route('POST', '/retry-render'),
            $route('POST', '/repository-answer', ['repo' => 'api']),
            $route('POST', '/co-owner/approve'),
            $route('POST', '/co-owner/request-changes', ['feedback' => 'Please keep the old webhook path.']),
            $route('POST', '/co-owner/reject'),
            $route('POST', '/co-owner/withdraw'),
            $route('POST', '/co-owner/check-access'),
            $route('POST', '/co-owner/tag', ['user_id' => $userId]),
            $route('POST', '/co-owner/decline'),
            $route('POST', '/cancel'),
            $route('POST', '/move', ['repo' => 'api']),
        ],
    };
}

it('answers like a missing thread to a person who may not see it, and lets one who may through', function (string $why, string $group) {
    Queue::fake();
    Process::fake();
    $web = Repository::factory()->create(['slug' => 'web']);
    $api = Repository::factory()->create(['slug' => 'api']);
    $owner = User::factory()->create();
    $outsider = User::factory()->create();
    $insider = User::factory()->create();
    $root = $why === 'private'
        ? privateThreadOf($owner, ['repo' => 'web'])
        : Thread::factory()->create(['repo' => 'web', 'created_by_user_id' => $owner->id]);
    $child = Thread::factory()->child($root)->create();
    $task = YakTask::factory()->create(['thread_id' => $root->id, 'repo' => 'web', 'status' => TaskStatus::Failed, 'started_by_user_id' => $owner->id]);

    if ($why === 'private') {
        app(ThreadSharing::class)->apply($root, $owner, ThreadShareMode::People, [$insider->id]);
    } else {
        // The team thread works in a repository that the outsider cannot open on GitHub.
        askGitHubWhoOpensRepositories();
        letOpen($web, RepositoryPermission::Write, $insider);
        letOpen($api, RepositoryPermission::Write, $insider, $outsider);
    }

    $routes = guardedThreadRoutes($group, $insider->id);
    $headers = phoneHeadersFor($outsider);
    $missing = $this->postJson('/api/app/v1/threads/zzzzzzzz/stop', [], $headers)->assertNotFound()->json();

    foreach ($routes as [$method, $suffix, $body, $onChild]) {
        $this->json($method, appThreadPath($onChild ? $child : $root, $suffix), $body, $headers)->assertNotFound()->assertExactJson($missing);
    }

    Queue::assertNothingPushed();
    expect($root->fresh()->status)->toBe(ThreadStatus::Open)
        ->and($root->fresh()->stack_stopped_at)->toBeNull()
        ->and($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and(ThreadStar::query()->count())->toBe(0);

    $headers = phoneHeadersFor($insider);
    foreach ($routes as [$method, $suffix, $body, $onChild]) {
        // Who may tag or decline is decided when the queued job runs.
        assertReachesTheAction($this->json($method, appThreadPath($onChild ? $child : $root, $suffix), $body, $headers));
    }
})->with(['private', 'closed repository'])->with(['stack', 'turn and management', 'task']);

it('refuses a request without a token, from a revoked phone and with a computer token', function (string $method, string $suffix) {
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $path = appThreadPath($thread, $suffix);

    $this->json($method, $path, [], ['X-Yak-Protocol' => '1'])->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');

    [$device, $headers] = phoneWithHeaders(['user_id' => $user->id]);
    $device->update(['revoked_at' => now()]);
    $this->json($method, $path, [], $headers)->assertUnauthorized()->assertJsonPath('error', 'device_revoked');

    [, $computerHeaders] = phoneWithHeaders(['user_id' => $user->id], isPhone: false);
    $this->json($method, $path, [], $computerHeaders)->assertUnauthorized()->assertJsonPath('error', 'invalid_token');
    expect($thread->fresh()->status)->toBe(ThreadStatus::Open);
})->with([
    ['GET', '/stack'],
    ['POST', '/stop'],
    ['DELETE', ''],
    ['POST', '/retry'],
]);
