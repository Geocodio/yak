<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Http\Resources\ThreadActionRunsData;
use App\Jobs\Threads\CloseThreadJob;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\ThreadStar;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ContractFixture;

/** @return array{0: Thread, 1: User, 2: array<string, string>} */
function managedThread(array $state = []): array
{
    $user = User::factory()->create(['name' => 'Test person']);
    $thread = Thread::factory()->create(['title' => 'Retry failed uploads', 'repo' => 'example/api', 'created_by_user_id' => $user->id, ...$state]);

    return [$thread, $user, phoneHeadersFor($user)];
}

it('stars and unstars a thread once and answers with its list row', function () {
    [$thread, $user, $headers] = managedThread();
    $path = appThreadPath($thread, '/star');

    $first = $this->postJson($path, ['starred' => true], $headers)->assertOk()
        ->assertJsonPath('id', $thread->public_id)->assertJsonPath('type', 'thread')->assertJsonPath('isStarred', true)
        ->assertJsonPath('source.key', 'dashboard')->assertJsonPath('source.label', 'Dashboard');
    $this->postJson($path, ['starred' => true], $headers)->assertOk()->assertJsonPath('isStarred', true);
    expect(ThreadStar::query()->where(['thread_id' => $thread->id, 'user_id' => $user->id])->count())->toBe(1);
    ContractFixture::assertMatches('app', 'thread-star', $first->json(), ['id', 'lastActivityAt']);

    $this->postJson($path, ['starred' => false], $headers)->assertOk()->assertJsonPath('isStarred', false);
    $this->postJson($path, ['starred' => false], $headers)->assertOk()->assertJsonPath('isStarred', false);
    expect(ThreadStar::query()->count())->toBe(0);

    foreach ([[], ['starred' => 'maybe']] as $body) {
        $this->postJson($path, $body, $headers)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['starred']]]);
    }
});

it('closes a thread once and answers with its list row', function () {
    [$thread, , $headers] = managedThread();
    $path = appThreadPath($thread, '/close');

    Queue::fake();
    $response = $this->postJson($path, [], $headers)->assertStatus(202)
        ->assertJsonPath('id', $thread->public_id)->assertJsonPath('status', 'closing')->assertJsonPath('run.kind', 'thread.close')->assertJsonPath('run.status', 'pending');
    $this->postJson($path, [], $headers)->assertStatus(202)->assertJsonPath('run.id', $response->json('run.id'));
    Queue::assertPushed(CloseThreadJob::class, 1);
    expect($thread->fresh()->status)->toBe(ThreadStatus::Open);

    runPushedJobs(CloseThreadJob::class);

    expect($thread->fresh()->status)->toBe(ThreadStatus::Closed)->and($thread->fresh()->close_reason)->toBe('manual');
    ContractFixture::assertMatches('app', 'thread-close', $response->json(), ['id', 'lastActivityAt', 'run.id', 'run.startedAt', 'run.finishedAt']);
});

it('lets a teammate delete a team thread with its sub-threads and then answers 404 for it', function () {
    [$thread] = managedThread();
    $child = Thread::factory()->child($thread)->create();
    $headers = phoneHeadersFor(User::factory()->create());

    $response = $this->deleteJson(appThreadPath($thread), [], $headers)->assertStatus(202)
        ->assertJsonPath('status', 'deleting')->assertJsonPath('id', $thread->public_id)->assertJsonPath('run.status', 'pending');

    expect(Thread::query()->withoutGlobalScopes()->whereIn('id', [$thread->id, $child->id])->count())->toBe(0);
    $this->getJson(appThreadPath($thread), $headers)->assertNotFound();
    $this->deleteJson(appThreadPath($thread), [], $headers)->assertNotFound();
    $this->postJson(appThreadPath($thread, '/close'), [], $headers)->assertNotFound();
    ContractFixture::assertMatches('app', 'thread-deleted', $response->json(), ['id', 'run.id', 'run.kind', 'run.startedAt', 'run.finishedAt']);
});

it('stars, closes and deletes a sub-thread alone, with the privacy of its main thread', function () {
    $owner = User::factory()->create();
    $root = privateThreadOf($owner, ['title' => 'Root']);
    $child = Thread::factory()->child($root)->create(['title' => 'Child']);
    $headers = phoneHeadersFor($owner);

    $this->postJson(appThreadPath($child, '/star'), ['starred' => true], $headers)->assertOk()
        ->assertJsonPath('id', $child->public_id)->assertJsonPath('isStarred', true)->assertJsonPath('isPrivate', true)->assertJsonPath('canDelete', false);
    $this->postJson(appThreadPath($child, '/close'), [], $headers)->assertStatus(202)->assertJsonPath('status', 'closed')->assertJsonPath('isPrivate', true);
    expect($root->fresh()->status)->toBe(ThreadStatus::Open);

    $this->deleteJson(appThreadPath($child), [], $headers)->assertStatus(202);
    expect(Thread::query()->withoutGlobalScopes()->whereKey($child->id)->exists())->toBeFalse()
        ->and(Thread::query()->withoutGlobalScopes()->whereKey($root->id)->exists())->toBeTrue();
});

it('keeps the thread and says so when a sandbox cannot be destroyed', function () {
    [$thread, , $headers] = managedThread(['sandbox_state' => ThreadSandboxState::Running]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy');

    $this->deleteJson(appThreadPath($thread), [], $headers)->assertStatus(202);

    $run = ActionRun::query()->where('kind', ThreadActionRunsData::deleteKind($thread))->sole();
    expect($run)->status->toBe('failed')->message->toBe('The sandbox could not be destroyed yet. Try again in a moment.')
        ->and(Thread::query()->whereKey($thread->id)->exists())->toBeTrue()->and(YakTask::query()->whereKey($task->id)->exists())->toBeTrue();
});

it('shows no SQL text when the database fails inside the deletion', function () {
    [$thread, , $headers] = managedThread();
    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->andThrow(new QueryException('mysql', 'select secret_column from threads', [], new RuntimeException('SQLSTATE[HY000] secret_column')));

    $response = $this->deleteJson(appThreadPath($thread), [], $headers)->assertStatus(202);

    $run = ActionRun::query()->where('kind', ThreadActionRunsData::deleteKind($thread))->sole();
    expect($run->status)->toBe('failed')
        ->and($response->getContent() . $run->message)->not->toContain('secret_column');
});

it('does not refuse a deletion for a failure after the rows were removed', function () {
    [$thread, , $headers] = managedThread();
    $this->mock(BrokerStreams::class)->shouldReceive('unregister')->andThrow(new RuntimeException('broker said secret'));

    $response = $this->deleteJson(appThreadPath($thread), [], $headers);

    expect($response->status())->not->toBe(409)->and($response->getContent())->not->toContain('secret')
        ->and(Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->exists())->toBeFalse();
});
