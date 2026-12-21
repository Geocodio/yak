<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAccountMode;
use App\Enums\ConnectionAuth;
use App\Enums\ThreadVisibility;
use App\Jobs\Connections\CallConnectionJob;
use App\Jobs\Connections\ExpireConnectionCallJob;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\ConnectionCredential;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Connections\ConnectionCaller;
use App\Services\Connections\ConnectionToolRouter;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\YakToolRouter;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

const SECRET_TOKEN = 'tok-secret-9f8e7d6c5b4a';

beforeEach(function () {
    Queue::fake();
    resolveHostsPublicly();
    $this->connection = Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics']);
    ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => null, 'secret' => ['token' => SECRET_TOKEN]]);
});

/**
 * @return list<array<string, mixed>>
 */
function connectionResults(Thread $thread): array
{
    return array_values(array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'tool_result'));
}

function connectionCallLine(string $callId = '11111111-1111-4111-8111-111111111111', string $slug = 'analytics', string $tool = 'read_report', array $arguments = ['report' => 'sales']): YakToolCall
{
    return new YakToolCall($callId, 'connection_call', ['connection' => $slug, 'tool' => $tool, 'arguments' => $arguments]);
}

function routeConnectionCall(Thread $thread, YakToolCall $call): YakToolResult
{
    DB::table('thread_tool_calls')->insertOrIgnore(['thread_id' => $thread->id, 'call_id' => $call->callId, 'generation' => $thread->runner_generation, 'tool' => $call->tool, 'created_at' => now(), 'updated_at' => now()]);

    return app(ConnectionToolRouter::class, ['inner' => app(YakToolRouter::class)])->handle($thread, $call);
}

function runConnectionJob(Thread $thread, YakToolCall $call, Connection $connection, ?User $person): void
{
    DB::table('thread_tool_calls')->insertOrIgnore(['thread_id' => $thread->id, 'call_id' => $call->callId, 'generation' => 1, 'tool' => $call->tool, 'created_at' => now(), 'updated_at' => now()]);
    app()->call([new CallConnectionJob($thread->id, $call->callId, $connection->id, $person?->id, $call->input['tool'], $call->input['arguments']), 'handle']);
}

it('the router answers pending and the job answers once', function () {
    actAs(User::factory()->create());
    [$thread] = runningTurnFor();

    $result = routeConnectionCall($thread, connectionCallLine());

    expect($result->isPending)->toBeTrue();
    Queue::assertPushed(CallConnectionJob::class, 1);
    Queue::assertPushed(ExpireConnectionCallJob::class, fn ($job) => $job->delay !== null);
    expect(connectionResults($thread))->toBe([]);
});

it('the same call id calls the server once', function () {
    fakeMcpServer('Revenue: 42');
    [$thread] = runningTurnFor();

    runConnectionJob($thread, connectionCallLine(), $this->connection, null);
    runConnectionJob($thread, connectionCallLine(), $this->connection, null);

    expect(connectionResults($thread))->toHaveCount(1)
        ->and(connectionResults($thread)[0]['content'])->toBe('Revenue: 42')
        ->and(ConnectionCall::query()->count())->toBe(1);
    expect(collect(Http::recorded())->filter(fn ($pair) => ($pair[0]->data()['method'] ?? null) === 'tools/call')->count())->toBe(1);
});

it('a tool that is not allowed is refused', function () {
    fakeMcpServer();
    $this->connection->update(['allowed_tools' => ['read_*']]);
    actAs(User::factory()->create());
    [$thread] = runningTurnFor();

    $result = routeConnectionCall($thread, connectionCallLine(tool: 'delete_report'));

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('not allowed');
    Http::assertNothingSent();
});

it('64 KB of text is the limit', function () {
    fakeMcpServer(str_repeat('a', 70 * 1024));

    $answer = app(ConnectionCaller::class)->call($this->connection, null, 'read_report', []);

    expect(strlen($answer->text))->toBeLessThan(66 * 1024)->and($answer->text)->toContain('Cut');
});

it('HTML, 401, timeout and no answer give one sentence each', function (string $kind, string $sentence) {
    Http::fake(['*' => match ($kind) {
        'html' => Http::response('<html><body>Gateway</body></html>', 200, ['Content-Type' => 'text/html']),
        'unauthorised' => Http::response('', 401),
        'server error' => Http::response('boom', 500),
        'redirect' => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']),
        'no answer' => fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
    }]);

    $answer = app(ConnectionCaller::class)->call($this->connection, null, 'read_report', []);

    expect($answer->isError)->toBeTrue()->and($answer->text)->toContain($sentence)
        ->and($answer->text)->not->toContain(SECRET_TOKEN)->not->toContain('mcp.example.com');
})->with([
    ['html', 'not a tool answer'],
    ['unauthorised', 'refused the sign-in'],
    ['server error', 'not a tool answer'],
    ['redirect', 'not a tool answer'],
    ['no answer', 'did not answer'],
]);

it('the log has the query without secrets and no output', function () {
    fakeMcpServer('Revenue: 42');
    [$thread] = runningTurnFor();
    $call = connectionCallLine(arguments: ['report' => 'sales', 'api_key' => 'abc-123-secret', 'note' => str_repeat('n', 3000)]);

    runConnectionJob($thread, $call, $this->connection, null);

    $row = ConnectionCall::query()->firstOrFail();
    expect($row->input)->toContain('sales')->not->toContain('abc-123-secret')->and(mb_strlen($row->input))->toBeLessThanOrEqual(2000)
        ->and($row->thread_id)->toBe($thread->id)->and($row->tool)->toBe('read_report')
        ->and(json_encode($row->toArray()))->not->toContain('Revenue: 42');
});

it('60 calls a minute', function () {
    fakeMcpServer();
    RateLimiter::clear('connection-calls:' . $this->connection->id . ':0');

    foreach (range(1, 60) as $ignored) {
        app(ConnectionCaller::class)->call($this->connection, null, 'read_report', []);
    }
    $sixtyFirst = app(ConnectionCaller::class)->call($this->connection, null, 'read_report', []);

    expect($sixtyFirst->isError)->toBeTrue()->and($sixtyFirst->text)->toContain('Too many calls');
});

it('no token in payload, log, event or exception text', function () {
    Log::spy();
    Http::fake(['*' => Http::response('<html>' . SECRET_TOKEN . '</html>', 200, ['Content-Type' => 'text/html'])]);
    [$thread] = runningTurnFor();
    $call = connectionCallLine();

    runConnectionJob($thread, $call, $this->connection, null);

    $job = new CallConnectionJob($thread->id, '11111111-1111-4111-8111-111111111111', $this->connection->id, null, 'read_report', ['report' => 'sales']);
    expect(serialize($job))->not->toContain(SECRET_TOKEN)
        ->and(json_encode(ConnectionCall::query()->get()->toArray()))->not->toContain(SECRET_TOKEN)
        ->and(json_encode(connectionResults($thread)))->not->toContain(SECRET_TOKEN)
        ->and(json_encode(DB::table('thread_events')->get()))->not->toContain(SECRET_TOKEN);
    Log::shouldNotHaveReceived('error', fn (...$arguments) => str_contains(json_encode($arguments), SECRET_TOKEN));
});

it('sends the token to the server as a bearer header', function () {
    fakeMcpServer();

    app(ConnectionCaller::class)->call($this->connection, null, 'read_report', []);

    Http::assertSent(fn (Request $request) => $request->header('Authorization') === ['Bearer ' . SECRET_TOKEN]);
});

it('answers a call that nobody answered in time with a sentence', function () {
    [$thread] = runningTurnFor();
    $call = connectionCallLine();
    routeConnectionCall($thread, $call);

    app()->call([new ExpireConnectionCallJob($thread->id, '11111111-1111-4111-8111-111111111111', 'Analytics'), 'handle']);
    app()->call([new ExpireConnectionCallJob($thread->id, '11111111-1111-4111-8111-111111111111', 'Analytics'), 'handle']);

    expect(connectionResults($thread))->toHaveCount(1)->and(connectionResults($thread)[0]['content'])->toBe('Analytics did not answer in time.');
});

it('does not call for a runner that was replaced', function () {
    fakeMcpServer();
    [$thread] = runningTurnFor();
    routeConnectionCall($thread, connectionCallLine());
    $thread->forceFill(['runner_generation' => 2])->save();

    runConnectionJob($thread->fresh(), connectionCallLine(), $this->connection, null);

    Http::assertNothingSent();
});

describe('whose account', function () {
    beforeEach(function () {
        $this->connection->update(['account_mode' => ConnectionAccountMode::Personal, 'auth' => ConnectionAuth::Token]);
        $this->priya = User::factory()->create(['name' => 'Priya Shah']);
        $this->sam = User::factory()->create(['name' => 'Sam Lee']);
        ConnectionCredential::query()->where('connection_id', $this->connection->id)->delete();
        ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => $this->priya->id, 'secret' => ['token' => 'priya-token-1234']]);
        ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => $this->sam->id, 'secret' => ['token' => 'sam-token-5678']]);
    });

    it('the account of the running turn\'s person is used', function () {
        fakeMcpServer();

        app(ConnectionCaller::class)->call($this->connection, $this->priya, 'read_report', []);

        Http::assertSent(fn (Request $request) => $request->header('Authorization') === ['Bearer priya-token-1234']);
        Http::assertNotSent(fn (Request $request) => $request->header('Authorization') === ['Bearer sam-token-5678']);
    });

    it('a turn without a person uses shared accounts only', function () {
        fakeMcpServer();
        actAs(null);
        [$thread] = runningTurnFor();

        $result = routeConnectionCall($thread, connectionCallLine());

        expect($result->isError)->toBeTrue()->and($result->content)->toContain('needs a person who signed in');
        Http::assertNothingSent();

        $shared = Connection::factory()->create(['slug' => 'docs', 'name' => 'Docs', 'auth' => ConnectionAuth::None]);
        expect(routeConnectionCall($thread, connectionCallLine('22222222-2222-4222-8222-222222222222', 'docs'))->isPending)->toBeTrue()
            ->and($shared->exists)->toBeTrue();
    });

    it('a person without sign-in gets a card and the agent a sentence', function () {
        $priya = User::factory()->create(['name' => 'Priya Shah']);
        actAs($priya);
        [$thread] = runningTurnFor();

        $result = routeConnectionCall($thread, connectionCallLine());
        $laterRun = TaskRun::factory()->create(['thread_id' => $thread->id]);
        routeConnectionCall($thread, connectionCallLine('22222222-2222-4222-8222-222222222222'));

        expect($result->isError)->toBeTrue()->and($result->content)->toContain('Priya Shah must sign in to Analytics')
            ->and(ThreadConnectionRequest::query()->where('thread_id', $thread->id)->where('user_id', $priya->id)->where('kind', 'sign_in')->where('state', 'open')->sole()->task_run_id)->toBe($laterRun->id);
    });

    it('a person who lost access is refused at the next call', function () {
        $this->connection->update(['access' => ConnectionAccess::Chosen]);
        $this->connection->users()->attach($this->priya->id);
        fakeMcpServer();

        expect(app(ConnectionCaller::class)->call($this->connection, $this->priya, 'read_report', [])->isError)->toBeFalse();

        $this->connection->users()->detach($this->priya->id);
        $refused = app(ConnectionCaller::class)->call($this->connection, $this->priya, 'read_report', []);

        expect($refused->isError)->toBeTrue()->and($refused->text)->toContain('may not use');

        actAs($this->priya);
        [$thread] = runningTurnFor();
        expect(routeConnectionCall($thread, connectionCallLine())->isError)->toBeTrue();
    });
});

it('never stores an error text that came from the server', function () {
    fakeMcpServer('Query failed for customer jane@example.com: secret-row-17', isError: true);
    [$thread] = runningTurnFor();

    runConnectionJob($thread, connectionCallLine(), $this->connection, null);

    $row = ConnectionCall::query()->firstOrFail();
    expect($row->is_error)->toBeTrue()->and((string) $row->error)->not->toContain('jane@example.com')->not->toContain('secret-row-17')->and((string) $row->error)->not->toBe('');
});

it('stores Yak\'s own sentence for a failure as it is', function () {
    Http::fake(['*' => Http::response('', 401)]);
    [$thread] = runningTurnFor();

    runConnectionJob($thread, connectionCallLine(), $this->connection, null);

    expect(ConnectionCall::query()->firstOrFail()->error)->toContain('refused the sign-in');
});

it('a plain 403 does not break the shared sign-in', function () {
    Http::fake(['*' => Http::response('', 403)]);

    $answer = app(ConnectionCaller::class)->call($this->connection, null, 'read_report', []);

    expect($answer->text)->toContain('did not permit')
        ->and($this->connection->credentials()->whereNotNull('broken_at')->count())->toBe(0);
});

it('puts the sensitive-data rule in front of an answer of a sensitive connection', function () {
    fakeMcpServer('Revenue: 42');
    $this->connection->forceFill(['is_sensitive' => true])->save();
    [$thread] = runningTurnFor();
    $thread->forceFill(['owner_user_id' => User::factory()->create()->id])->save();

    runConnectionJob($thread, connectionCallLine(), $this->connection, null);

    expect(json_encode(connectionResults($thread)))->toContain('SENSITIVE DATA:')->toContain('Revenue: 42');
});

it('the card for sensitive data names the turn that made the call', function () {
    $owner = User::factory()->create();
    $this->connection->forceFill(['is_sensitive' => true, 'access' => ConnectionAccess::Chosen])->save();
    $this->connection->users()->attach($owner->id);
    User::factory()->create();
    [$thread] = runningTurnFor();
    $thread->forceFill(['owner_user_id' => $owner->id, 'visibility' => ThreadVisibility::Team])->save();

    runConnectionJob($thread, connectionCallLine(), $this->connection, $owner);

    expect(ThreadConnectionRequest::query()->where('kind', 'sensitive')->sole()->task_run_id)->toBe($thread->runs()->max('id'))->not->toBeNull();
});

it('the sensitive-data rule runs in the job, so the router never locks the root while the driver holds a sub-thread', function () {
    fakeMcpServer('Revenue: 42');
    $this->connection->forceFill(['is_sensitive' => true])->save();
    $owner = User::factory()->create();
    $root = Thread::factory()->create(['owner_user_id' => $owner->id]);
    $child = Thread::factory()->child($root)->create(['runner_generation' => 1]);
    actAs($owner);
    $beginnings = 0;
    Event::listen(TransactionBeginning::class, function () use (&$beginnings): void {
        $beginnings++;
    });

    $result = routeConnectionCall($child, connectionCallLine());

    expect($result->isPending)->toBeTrue()
        ->and($beginnings)->toBe(0)
        ->and($root->fresh()->visibility)->toBe(ThreadVisibility::Team);

    runConnectionJob($child->fresh(), connectionCallLine(), $this->connection, $owner);

    expect($beginnings)->toBeGreaterThan(0)
        ->and($root->fresh()->visibility)->toBe(ThreadVisibility::Private);
});

it('shows one quiet line for each connection and turn that says whose account Yak read with', function () {
    fakeMcpServer('Revenue: 42');
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    [$thread] = runningTurnFor();

    runConnectionJob($thread, connectionCallLine('11111111-1111-4111-8111-111111111111'), $this->connection, $priya);
    runConnectionJob($thread, connectionCallLine('22222222-2222-4222-8222-222222222222'), $this->connection, $priya);

    $lines = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->get();

    expect($lines)->toHaveCount(1)
        ->and($lines->first()->payload)->toMatchArray(['kind' => 'connection.read', 'text' => $this->connection->name])
        ->and($lines->first()->payload['actor']['name'])->toBe('Priya Shah');
});

it('the log row exists before the request is sent and is completed after the answer', function () {
    $seenWhileSending = null;
    fakeMcpServer(function () use (&$seenWhileSending) {
        $seenWhileSending = ConnectionCall::query()->first()?->only(['tool', 'duration_ms']);

        return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => 'ok']], 'isError' => false]], 200, ['Content-Type' => 'application/json']);
    });

    app(ConnectionCaller::class)->call($this->connection, null, 'read_report', ['report' => 'sales']);

    expect($seenWhileSending)->toBe(['tool' => 'read_report', 'duration_ms' => null])
        ->and(ConnectionCall::query()->sole()->duration_ms)->not->toBeNull();
});

it('a call that is not made by a thread is logged too', function () {
    fakeMcpServer();

    app(ConnectionCaller::class)->call($this->connection, null, 'read_report', []);

    expect(ConnectionCall::query()->sole()->thread_id)->toBeNull();
});
