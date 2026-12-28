<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\TurnSpeaker;
use App\DataTransferObjects\YakToolCall;
use App\Enums\BuiltInAutomation;
use App\Enums\ConnectionsOffReason;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\PublicRepoLimitsData;
use App\Jobs\Connections\CallConnectionJob;
use App\Jobs\RefreshRemoteReadJob;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\ConnectionCredential;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\ThreadParticipant;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInStarter;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Connections\ThreadConnections;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PublicRepos\PublicRepoConnectionGate;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadRecovery;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\YakToolRouter;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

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
    $thread = Thread::factory()->private(test()->dana)->create(['repo' => 'acme/storefront', 'source' => ThreadSource::Dashboard, ...$attributes]);
    publicGateTurn($thread, 'thread', test()->dana);

    return $thread;
}

/**
 * A public-repo thread of Dana, idle, with a text of Yak or Claude waiting in her name.
 *
 * @return array{0: Thread, 1: PendingSteeringMessage}
 */
function publicGateQueuedStackText(?string $cardKey = null, string $askedBySource = 'thread', ?string $betweenSource = null): array
{
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->byDefault();
    $account = ClaudeAccount::factory()->create();
    $thread = publicGateThread(['claude_account_id' => $account->id, 'model' => 'sonnet']);
    $thread->runs()->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
    YakTask::factory()->success()->create(['thread_id' => $thread->id, 'repo' => 'acme/storefront']);
    test()->dana->forceFill(['github_access_token' => 'token', 'github_refresh_token' => 'refresh'])->save();
    ThreadTurnMessage::query()->update(['source' => $askedBySource]);
    $card = match ($cardKey) {
        null => null,
        'github-link-' => ThreadGitHubLinkRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => test()->dana->id, 'state' => 'done', 'task_run_id' => $thread->runs()->max('id')]),
        default => ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => Connection::query()->value('id'), 'user_id' => test()->dana->id, 'decided_by_user_id' => test()->dana->id, 'kind' => 'sign_in', 'state' => 'allowed', 'task_run_id' => $thread->runs()->max('id')]),
    };

    if ($betweenSource !== null) {
        publicGateTurn($thread, $betweenSource, test()->dana);
        $thread->runs()->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
    }

    $request = app(ThreadTurns::class)->steer($thread->fresh(), 'Go on with the work.', null, null, source: PendingSteeringMessage::STACK_SOURCE, sendKey: $card === null ? null : $cardKey . $card->id, isQueueOnly: true, author: TurnSpeaker::betweenThreads(test()->dana));

    return [$thread->fresh(), $request];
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

it('offers the connections and says so in the prompt while an access is not read yet, and asks for it in the background', function (): void {
    Queue::fake();
    $thread = publicGateThread();
    $on = app(ThreadConnections::class)->startLine($thread);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    $prompt = fn (): string => YakPromptBuilder::threadSystemPrompt(YakTask::query()->where('thread_id', $thread->id)->firstOrFail(), $thread);

    expect($on)->not->toBe([])
        ->and(app(ThreadConnections::class)->startLine($thread))->toBe($on)
        ->and($prompt())->toContain('Connections stay on for this turn');
    Queue::assertPushed(RefreshRemoteReadJob::class);

    publicGateGrant($this->sam, 'read');

    expect(app(ThreadConnections::class)->startLine($thread))->toBe([])
        ->and($prompt())->not->toContain('Connections stay on for this turn');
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

/** Adds a message to the thread's current turn, or starts a new turn when `$startsTurn`. */
function publicGateTurn(Thread $thread, string $source, ?User $author = null, bool $startsTurn = true): void
{
    $run = $startsTurn || $thread->runs()->doesntExist()
        ? TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo])->id, 'thread_id' => $thread->id, 'started_at' => now()])
        : $thread->runs()->latest('id')->first();
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => $source, 'author_user_id' => $author?->id]);
}

/** The text of a connection card of Dana, in a turn of its own or in the running one. */
function publicGateCardTurn(Thread $thread, ?int $askedByRunId, bool $joins = false): void
{
    $card = ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => test()->dana->id, 'state' => 'done', 'task_run_id' => $askedByRunId]);
    publicGateTurn($thread, 'stack', test()->dana, startsTurn: ! $joins);
    ThreadTurnMessage::query()->latest('id')->first()->update(['send_key' => 'connection-ready-' . $card->id]);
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

it('has the call job ask GitHub about a person whose access is not read yet, and make the call when everybody can write', function (string $permission, bool $isCalled): void {
    resolveHostsPublicly();
    fakeMcpServer('Revenue: 42');
    $connection = Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics']);
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null]);
    $thread = publicGateThread(['runner_generation' => 1]);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('loginForUserId')->once()->andReturn('sam');
    $github->shouldReceive('collaboratorPermission')->once()->andReturn(['role_name' => $permission]);
    app()->instance(AppService::class, $github);
    $callId = (string) Str::uuid();
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => $callId, 'generation' => 1, 'tool' => 'connection_call', 'created_at' => now(), 'updated_at' => now()]);

    app()->call([new CallConnectionJob($thread->id, $callId, $connection->id, null, 'read_report', ['report' => 'sales']), 'handle']);

    $results = array_values(array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'tool_result'));
    expect($results)->toHaveCount(1)
        ->and($results[0]['content'])->toContain($isCalled ? 'Revenue: 42' : 'connection_call is off');
})->with(['everybody can write' => ['write', true], 'one person can only read' => ['read', false]]);

it('says connections are on in the prompt only while the gate is open', function (): void {
    $thread = publicGateThread();
    expect(YakPromptBuilder::refreshThreadSystemPrompt($thread))->toContain('Connections stay on for this turn');

    publicGateTurn($thread, 'automation');

    expect(YakPromptBuilder::refreshThreadSystemPrompt($thread->fresh()))->not->toContain('Connections stay on')->toContain('connections and automations are off');
});

it('fails closed for a turn with no message and for a repository that cannot be found', function (): void {
    $nobody = Thread::factory()->create(['repo' => 'acme/storefront', 'source' => ThreadSource::Dashboard, 'owner_user_id' => null]);
    $nobody->forceFill(['has_public_repo_limits' => true])->save();

    expect(app(PublicRepoConnectionGate::class)->offReason($nobody)['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);

    $thread = publicGateThread();
    $this->repository->update(['slug' => 'acme/renamed']);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['reason'])->toBe(ConnectionsOffReason::PersonWithoutWriteAccess);
});

it('is not a person turn without a Yak author or with a source outside the list', function (?string $source, bool $hasAuthor): void {
    $thread = publicGateThread();
    publicGateTurn($thread, $source ?? 'thread', $hasAuthor ? test()->dana : null, startsTurn: false);

    if ($source === null) {
        ThreadTurnMessage::query()->latest('id')->first()->update(['source' => null]);
    }

    expect(app(PublicRepoConnectionGate::class)->offReason($thread)['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);
})->with(['no author' => ['thread', false], 'slack' => ['slack', true], 'unknown' => ['whatever', true], 'null source' => [null, true]]);

it('asks for the write access of the person who sent the turn', function (): void {
    $thread = publicGateThread();
    publicGateTurn($thread, 'thread', $this->sam, startsTurn: false);

    $off = app(PublicRepoConnectionGate::class)->offReason($thread);

    expect($off['text'])->toBe('Sam joined without write access');

    publicGateGrant($this->sam);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread))->toBeNull();
});

it('closes the turn when a non-person message is steered into it, and does not open a closed one', function (): void {
    $thread = publicGateThread();
    publicGateTurn($thread, 'automation', null, startsTurn: false);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread)['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);

    $closed = publicGateThread();
    publicGateTurn($closed, 'sentry', null);
    publicGateTurn($closed, 'thread', test()->dana, startsTurn: false);

    expect(app(PublicRepoConnectionGate::class)->offReason($closed)['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);
});

it('sends the gated connections in the start_runner payload and never an MCP config path', function (bool $isOpen): void {
    $thread = publicGateThread(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running']);

    if (! $isOpen) {
        publicGateTurn($thread, 'automation');
    }

    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph');
    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class)))
        ->startRunner($thread, ClaudeAccount::factory()->create(), null, 'x');

    $start = app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start'];

    expect($start['mcpConfigPath'])->toBeNull()
        ->and(count($start['connections']))->toBe($isOpen ? 1 : 0);
})->with([true, false]);

it('keeps the origin of a turn through a recovery message, and a turn of recovery messages only is not a person', function (): void {
    $thread = publicGateThread();
    ThreadTurnMessage::factory()->create(['task_run_id' => $thread->runs()->latest('id')->value('id'), 'source' => null, 'author_user_id' => null, 'intent' => RunnerRecovery::INTENT]);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread))->toBeNull();

    $onlyRecovery = publicGateThread();
    ThreadTurnMessage::query()->where('task_run_id', $onlyRecovery->runs()->value('id'))->delete();
    ThreadTurnMessage::factory()->create(['task_run_id' => $onlyRecovery->runs()->value('id'), 'source' => null, 'author_user_id' => null, 'intent' => RunnerRecovery::INTENT]);

    expect(app(PublicRepoConnectionGate::class)->offReason($onlyRecovery)['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);
});

it('has no person to check when the turn has authors nobody can load', function (): void {
    $thread = publicGateThread();
    $gate = new ReflectionMethod(PublicRepoConnectionGate::class, 'people');
    $thread->forceFill(['owner_user_id' => null])->save();
    ThreadParticipant::query()->where('thread_id', $thread->id)->delete();

    expect($gate->invoke(app(PublicRepoConnectionGate::class), $thread->fresh(), []))->toBe([]);
});

it('never counts text of Claude that waited in the queue as a person turn, and still works for the person', function (): void {
    [$thread, $request] = publicGateQueuedStackText();

    app(ThreadTurns::class)->startRequest($thread->headTask(), $request->id);

    $run = $thread->runs()->latest('id')->first();
    $prompt = ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->first();
    expect($prompt->source)->toBe('stack')
        ->and($prompt->author_user_id)->toBe($this->dana->id)
        ->and($run->driver_user_id)->toBe($this->dana->id)
        ->and(TurnRequester::of($run)->user?->id)->toBe($this->dana->id)
        ->and(ThreadGhIdentity::for($thread->fresh())->person?->id)->toBe($this->dana->id)
        ->and(app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);
});

it('keeps the real source of every text a person did not type, and says in whose name it runs', function (string $source, string $writtenAs): void {
    $speaker = TurnSpeaker::person($this->dana, $source);

    expect($speaker->writtenAs)->toBe($writtenAs)->and($speaker->source)->toBe('thread');
})->with([
    ...array_map(fn (string $source): array => [$source, $source], ['stack', 'system', 'ci', 'sentry', 'ci-failure', 'flaky-test', 'preview-repair', 'steering']),
    ...array_map(fn (string $source): array => [$source, 'thread'], ['thread', 'dashboard', 'cli', 'teleport', 'app', 'manual']),
]);

it('gives the turn that follows a connection card the origin of the turn that asked for the card', function (string $cardKey, string $askedBy, ?string $betweenSource, bool $isOpen): void {
    [$thread, $request] = publicGateQueuedStackText($cardKey, $askedBy, $betweenSource);

    app(ThreadTurns::class)->startRequest($thread->headTask(), $request->id);

    $run = $thread->runs()->latest('id')->first();
    expect(ThreadTurnMessage::query()->where('task_run_id', $run->id)->pluck('source')->unique()->all())->toBe(['stack'])
        ->and(TurnRequester::of($run)->user?->id)->toBe($this->dana->id)
        ->and(app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['reason'] ?? null)->toBe($isOpen ? null : ConnectionsOffReason::TurnNotFromPerson);
})->with(['connection-ready-', 'github-link-'])->with([
    'a person' => ['thread', null, true],
    'Claude in their name' => ['agent', null, false],
    'a person, before a turn of Claude' => ['thread', 'agent', true],
    'Claude, before a turn of a person' => ['agent', 'thread', false],
]);

it('keeps the origin of a turn that follows a connection card when Retry sends it again', function (string $cardKey, string $askedBy, bool $isJoinedByClaude, bool $isOpen): void {
    [$thread, $request] = publicGateQueuedStackText($cardKey, $askedBy);
    app(ThreadTurns::class)->startRequest($thread->headTask(), $request->id);
    $failed = $thread->runs()->latest('id')->first();
    $failed->update(['turn_state' => TurnState::Failed, 'finished_at' => now(), 'assistant_turns' => 0]);

    if ($isJoinedByClaude) {
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $failed->id, 'source' => 'agent', 'author_user_id' => $this->dana->id]);
    }

    $thread->fresh()->forceFill(['lock_holder' => 'none', 'lock_turn_id' => null])->save();

    $run = app(ThreadRecovery::class)->retryFailedRequest($thread->fresh(), $failed->refresh(), $this->dana);

    expect($run->id)->not->toBe($failed->id)
        // The page shows no message for it: nobody typed one.
        ->and(ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->value('text'))->toBe('')
        ->and(app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['reason'] ?? null)->toBe($isOpen ? null : ConnectionsOffReason::TurnNotFromPerson);
})->with(['connection-ready-', 'github-link-'])->with([
    'a person' => ['thread', false, true],
    'Claude in their name' => ['agent', false, false],
    'a person, with a text of Claude in the failed turn' => ['thread', true, false],
]);

it('follows a chain of connection cards back to the first turn with a message of its own', function (string $firstSource, bool $isOpen): void {
    $thread = publicGateThread();
    ThreadTurnMessage::query()->update(['source' => $firstSource]);
    publicGateCardTurn($thread, $thread->runs()->max('id'));
    publicGateCardTurn($thread, $thread->runs()->max('id'));

    expect($thread->runs()->count())->toBe(3)
        ->and(app(PublicRepoConnectionGate::class)->offReason($thread) === null)->toBe($isOpen);

    // A card that this turn asked for itself and that was answered while it ran changes nothing.
    publicGateCardTurn($thread, $thread->runs()->max('id'), joins: true);
    expect(app(PublicRepoConnectionGate::class)->offReason($thread) === null)->toBe($isOpen);
})->with(['a person' => ['thread', true], 'Claude in their name' => ['agent', false]]);

it('is not a person turn when a connection card has no turn behind it, or work of a person and of Claude', function (string $case): void {
    $thread = publicGateThread();

    if ($case === 'a mixed turn') {
        publicGateTurn($thread, 'agent', $this->dana, startsTurn: false);
    }

    publicGateCardTurn($thread, match ($case) {
        'nobody knows the turn' => null,
        'a mixed turn' => $thread->runs()->max('id'),
        'a turn without messages' => TaskRun::factory()->create(['yak_task_id' => $thread->runs()->value('yak_task_id'), 'thread_id' => $thread->id])->id,
    });

    expect(app(PublicRepoConnectionGate::class)->offReason($thread)['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);
})->with(['nobody knows the turn', 'a mixed turn', 'a turn without messages']);

it('is not a person turn when the key names a card of another thread or no card', function (bool $hasCard): void {
    $thread = publicGateThread();
    publicGateCardTurn($thread, $thread->runs()->max('id'));
    ThreadTurnMessage::query()->latest('id')->first()->update(['send_key' => 'connection-ready-' . ($hasCard ? ThreadConnectionRequest::factory()->create(['thread_id' => publicGateThread()->id, 'task_run_id' => $thread->runs()->min('id')])->id : 999999)]);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread)['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);
})->with(['another thread' => [true], 'no card' => [false]]);

it('lets the messages of a running turn decide when the text of a connection card joins it', function (string $source, bool $isOpen): void {
    $thread = publicGateThread();
    $personRunId = $thread->runs()->max('id');
    publicGateTurn($thread, $source, $this->dana);
    publicGateCardTurn($thread, $personRunId, joins: true);

    expect(app(PublicRepoConnectionGate::class)->offReason($thread) === null)->toBe($isOpen);
})->with(['a person' => ['thread', true], 'Claude in their name' => ['agent', false]]);

it('hands a connection call to the job when only the cached access went stale, and never when GitHub said no', function (): void {
    Queue::fake();
    $connection = Connection::query()->firstOrFail();
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null]);
    $thread = publicGateThread();
    $call = fn () => app(YakToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => $connection->slug, 'tool' => 'read_report', 'arguments' => []]));

    $this->travel(11)->minutes();
    expect($call()->isPending)->toBeTrue();
    Queue::assertPushed(CallConnectionJob::class, 1);

    publicGateTurn($thread, 'automation', startsTurn: false);
    expect($call()->content)->toContain('connection_call is off');

    ThreadTurnMessage::query()->where('source', 'automation')->delete();
    publicGateGrant($this->dana, 'read');
    expect($call()->content)->toContain('connection_call is off');

    $this->dana->forceFill(['github_id' => null])->save();
    expect($call()->content)->toContain('connection_call is off');
    Queue::assertPushed(CallConnectionJob::class, 1);
});

it('does not count a turn of another thread that is stored on a card', function (): void {
    $thread = publicGateThread();
    publicGateCardTurn($thread, publicGateThread()->runs()->max('id'));

    expect(app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);
});

/**
 * A public-repo thread of a Sentry alert, with nobody in it, and a Sentry connection beside the other one. The thread and
 * its first turn start the way an alert starts them, so the stored message is the one that production stores.
 */
function publicGateAlertThread(array $attributes = []): Thread
{
    Queue::fake();
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    Connection::factory()->create(['name' => 'Acme Errors', 'slug' => 'acme-errors', 'url' => 'https://mcp.sentry.dev/mcp', 'tools' => array_map(fn (string $name, bool $isReadOnly): array => ['name' => $name, 'description' => '', 'inputSchema' => ['type' => 'object'], 'isReadOnly' => $isReadOnly], ['read_report', 'update_issue'], [true, false])]);
    $task = app(BuiltInStarter::class)->start(BuiltInAutomation::SentryIssues, 'acme/storefront', TaskMode::Fix, 'TypeError in cart total', fake()->unique()->numerify('######'), [], launches: false);
    app(ThreadTurns::class)->start($task, 'Fix the error.', null, null, speaker: TurnSpeaker::forTask($task), queuesAdvance: true);
    $task->thread->forceFill($attributes)->save();

    return $task->thread->fresh();
}

it('offers only the Sentry connection in the thread of a Sentry alert, from its first turn, and says so in the prompt', function (): void {
    Queue::fake();
    $thread = publicGateAlertThread();
    $call = fn (string $slug, string $tool = 'read_report') => app(YakToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => $slug, 'tool' => $tool, 'arguments' => []]));
    $offered = app(ThreadConnections::class)->startLine($thread);

    expect(array_column($offered, 'slug'))->toBe(['acme-errors'])
        ->and(array_column($offered[0]['tools'], 'name'))->toBe(['read_report'])
        ->and($call('acme-errors', 'update_issue')->content)->toContain('connection_call is off')
        ->and(YakPromptBuilder::refreshThreadSystemPrompt($thread))->toContain('Sentry stays on')->not->toContain('Connections stay on for this turn')
        ->and($call('acme-errors')->content)->toContain('sign in to Acme Errors')
        ->and($call(Connection::query()->oldest('id')->value('slug'))->content)->toContain('connection_call is off');
});

it('keeps Sentry on for a person with write access, and turns it off for other senders and people without it', function (string $case, bool $isOn): void {
    $thread = publicGateAlertThread();
    match ($case) {
        'a person who can write' => publicGateTurn($thread, 'thread', $this->dana),
        'a review comment' => publicGateTurn($thread, 'github_review'),
        'an automation in the alert turn' => publicGateTurn($thread, 'automation', startsTurn: false),
        'a person who can only read' => [publicGateGrant($this->sam, 'read'), publicGateTurn($thread, 'thread', $this->sam)],
        'an alert, after a person who can only read joined' => [publicGateGrant($this->sam, 'read'), ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id])],
    };

    expect(array_column(app(ThreadConnections::class)->startLine($thread), 'slug'))->toBe($isOn ? ['acme-errors'] : []);
})->with([
    ['a person who can write', true], ['a review comment', false], ['an automation in the alert turn', false],
    ['a person who can only read', false], ['an alert, after a person who can only read joined', false],
]);

it('does not open Sentry in a thread that something else started, also when the tool is called without an offer', function (ThreadSource $source): void {
    $thread = publicGateAlertThread(['source' => $source, 'runner_generation' => 1]);
    $sentry = Connection::query()->where('slug', 'acme-errors')->sole();
    ConnectionCredential::factory()->create(['connection_id' => $sentry->id, 'user_id' => null]);
    $callId = (string) Str::uuid();
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => $callId, 'generation' => 1, 'tool' => 'connection_call', 'created_at' => now(), 'updated_at' => now()]);

    $routed = app(YakToolRouter::class)->handle($thread, new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => 'acme-errors', 'tool' => 'read_report', 'arguments' => []]));
    app()->call([new CallConnectionJob($thread->id, $callId, $sentry->id, null, 'read_report', []), 'handle']);

    $results = array_values(array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'tool_result'));
    expect(app(ThreadConnections::class)->startLine($thread))->toBe([])
        ->and($routed->content)->toContain('connection_call is off')
        ->and($results[0]['content'])->toContain('connection_call is off');
    Http::assertNothingSent();
})->with([ThreadSource::Slack, ThreadSource::Email, ThreadSource::Automation, ThreadSource::Stack]);

it('has the call job read Sentry on an alert turn and refuse a tool that writes and another connection', function (bool $isSentry, string $tool, bool $isCalled): void {
    resolveHostsPublicly();
    fakeMcpServer('Stack trace of the error');
    $thread = publicGateAlertThread(['runner_generation' => 1]);
    $connection = $isSentry ? Connection::query()->where('slug', 'acme-errors')->sole() : Connection::query()->oldest('id')->first();
    ConnectionCredential::factory()->create(['connection_id' => $connection->id, 'user_id' => null]);
    $callId = (string) Str::uuid();
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => $callId, 'generation' => 1, 'tool' => 'connection_call', 'created_at' => now(), 'updated_at' => now()]);

    app()->call([new CallConnectionJob($thread->id, $callId, $connection->id, null, $tool, []), 'handle']);

    $results = array_values(array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'tool_result'));
    expect($results[0]['content'])->toContain($isCalled ? 'Stack trace of the error' : 'connection_call is off');
})->with(['a Sentry tool that reads' => [true, 'read_report', true], 'a Sentry tool that writes' => [true, 'update_issue', false], 'another connection' => [false, 'read_report', false]]);

it('lets a person with write access turn all connections on for a thread from outside, and anyone who drives it turn them off', function (): void {
    $thread = publicGateAlertThread();
    publicGateTurn($thread, 'thread', $this->dana);

    $this->actingAs($this->dana)->post(route('threads.connections.store', $thread))->assertRedirect()->assertSessionMissing('error');

    expect($thread->fresh()->connections_turned_on_by_user_id)->toBe($this->dana->id)
        ->and(app(ThreadConnections::class)->startLine($thread->fresh()))->toHaveCount(2);

    publicGateTurn($thread, 'automation');
    expect(app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['reason'])->toBe(ConnectionsOffReason::TurnNotFromPerson);

    publicGateTurn($thread, 'thread', $this->dana);
    $this->actingAs($this->sam)->delete(route('threads.connections.destroy', $thread))->assertRedirect();
    expect(app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['reason'])->toBe(ConnectionsOffReason::StartedByOutside);
});

it('refuses to turn connections on without a known write access, without asking GitHub', function (?string $access): void {
    Queue::fake();
    $thread = publicGateAlertThread();

    if ($access !== null) {
        publicGateGrant($this->sam, $access);
    }

    $this->actingAs($this->sam)->post(route('threads.connections.store', $thread))->assertRedirect()->assertSessionHas('error');

    expect($thread->fresh()->connections_turned_on_by_user_id)->toBeNull();
    Http::assertNothingSent();
})->with(['read' => ['read'], 'not read yet' => [null]]);

it('has no switch for a thread a person started, a sub-thread or a private repo', function (): void {
    $own = publicGateThread();
    $child = Thread::factory()->child($own)->create(['repo' => 'acme/storefront', 'source' => ThreadSource::Stack]);
    $private = Thread::factory()->create(['repo' => Repository::factory()->create()->slug, 'source' => ThreadSource::Sentry]);

    foreach ([$own, $child, $private] as $thread) {
        $this->actingAs($this->dana)->post(route('threads.connections.store', $thread))->assertNotFound();
    }
});

it('does not say that Sentry is on in an alert turn when the connection needs a person, and does once a person asks', function (array $attributes): void {
    $thread = publicGateAlertThread();
    $sentry = Connection::query()->where('slug', 'acme-errors')->sole();
    $sentry->update($attributes);
    $sentry->users()->attach($this->dana);
    $gate = app(PublicRepoConnectionGate::class);

    expect($gate->sentryKeptOn($thread))->toBeEmpty()
        ->and(YakPromptBuilder::refreshThreadSystemPrompt($thread))->not->toContain('Sentry stays on');

    publicGateTurn($thread, 'thread', $this->dana);

    expect($gate->sentryKeptOn($thread)->values()->modelKeys())->toBe([$sentry->id]);
})->with(['each person signs in' => [['account_mode' => 'personal']], 'chosen people only' => [['access' => 'chosen']]]);

it('stores that an alert wrote the first turn, and still counts the turn as nobody\'s request', function (): void {
    $thread = publicGateAlertThread();
    $run = $thread->runs()->sole();

    expect(ThreadTurnMessage::query()->where('task_run_id', $run->id)->sole()->only(['source', 'author_user_id', 'author_name']))->toBe(['source' => 'sentry', 'author_user_id' => null, 'author_name' => null])
        ->and(TurnRequester::of($run)->isNobody())->toBeTrue()
        ->and(TurnRequester::mayRedirect($run, $this->sam))->toBeTrue()
        ->and(TurnOrigin::for($thread)->label())->toBe('a Sentry alert')
        ->and(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread))->toHaveCount(1);
});

it('keeps connections on in the thread that `/clear` starts, and not in another repository', function (): void {
    $thread = publicGateAlertThread(['connections_turned_on_by_user_id' => $this->dana->id]);
    Repository::factory()->public()->create(['slug' => 'acme/docs']);

    $cleared = app(ThreadFactory::class)->continuing($thread, $thread->headTask());
    expect($cleared->fresh()->connections_turned_on_by_user_id)->toBe($this->dana->id);

    $moved = app(ThreadFactory::class)->moved($cleared->fresh(), $cleared->headTask(), 'acme/docs');
    expect($moved->fresh()->connections_turned_on_by_user_id)->toBeNull();
});

it('asks GitHub about the people of an alert thread before the turn starts, so the turn is not promised Sentry that every call refuses', function (string $permission, bool $isOn): void {
    $thread = publicGateAlertThread(['sandbox_state' => 'running', 'settings_baseline' => ['project' => 'absent'], 'settings_baseline_commit' => str_repeat('0', 40), 'settings_baseline_skills' => []]);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    $github = Mockery::mock(AppService::class)->shouldIgnoreMissing();
    $github->shouldReceive('loginForUserId')->once()->andReturn('sam');
    $github->shouldReceive('collaboratorPermission')->once()->andReturn(['role_name' => $permission]);
    app()->instance(AppService::class, $github);
    $commands = fakeTurnCollaborators()['commands'];
    $commands->shouldReceive('turn')->byDefault();
    $commands->shouldReceive('startRunner')->once()->withArgs(fn (Thread $started, ClaudeAccount $account, ?string $session, string $prompt): bool => str_contains($prompt, 'Sentry stays on') === $isOn);

    app(ThreadTurns::class)->dispatchTurn($thread, $thread->runs()->sole());
})->with(['everybody can write' => ['write', true], 'one person can only read' => ['read', false]]);

it('does not say that Sentry is on when the runner is offered none of its tools', function (array $attributes, bool $isOn): void {
    $thread = publicGateAlertThread();
    Connection::query()->where('slug', 'acme-errors')->sole()->update($attributes);

    expect(app(ThreadConnections::class)->startLine($thread) !== [])->toBe($isOn)
        ->and(PublicRepoLimitsData::for('acme/storefront', $this->dana, $thread)['connectionsOff'])->toBe(['text' => 'Started by a Sentry alert', 'isSentryOn' => $isOn])
        ->and(str_contains(YakPromptBuilder::refreshThreadSystemPrompt($thread), 'Sentry stays on'))->toBe($isOn);
})->with([
    'a tool that reads' => [[], true],
    'only a tool that writes is allowed' => [['allowed_tools' => ['update_issue']], false],
    'no tool says that it reads' => [['tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => []]]], false],
    'the tools were never read' => [['tools' => null], false],
]);
