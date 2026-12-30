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
use App\Services\Walkthroughs\WalkthroughTurn;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ConnectionHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function (): void {
    $this->repository = Repository::factory()->public()->create(['slug' => 'acme/storefront']);
    $this->dana = User::factory()->create(['name' => 'Dana Lee', 'github_id' => 101]);
    $this->sam = User::factory()->create(['name' => 'Sam Roe', 'github_id' => 102]);
    $this->connection = Connection::factory()->create(['slug' => 'analytics', 'tools' => [['name' => 'read_report', 'description' => 'Reads.', 'inputSchema' => ['type' => 'object']]]]);
    publicGateGrant($this->dana);
});

function publicGateGrant(User $user, string $access = 'write'): void
{
    RemoteRead::put('co-owner-write-access:' . test()->repository->id . ":{$user->github_id}", $access);
}

/** Adds a message to the current turn, or starts a turn. */
function publicGateTurn(Thread $thread, ?string $source, ?User $author = null, bool $startsTurn = true, array $message = []): ThreadTurnMessage
{
    $run = $startsTurn || $thread->runs()->doesntExist()
        ? TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo])->id, 'thread_id' => $thread->id])
        : $thread->runs()->latest('id')->firstOrFail();

    return ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'source' => $source, 'author_user_id' => $author?->id, ...$message]);
}

function publicGateThread(array $attributes = []): Thread
{
    $thread = Thread::factory()->private(test()->dana)->create(['repo' => 'acme/storefront', 'source' => ThreadSource::Dashboard, ...$attributes]);
    publicGateTurn($thread, 'thread', test()->dana);

    return $thread;
}

/** The thread of a Sentry alert with nobody in it, its alert turn, and a Sentry connection beside the other one. */
function publicGateAlertThread(array $attributes = []): Thread
{
    // The other connection reads too, so only the rule for Sentry keeps it away.
    test()->connection->update(['tools' => [['name' => 'read_report', 'description' => 'Reads.', 'inputSchema' => ['type' => 'object'], 'isReadOnly' => true]]]);
    Connection::factory()->create(['name' => 'Acme Errors', 'slug' => 'acme-errors', 'url' => 'https://mcp.sentry.dev/mcp', 'tools' => [
        ['name' => 'read_report', 'description' => '', 'inputSchema' => ['type' => 'object'], 'isReadOnly' => true],
        ['name' => 'update_issue', 'description' => '', 'inputSchema' => ['type' => 'object'], 'isReadOnly' => false],
    ]]);
    $thread = Thread::factory()->create(['repo' => 'acme/storefront', 'source' => ThreadSource::Sentry, ...$attributes]);
    publicGateTurn($thread, 'sentry');

    return $thread;
}

function publicGateReason(Thread $thread): ?ConnectionsOffReason
{
    return app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['reason'] ?? null;
}

function publicGateSentrySlugs(Thread $thread): array
{
    return array_column(app(ThreadConnections::class)->startLine($thread->fresh()), 'slug');
}

function publicGateRoute(Thread $thread, string $slug = 'analytics', string $tool = 'read_report'): object
{
    return app(YakToolRouter::class)->handle($thread->fresh(), new YakToolCall((string) Str::uuid(), 'connection_call', ['connection' => $slug, 'tool' => $tool, 'arguments' => []]));
}

/** Runs the call job and returns what it sent back to the runner. */
function publicGateCallJob(Thread $thread, Connection $connection, string $tool = 'read_report', ?int $userId = null): string
{
    $callId = (string) Str::uuid();
    // Sending an answer can move the thread's runner on, and a call of an old runner runs nothing.
    Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->update(['runner_generation' => 1]);
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => $callId, 'generation' => 1, 'tool' => 'connection_call', 'created_at' => now(), 'updated_at' => now()]);
    app()->call([new CallConnectionJob($thread->id, $callId, $connection->id, $userId, $tool, []), 'handle']);
    $results = array_values(array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'tool_result'));

    return end($results)['content'];
}

it('keeps connections on when a person started the thread, everybody can write and the turn is from a person', function (): void {
    $thread = publicGateThread();
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->dana->id]);
    $private = Thread::factory()->create(['repo' => Repository::factory()->create()->slug, 'source' => ThreadSource::Sentry]);
    $connections = app(ThreadConnections::class);

    expect(publicGateReason($thread))->toBeNull()
        ->and(publicGateReason($private))->toBeNull()
        ->and($connections->startLine($thread))->toHaveCount(1)->toBe($connections->startLine($private));

    foreach ([ThreadSource::Cli, ThreadSource::Teleport] as $source) {
        $thread->forceFill(['source' => $source])->save();
        expect(publicGateReason($thread))->toBeNull();
    }
});

it('turns connections off for a thread that was started from outside, and says by what', function (): void {
    $thread = publicGateThread();

    foreach ([
        [ThreadSource::Sentry, 'a Sentry alert'], [ThreadSource::Automation, 'an automation'], [ThreadSource::Github, 'a request on GitHub'],
        [ThreadSource::Slack, 'Slack'], [ThreadSource::Linear, 'Linear'], [ThreadSource::Email, 'email'], [ThreadSource::Stack, 'Yak'],
    ] as [$source, $label]) {
        $thread->forceFill(['source' => $source])->save();

        expect(app(PublicRepoConnectionGate::class)->offReason($thread))->toBe(['reason' => ConnectionsOffReason::StartedByOutside, 'text' => "Started by {$label}"])
            ->and(app(ThreadConnections::class)->startLine($thread))->toBe([]);
    }
});

it('counts a turn as a person turn only when every message has a person and a source of a person', function (): void {
    $thread = publicGateThread();

    foreach ([['automation', true], ['slack', true], ['whatever', true], [null, true], ['thread', false]] as [$source, $hasAuthor]) {
        $added = publicGateTurn($thread, $source, $hasAuthor ? $this->dana : null, startsTurn: false);
        expect(publicGateReason($thread))->toBe(ConnectionsOffReason::TurnNotFromPerson);
        $added->delete();
    }

    publicGateTurn($thread, null, startsTurn: false, message: ['intent' => RunnerRecovery::INTENT]);
    publicGateTurn($thread, null, startsTurn: false, message: ['intent' => WalkthroughTurn::SKIP_INTENT]);
    expect(publicGateReason($thread))->toBeNull();

    publicGateTurn($thread, null, message: ['intent' => RunnerRecovery::INTENT]);
    expect(publicGateReason($thread))->toBe(ConnectionsOffReason::TurnNotFromPerson);

    publicGateTurn($thread, 'automation');
    expect(app(PublicRepoConnectionGate::class)->offReason($thread)['text'])->toBe('Turn started by an automation')
        ->and(YakPromptBuilder::refreshThreadSystemPrompt($thread->fresh()))->toContain('connections and automations are off')->not->toContain('Connections stay on');

    // A person who writes into a closed turn does not open it.
    publicGateTurn($thread, 'thread', $this->dana, startsTurn: false);
    expect(publicGateReason($thread))->toBe(ConnectionsOffReason::TurnNotFromPerson);
});

it('needs write access of the owner, of every participant and of whoever sent the turn, without asking GitHub', function (): void {
    $thread = publicGateThread();
    $on = app(ThreadConnections::class)->fingerprint($thread);
    $offText = fn (): ?string => app(PublicRepoConnectionGate::class)->offReason($thread->fresh())['text'] ?? null;

    $sent = publicGateTurn($thread, 'thread', $this->sam, startsTurn: false);
    expect($offText())->toBe('Sam joined without write access');
    $sent->delete();

    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    expect($offText())->toBe('Sam joined without write access');

    publicGateGrant($this->sam, 'read');
    expect(app(ThreadConnections::class)->startLine($thread))->toBe([])
        ->and(app(ThreadConnections::class)->fingerprint($thread))->not->toBe($on);

    publicGateGrant($this->sam);
    expect($offText())->toBeNull();

    // The owner acts in no message of this turn and still counts.
    publicGateTurn($thread, 'thread', $this->sam);
    publicGateGrant($this->dana, 'read');
    expect($offText())->toBe('Dana joined without write access');
});

it('offers the connections while an access is not read yet, asks for it in the background, and stops once GitHub says no', function (): void {
    Queue::fake();
    $thread = publicGateThread();
    $connections = app(ThreadConnections::class);
    $on = $connections->startLine($thread);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    $prompt = fn (): string => YakPromptBuilder::threadSystemPrompt(YakTask::query()->where('thread_id', $thread->id)->firstOrFail(), $thread);

    expect($on)->not->toBe([])
        ->and($connections->startLine($thread))->toBe($on)
        ->and($prompt())->toContain('Connections stay on for this turn');
    Queue::assertPushed(RefreshRemoteReadJob::class);

    publicGateGrant($this->sam, 'read');

    expect($connections->startLine($thread))->toBe([])
        ->and($prompt())->not->toContain('Connections stay on for this turn');
});

it('fails closed for a thread without a message and for a repository that cannot be found', function (): void {
    $nobody = Thread::factory()->create(['repo' => 'acme/storefront', 'source' => ThreadSource::Dashboard]);
    $thread = publicGateThread();

    expect(publicGateReason($nobody))->toBe(ConnectionsOffReason::TurnNotFromPerson);

    $this->repository->update(['slug' => 'acme/renamed']);

    expect(publicGateReason($thread))->toBe(ConnectionsOffReason::PersonWithoutWriteAccess);
});

it('refuses a connection call in the router and in the job while the gate is closed, and hands it to the job when only the cache went stale', function (): void {
    Queue::fake();
    ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => null]);
    $thread = publicGateThread();

    expect(publicGateRoute($thread, 'nope')->content)->toBe('There is no connection called nope.');

    $this->travel(11)->minutes();
    expect(publicGateRoute($thread)->isPending)->toBeTrue();

    $added = publicGateTurn($thread, 'automation', startsTurn: false);
    expect(publicGateRoute($thread)->content)->toContain('connection_call is off')
        ->and(publicGateRoute($thread, 'nope')->content)->toContain('connection_call is off')
        // The strict client fails the test when the refused job sends anything.
        ->and(publicGateCallJob($thread, $this->connection, userId: $this->dana->id))->toContain('connection_call is off');
    $added->delete();

    publicGateGrant($this->dana, 'read');
    expect(publicGateRoute($thread)->content)->toContain('connection_call is off');

    $this->dana->forceFill(['github_id' => null])->save();
    expect(publicGateRoute($thread)->content)->toContain('connection_call is off');
    Queue::assertPushed(CallConnectionJob::class, 1);
});

it('has the call job ask GitHub about a person whose access is not read yet', function (string $permission, string $answer): void {
    resolveHostsPublicly();
    fakeMcpServer('Revenue: 42');
    ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => null]);
    $thread = publicGateThread();
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('loginForUserId')->once()->andReturn('sam');
    $github->shouldReceive('collaboratorPermission')->once()->andReturn(['role_name' => $permission]);
    app()->instance(AppService::class, $github);

    expect(publicGateCallJob($thread, $this->connection))->toContain($answer);
})->with(['everybody can write' => ['write', 'Revenue: 42'], 'one person can only read' => ['read', 'connection_call is off']]);

it('sends the gated connections in the start_runner payload and never an MCP config path', function (): void {
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph');
    $account = ClaudeAccount::factory()->create();

    foreach ([1, 0] as $connectionCount) {
        $thread = publicGateThread(['sandbox_container' => "thread-{$connectionCount}", 'sandbox_state' => 'running']);

        if ($connectionCount === 0) {
            publicGateTurn($thread, 'automation');
        }

        app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
        (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class)))
            ->startRunner($thread, $account, null, 'x');
        $start = app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start'];

        expect($start['mcpConfigPath'])->toBeNull()->and($start['connections'])->toHaveCount($connectionCount);
    }
});

/**
 * A public-repo thread of Dana, idle, with a text of Yak or Claude waiting in her name.
 *
 * @return array{0: Thread, 1: int}
 */
function publicGateQueuedStackText(?string $cardKey = null, string $askedBySource = 'thread'): array
{
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn')->byDefault();
    $thread = publicGateThread(['claude_account_id' => ClaudeAccount::factory()->create()->id]);
    $thread->runs()->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
    YakTask::factory()->success()->create(['thread_id' => $thread->id, 'repo' => 'acme/storefront']);
    test()->dana->forceFill(['github_access_token' => 'token', 'github_refresh_token' => 'refresh'])->save();
    ThreadTurnMessage::query()->update(['source' => $askedBySource]);
    $card = match ($cardKey) {
        null => null,
        'github-link-' => ThreadGitHubLinkRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => test()->dana->id, 'state' => 'done', 'task_run_id' => $thread->runs()->max('id')]),
        default => ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => test()->connection->id, 'user_id' => test()->dana->id, 'decided_by_user_id' => test()->dana->id, 'kind' => 'sign_in', 'state' => 'allowed', 'task_run_id' => $thread->runs()->max('id')]),
    };
    $request = app(ThreadTurns::class)->steer($thread->fresh(), 'Go on with the work.', null, null, source: 'stack', sendKey: $card === null ? null : $cardKey . $card->id, isQueueOnly: true, author: TurnSpeaker::betweenThreads(test()->dana));
    app(ThreadTurns::class)->startRequest($thread->fresh()->headTask(), $request->id);

    return [$thread->fresh(), $thread->runs()->max('id')];
}

it('never counts text of Claude that waited in the queue as a person turn, and still works for the person', function (): void {
    [$thread, $runId] = publicGateQueuedStackText();
    $run = TaskRun::query()->findOrFail($runId);
    $prompt = ThreadTurnMessage::query()->where('task_run_id', $runId)->where('kind', TurnMessageKind::Prompt)->firstOrFail();

    expect($prompt->source)->toBe('stack')
        ->and($prompt->author_user_id)->toBe($this->dana->id)
        ->and($run->driver_user_id)->toBe($this->dana->id)
        ->and(TurnRequester::of($run)->user?->id)->toBe($this->dana->id)
        ->and(ThreadGhIdentity::for($thread)->person?->id)->toBe($this->dana->id)
        ->and(publicGateReason($thread))->toBe(ConnectionsOffReason::TurnNotFromPerson);
});

it('keeps the origin of the asking turn for the turn after a card, also when Retry sends it again', function (string $cardKey, string $askedBy, bool $isJoinedByClaude, ?ConnectionsOffReason $first, ?ConnectionsOffReason $afterRetry): void {
    [$thread, $runId] = publicGateQueuedStackText($cardKey, $askedBy);
    expect(publicGateReason($thread))->toBe($first);
    $failed = TaskRun::query()->findOrFail($runId);
    $failed->update(['turn_state' => TurnState::Failed, 'finished_at' => now(), 'assistant_turns' => 0]);

    if ($isJoinedByClaude) {
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $failed->id, 'source' => 'agent', 'author_user_id' => $this->dana->id]);
    }

    $thread->forceFill(['lock_holder' => 'none', 'lock_turn_id' => null])->save();
    $run = app(ThreadRecovery::class)->retryFailedRequest($thread->fresh(), $failed->refresh(), $this->dana);

    expect($run->id)->not->toBe($failed->id)
        // The page shows no message for it: nobody typed one.
        ->and(ThreadTurnMessage::query()->where('uuid', $run->prompt_uuid)->value('text'))->toBe('')
        ->and(publicGateReason($thread))->toBe($afterRetry);
})->with([
    'connection card of a person' => ['connection-ready-', 'thread', false, null, null],
    'GitHub link card of a person' => ['github-link-', 'thread', false, null, null],
    'connection card of Claude in their name' => ['connection-ready-', 'agent', false, ConnectionsOffReason::TurnNotFromPerson, ConnectionsOffReason::TurnNotFromPerson],
    'a text of Claude in the failed turn' => ['github-link-', 'thread', true, null, ConnectionsOffReason::TurnNotFromPerson],
]);

/** The text of a connection card of Dana, in a turn of its own or in the running one. */
function publicGateCardTurn(Thread $thread, ?int $askedByRunId, bool $joins = false, ?string $sendKey = null): ThreadTurnMessage
{
    $sendKey ??= 'connection-ready-' . ThreadConnectionRequest::factory()->create(['thread_id' => $thread->id, 'connection_id' => test()->connection->id, 'user_id' => test()->dana->id, 'state' => 'done', 'task_run_id' => $askedByRunId])->id;

    return publicGateTurn($thread, 'stack', test()->dana, ! $joins, ['send_key' => $sendKey]);
}

it('follows a chain of cards back to the first turn with a message of its own', function (string $firstSource, ?ConnectionsOffReason $reason): void {
    $thread = publicGateThread();
    ThreadTurnMessage::query()->update(['source' => $firstSource]);
    $first = $thread->runs()->max('id');
    publicGateCardTurn($thread, $first);
    publicGateCardTurn($thread, $thread->runs()->max('id'));

    expect(publicGateReason($thread))->toBe($reason);

    // A card that this turn asked for itself and that was answered while it ran changes nothing.
    publicGateCardTurn($thread, $thread->runs()->max('id'), joins: true);
    expect(publicGateReason($thread))->toBe($reason);

    // A turn in between, of whoever, does not count.
    publicGateTurn($thread, $firstSource === 'thread' ? 'agent' : 'thread', $this->dana);
    publicGateCardTurn($thread, $first);
    expect(publicGateReason($thread))->toBe($reason);

    // When the card joins a running turn, the messages of that turn decide.
    publicGateTurn($thread, 'thread', $this->dana);
    publicGateCardTurn($thread, $first, joins: true);
    expect(publicGateReason($thread))->toBeNull();
})->with(['a person' => ['thread', null], 'Claude in their name' => ['agent', ConnectionsOffReason::TurnNotFromPerson]]);

it('is not a person turn when the card has no turn of this thread behind it', function (): void {
    $thread = publicGateThread();
    $personRun = $thread->runs()->max('id');
    $other = publicGateThread();
    $isOff = function (?int $askedBy, ?string $sendKey = null) use ($thread): void {
        $added = publicGateCardTurn($thread, $askedBy, sendKey: $sendKey);
        expect(publicGateReason($thread))->toBe(ConnectionsOffReason::TurnNotFromPerson);
        $added->delete();
    };

    $isOff(null);
    $isOff(TaskRun::factory()->create(['yak_task_id' => $thread->runs()->value('yak_task_id'), 'thread_id' => $thread->id])->id);
    $isOff($other->runs()->max('id'));
    $isOff(null, 'connection-ready-999999');
    $isOff(null, 'connection-ready-' . ThreadConnectionRequest::factory()->create(['thread_id' => $other->id, 'connection_id' => $this->connection->id, 'task_run_id' => $personRun])->id);

    $mixed = publicGateTurn($thread, 'thread', $this->dana);
    publicGateTurn($thread, 'agent', $this->dana, startsTurn: false);
    $isOff($mixed->task_run_id);
});

it('stores that an alert wrote the first turn, and still counts the turn as nobody\'s request', function (): void {
    Queue::fake();
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $task = app(BuiltInStarter::class)->start(BuiltInAutomation::SentryIssues, 'acme/storefront', TaskMode::Fix, 'TypeError in cart total', '123456', [], launches: false);
    app(ThreadTurns::class)->start($task, 'Fix the error.', null, null, speaker: TurnSpeaker::forTask($task), queuesAdvance: true);
    $thread = $task->thread->fresh();
    $run = $thread->runs()->sole();

    expect($thread->source)->toBe(ThreadSource::Sentry)
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->sole()->only(['source', 'author_user_id', 'author_name']))->toBe(['source' => 'sentry', 'author_user_id' => null, 'author_name' => null])
        ->and(TurnRequester::of($run)->isNobody())->toBeTrue()
        ->and(TurnRequester::mayRedirect($run, $this->sam))->toBeTrue()
        ->and(TurnOrigin::for($thread)->label())->toBe('a Sentry alert')
        ->and(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread))->toHaveCount(1);
});

it('offers only the tools of Sentry that read in the thread of a Sentry alert, and says so in the prompt', function (): void {
    Queue::fake();
    $thread = publicGateAlertThread();
    $offered = app(ThreadConnections::class)->startLine($thread);

    expect(array_column($offered, 'slug'))->toBe(['acme-errors'])
        ->and(array_column($offered[0]['tools'], 'name'))->toBe(['read_report'])
        ->and(publicGateRoute($thread, 'acme-errors', 'update_issue')->content)->toContain('connection_call is off')
        ->and(publicGateRoute($thread, 'acme-errors')->content)->toContain('sign in to Acme Errors')
        ->and(publicGateRoute($thread)->content)->toContain('connection_call is off')
        ->and(YakPromptBuilder::refreshThreadSystemPrompt($thread))->toContain('Sentry stays on')->not->toContain('Connections stay on for this turn');
});

it('keeps Sentry on for the alert and for a person with write access only', function (): void {
    publicGateGrant($this->sam, 'read');
    $thread = publicGateAlertThread();

    publicGateTurn($thread, 'thread', $this->dana);
    expect(publicGateSentrySlugs($thread))->toBe(['acme-errors']);

    publicGateTurn($thread, 'github_review');
    expect(publicGateSentrySlugs($thread))->toBe([]);

    publicGateTurn($thread, 'sentry');
    $added = publicGateTurn($thread, 'automation', startsTurn: false);
    expect(publicGateSentrySlugs($thread))->toBe([]);
    $added->delete();

    publicGateTurn($thread, 'thread', $this->sam);
    expect(publicGateSentrySlugs($thread))->toBe([]);

    // The alert writes again, but somebody who can only read is in the thread now.
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->sam->id]);
    publicGateTurn($thread, 'sentry');
    expect(publicGateSentrySlugs($thread))->toBe([]);
});

it('does not open Sentry in a thread that something else started, also when the tool is called without an offer', function (): void {
    $thread = publicGateAlertThread();
    $sentry = Connection::query()->where('slug', 'acme-errors')->sole();
    ConnectionCredential::factory()->create(['connection_id' => $sentry->id, 'user_id' => null]);

    foreach ([ThreadSource::Slack, ThreadSource::Email, ThreadSource::Automation, ThreadSource::Stack] as $source) {
        $thread->forceFill(['source' => $source])->save();

        expect(app(ThreadConnections::class)->startLine($thread))->toBe([])
            ->and(publicGateRoute($thread, 'acme-errors')->content)->toContain('connection_call is off')
            ->and(publicGateCallJob($thread, $sentry))->toContain('connection_call is off');
    }
});

it('has the call job read Sentry on an alert turn and refuse a tool that writes and another connection', function (): void {
    resolveHostsPublicly();
    fakeMcpServer('Stack trace of the error');
    $thread = publicGateAlertThread();
    $sentry = Connection::query()->where('slug', 'acme-errors')->sole();
    ConnectionCredential::factory()->create(['connection_id' => $sentry->id, 'user_id' => null]);
    ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => null]);

    expect(publicGateCallJob($thread, $sentry))->toContain('Stack trace of the error')
        ->and(publicGateCallJob($thread, $sentry, 'update_issue'))->toContain('connection_call is off')
        ->and(publicGateCallJob($thread, $this->connection))->toContain('connection_call is off');
});

it('does not say that Sentry is on when the runner is offered none of its tools', function (): void {
    $thread = publicGateAlertThread();
    $sentry = Connection::query()->where('slug', 'acme-errors')->sole();
    $reads = $sentry->tools;

    foreach ([
        [true, ['tools' => $reads]],
        [false, ['allowed_tools' => ['update_issue']]],
        [false, ['allowed_tools' => null, 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => []]]]],
        [false, ['tools' => null]],
    ] as [$isOn, $attributes]) {
        $sentry->update($attributes);

        expect(app(ThreadConnections::class)->startLine($thread) !== [])->toBe($isOn)
            ->and(PublicRepoLimitsData::for('acme/storefront', $this->dana, $thread)['connectionsOff'])->toBe(['text' => 'Started by a Sentry alert', 'isSentryOn' => $isOn])
            ->and(str_contains(YakPromptBuilder::refreshThreadSystemPrompt($thread), 'Sentry stays on'))->toBe($isOn);
    }
});

it('waits for a person before it keeps a Sentry connection that works for chosen or signed-in people', function (array $attributes): void {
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

it('lets a person with write access turn all connections on for a thread from outside, and anyone who drives it turn them off', function (): void {
    $thread = publicGateAlertThread();
    publicGateTurn($thread, 'thread', $this->dana);

    $this->actingAs($this->dana)->post(route('threads.connections.store', $thread))->assertRedirect()->assertSessionMissing('error');

    expect($thread->fresh()->connections_turned_on_by_user_id)->toBe($this->dana->id)
        ->and(app(ThreadConnections::class)->startLine($thread->fresh()))->toHaveCount(2);

    publicGateTurn($thread, 'automation');
    expect(publicGateReason($thread))->toBe(ConnectionsOffReason::TurnNotFromPerson);

    publicGateTurn($thread, 'thread', $this->dana);
    $this->actingAs($this->sam)->delete(route('threads.connections.destroy', $thread))->assertRedirect();
    expect(publicGateReason($thread))->toBe(ConnectionsOffReason::StartedByOutside);
});

it('refuses to turn connections on without a known write access, without asking GitHub', function (): void {
    Queue::fake();
    $thread = publicGateAlertThread();

    foreach ([null, 'read'] as $access) {
        if ($access !== null) {
            publicGateGrant($this->sam, $access);
        }

        $this->actingAs($this->sam)->post(route('threads.connections.store', $thread))->assertRedirect()->assertSessionHas('error');
    }

    expect($thread->fresh()->connections_turned_on_by_user_id)->toBeNull();

    $this->repository->update(['slug' => 'acme/renamed']);
    publicGateGrant($this->sam);
    expect(app(PublicRepoConnectionGate::class)->mayTurnOn($thread->fresh(), $this->sam))->toBeFalse();
});

it('has no switch for a thread a person started, a sub-thread or a private repo', function (): void {
    $own = publicGateThread();
    $child = Thread::factory()->child($own)->create(['repo' => 'acme/storefront', 'source' => ThreadSource::Stack]);
    $private = Thread::factory()->create(['repo' => Repository::factory()->create()->slug, 'source' => ThreadSource::Sentry]);
    $this->actingAs($this->dana);

    foreach ([$own, $child, $private] as $thread) {
        $this->post(route('threads.connections.store', $thread))->assertNotFound();
        $this->delete(route('threads.connections.destroy', $thread))->assertNotFound();
    }
});

it('keeps connections on in the thread that `/clear` starts, and not in another repository', function (): void {
    Queue::fake();
    $thread = publicGateAlertThread(['connections_turned_on_by_user_id' => $this->dana->id]);
    Repository::factory()->public()->create(['slug' => 'acme/docs']);

    $cleared = app(ThreadFactory::class)->continuing($thread, $thread->headTask());
    expect($cleared->fresh()->connections_turned_on_by_user_id)->toBe($this->dana->id);

    $moved = app(ThreadFactory::class)->moved($cleared->fresh(), $cleared->headTask(), 'acme/docs');
    expect($moved->fresh()->connections_turned_on_by_user_id)->toBeNull();
});

it('asks GitHub about the people of an alert thread before the turn starts, so the prompt does not promise what every call refuses', function (string $permission, bool $isOn): void {
    Queue::fake();
    $thread = publicGateAlertThread(['sandbox_state' => 'running', 'claude_account_id' => ClaudeAccount::factory()->system()->create(['is_default' => true])->id]);
    $thread->runs()->update(['claude_account_id' => $thread->claude_account_id]);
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
