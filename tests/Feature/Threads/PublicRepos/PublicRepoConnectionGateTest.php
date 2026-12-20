<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\ConnectionsOffReason;
use App\Enums\ThreadSource;
use App\Jobs\Connections\CallConnectionJob;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ThreadConnections;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\PublicRepos\PublicRepoConnectionGate;
use App\Services\Threads\YakToolRouter;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->repository = Repository::factory()->public()->create(['slug' => 'acme/storefront']);
    $this->dana = User::factory()->create(['name' => 'Dana Lee', 'github_id' => 101]);
    $this->sam = User::factory()->create(['name' => 'Sam Roe', 'github_id' => 102]);
    Connection::factory()->create(['tools' => [['name' => 'read_report', 'description' => 'Reads.', 'inputSchema' => ['type' => 'object']]]]);
    publicGateGrant($this->dana);
});

function publicGateGrant(User $user, string $access = 'write'): void
{
    RemoteRead::put('co-owner-write-access:' . Repository::query()->where('slug', 'acme/storefront')->value('id') . ":{$user->github_id}", $access);
}

function publicGateThread(array $attributes = []): Thread
{
    return Thread::factory()->private(test()->dana)->create(['repo' => 'acme/storefront', 'source' => ThreadSource::Dashboard, ...$attributes]);
}

it('keeps connections on when a person started the thread, every participant can write and the turn is from a person', function (): void {
    $thread = publicGateThread();
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => test()->dana->id]);

    $privateThread = Thread::factory()->create(['repo' => Repository::factory()->create()->slug]);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread))->toBeNull()
        ->and(app(ThreadConnections::class)->startLine($thread))->toBe(app(ThreadConnections::class)->startLine($privateThread));
});

it('turns connections off when a sentry alert started the thread', function (): void {
    $thread = publicGateThread(['source' => ThreadSource::Sentry]);

    $off = app(PublicRepoConnectionGate::class)->offReason($thread);

    expect($off['reason'])->toBe(ConnectionsOffReason::StartedByOutside)
        ->and($off['text'])->toBe('Started by a Sentry alert')
        ->and(app(ThreadConnections::class)->startLine($thread))->toBe([]);
});

it('turns connections off when a participant has no write access, naming the first one', function (): void {
    $thread = publicGateThread();
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    publicGateGrant($this->sam, 'read');

    $off = app(PublicRepoConnectionGate::class)->offReason($thread);

    expect($off['reason'])->toBe(ConnectionsOffReason::PersonWithoutWriteAccess)
        ->and($off['text'])->toBe('Sam joined without write access')
        ->and(app(ThreadConnections::class)->startLine($thread))->toBe([]);
});

it('counts a participant whose access is not read yet as without write access, without asking GitHub', function (): void {
    $thread = publicGateThread();
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread)['reason'])->toBe(ConnectionsOffReason::PersonWithoutWriteAccess);
    Http::assertNothingSent();
});

it('changes the fingerprint between on and off', function (): void {
    $thread = publicGateThread();
    $on = app(ThreadConnections::class)->fingerprint($thread);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    publicGateGrant($this->sam, 'read');

    expect(app(ThreadConnections::class)->fingerprint($thread))->not->toBe($on);
});

it('has no reason for a thread without public-repo limits', function (): void {
    $thread = Thread::factory()->create(['repo' => Repository::factory()->create()->slug, 'source' => ThreadSource::Sentry]);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread))->toBeNull();
});

function publicGateTurn(Thread $thread, string $source): void
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'started_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => $source, 'author_user_id' => null]);
}

it('turns connections off for a turn that an automation started', function (): void {
    $thread = publicGateThread();
    publicGateTurn($thread, 'automation');

    $off = app(PublicRepoConnectionGate::class)->offReason($thread);

    expect($off['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson)
        ->and($off['text'])->toBe('Turn started by an automation');
});

it('lets a connection call through the public-repo router only while the gate is open', function (): void {
    Queue::fake();
    $thread = publicGateThread();
    $call = fn () => app(YakToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => 'nope', 'tool' => 'x', 'arguments' => []]));

    expect($call()->content)->toBe('There is no connection called nope.');

    publicGateTurn($thread, 'automation');

    expect($call()->content)->toContain('connection_call is off');
});

it('has the call job refuse only when the gate is closed at call time', function (): void {
    $connection = Connection::factory()->create(['slug' => 'analytics']);
    $thread = publicGateThread(['runner_generation' => 1]);
    $run = function () use ($thread, $connection): void {
        $callId = (string) Str::uuid();
        DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => $callId, 'generation' => 1, 'tool' => 'connection_call', 'created_at' => now(), 'updated_at' => now()]);
        Http::fake(['*' => Http::response('', 500)]);
        app()->call([new CallConnectionJob($thread->id, $callId, $connection->id, test()->dana->id, 'read_report', []), 'handle']);
    };

    publicGateTurn($thread, 'automation');
    $run();

    expect(DB::table('thread_tool_calls')->where('thread_id', $thread->id)->value('answered_at'))->not->toBeNull();
    Http::assertNothingSent();
});

it('says connections are on in the prompt only while the gate is open', function (): void {
    $thread = publicGateThread();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo]);

    expect(YakPromptBuilder::refreshThreadSystemPrompt($thread))->toContain('Connections stay on for this turn');

    publicGateTurn($thread, 'automation');

    expect(YakPromptBuilder::refreshThreadSystemPrompt($thread->fresh()))->not->toContain('Connections stay on')->toContain('connections, other threads');
});
