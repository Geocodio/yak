<?php

use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\ThreadDiffFile;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Illuminate\Support\Facades\Queue;

/**
 * Every changes route of a thread, for one of its diff files and one of its repository rows.
 *
 * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
 */
function changesRoutes(int $fileId, int $rowId): array
{
    return [
        ['GET', '/diff', []],
        ['GET', "/diff/files/{$fileId}", []],
        ['POST', '/pull-request', ['acknowledged_private_publish' => true]],
        ['GET', '/pull-requests', []],
        ['PUT', '/pull-requests/order', ['order' => [$rowId]]],
        ['POST', "/pull-requests/{$rowId}/fix", []],
        ['POST', '/pull-requests/merge', []],
    ];
}

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create(['name' => 'Test person']);
});

it('lets a share recipient read and change what the owner can, but not publish a private thread first', function () {
    $thread = threadWithChanges($this->owner);
    $headers = phoneHeadersFor(shareThreadWith($thread, $this->owner));
    $file = $thread->diff->files()->first();
    $row = $thread->repositories()->first();
    $row->update(['pull_request_number' => 41, 'pull_request_state' => 'open', 'pull_request_url' => 'https://github.com/example/api/pull/41', 'ci_status' => 'failing']);

    $this->getJson(appThreadPath($thread, '/diff'), $headers)->assertOk();
    $this->getJson(appThreadPath($thread, "/diff/files/{$file->id}"), $headers)->assertOk();
    $this->getJson(appThreadPath($thread, '/pull-requests'), $headers)->assertOk()->assertJsonPath('canDrive', true);
    assertReachesTheAction($this->putJson(appThreadPath($thread, '/pull-requests/order'), ['order' => [$row->id]], $headers));
    assertReachesTheAction($this->postJson(appThreadPath($thread, "/pull-requests/{$row->id}/fix"), [], $headers));
    assertReachesTheAction($this->postJson(appThreadPath($thread, '/pull-request'), [], $headers));

    $private = threadWithChanges($this->owner, ['public_id' => 'a1b2c3d4', 'name' => 'private-work', 'visibility' => 'private']);
    Queue::fake();
    $this->postJson(appThreadPath($private, '/pull-request'), ['acknowledged_private_publish' => true], phoneHeadersFor(shareThreadWith($private, $this->owner)))
        ->assertStatus(409)->assertJsonPath('error', 'owner_publishes');
    Queue::assertNothingPushed();
});

it('answers a hidden private thread exactly like a missing one on every route', function () {
    $private = threadWithChanges($this->owner, ['visibility' => 'private']);
    $private->repositories()->update(['pull_request_number' => 9, 'pull_request_url' => 'https://github.com/example/api/pull/9']);
    $file = $private->diff->files()->first();
    $stranger = phoneHeadersFor(User::factory()->create());

    foreach (changesRoutes($file->id, $private->repositories()->value('id')) as [$method, $suffix, $body]) {
        $missing = $this->json($method, '/api/app/v1/threads/zzzzzzzz' . $suffix, $body, $stranger)->assertNotFound()->getContent();

        foreach ([$private->public_id, $private->id] as $key) {
            expect($this->json($method, "/api/app/v1/threads/{$key}{$suffix}", $body, $stranger)->assertNotFound()->getContent())->toBe($missing);
        }
    }

    $this->getJson(appThreadPath($private), $stranger)->assertNotFound()->assertJsonMissingPath('pullRequests');
    Queue::assertNothingPushed();
});

it('hides a team thread from a person who cannot open its repository', function () {
    askGitHubWhoOpensRepositories();
    $thread = threadWithChanges($this->owner);
    $repository = Repository::factory()->create(['slug' => 'example/api', 'github_full_name' => 'example/api']);
    letOpen($repository, RepositoryPermission::Write, $this->owner);
    $outsider = phoneHeadersFor(User::factory()->create());
    $file = ThreadDiffFile::query()->first();

    foreach ([...changesRoutes($file->id, $thread->repositories()->value('id')), ['GET', '', []]] as [$method, $suffix, $body]) {
        $this->json($method, appThreadPath($thread, $suffix), $body, $outsider)->assertNotFound();
    }

    $this->getJson(appThreadPath($thread, '/diff'), phoneHeadersFor($this->owner))->assertOk();
    Queue::assertNothingPushed();
});

it('asks the thread rules on every route, not only the query that finds the thread', function () {
    $thread = threadWithChanges($this->owner);
    $row = $thread->repositories()->first();
    $row->update(['pull_request_number' => 41, 'pull_request_state' => 'open', 'ci_status' => 'failing']);
    $routes = changesRoutes($thread->diff->files()->value('id'), $row->id);
    $canSee = true;
    $this->partialMock(ThreadAccess::class, function ($mock) use (&$canSee) {
        $mock->shouldReceive('canDrive')->andReturnFalse();
        $mock->shouldReceive('canSee')->andReturnUsing(function () use (&$canSee) {
            return $canSee;
        });
    });
    $headers = phoneHeadersFor($this->owner);
    $statuses = fn (): array => array_map(fn (array $route): int => $this->json($route[0], appThreadPath($thread, $route[1]), $route[2], $headers)->status(), $routes);

    // Seeing is enough to read; changing needs the right to drive.
    expect($statuses())->toBe([200, 200, 403, 200, 403, 403, 403]);

    $canSee = false;
    expect($statuses())->toBe(array_fill(0, 7, 404));
    Queue::assertNothingPushed();
});
