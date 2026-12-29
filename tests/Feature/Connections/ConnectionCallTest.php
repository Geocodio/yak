<?php

use App\DataTransferObjects\ConnectionAnswer;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ConnectionAccess;
use App\Enums\ConnectionAccountMode;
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

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ConnectionHelpers.php';

const CALL_SECRET_TOKEN = 'tok-secret-9f8e7d6c5b4a';
const FIRST_CALL_ID = '11111111-1111-4111-8111-111111111111';
const SECOND_CALL_ID = '22222222-2222-4222-8222-222222222222';

beforeEach(function () {
    Queue::fake();
    resolveHostsPublicly();
    $this->connection = Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics']);
    ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => null, 'secret' => ['token' => CALL_SECRET_TOKEN]]);
});

/** @param array<string, mixed> $arguments */
function connectionToolCall(string $callId = FIRST_CALL_ID, string $slug = 'analytics', string $tool = 'read_report', array $arguments = ['report' => 'sales']): YakToolCall
{
    return new YakToolCall($callId, 'connection_call', ['connection' => $slug, 'tool' => $tool, 'arguments' => $arguments]);
}

function recordToolCall(Thread $thread, YakToolCall $call): void
{
    DB::table('thread_tool_calls')->insertOrIgnore(['thread_id' => $thread->id, 'call_id' => $call->callId, 'generation' => $thread->runner_generation, 'tool' => $call->tool, 'created_at' => now(), 'updated_at' => now()]);
}

function routeToConnection(Thread $thread, YakToolCall $call): YakToolResult
{
    recordToolCall($thread, $call);

    return (new ConnectionToolRouter(app(YakToolRouter::class)))->handle($thread, $call);
}

function handleConnectionCall(Thread $thread, YakToolCall $call, Connection $connection, ?User $person = null): void
{
    recordToolCall($thread, $call);
    app()->call([new CallConnectionJob($thread->id, $call->callId, $connection->id, $person?->id, $call->input['tool'], $call->input['arguments']), 'handle']);
}

/** @return list<string> the text of every answer the runner got */
function toolAnswersOf(Thread $thread): array
{
    $results = array_filter(app(BrokerStreams::class)->commands('threads:' . $thread->id), fn (array $command): bool => $command['type'] === 'tool_result');

    return array_values(array_column($results, 'content'));
}

function callAnalytics(Connection $connection, ?User $person = null): ConnectionAnswer
{
    return app(ConnectionCaller::class)->call($connection, $person, 'read_report', []);
}

it('answers pending, queues the call with a deadline and answers once when nobody answered in time', function () {
    [$thread] = runningTurnFor();

    expect(routeToConnection($thread, connectionToolCall())->isPending)->toBeTrue()
        ->and(toolAnswersOf($thread))->toBe([]);

    Queue::assertPushed(CallConnectionJob::class, 1);
    Queue::assertPushed(ExpireConnectionCallJob::class, fn (ExpireConnectionCallJob $job) => $job->delay !== null);

    $expire = fn () => app()->call([new ExpireConnectionCallJob($thread->id, FIRST_CALL_ID, 'Analytics'), 'handle']);
    $expire();
    $expire();

    expect(toolAnswersOf($thread))->toBe(['Analytics did not answer in time.']);
});

it('calls the server once for one call id, sends the token and logs the query without secrets or output', function () {
    Log::spy();
    fakeMcpServer('Revenue: 42', urls: 'mcp.example.com/*');
    [$thread] = runningTurnFor();
    $call = connectionToolCall(arguments: ['report' => 'sales', 'nested' => ['api_key' => 'abc-123-secret'], 'note' => str_repeat('n', 3000)]);

    handleConnectionCall($thread, $call, $this->connection);
    handleConnectionCall($thread, $call, $this->connection);

    expect(toolAnswersOf($thread))->toBe(['Revenue: 42']);
    expect(Http::recorded(fn (Request $request) => ($request->data()['method'] ?? null) === 'tools/call'))->toHaveCount(1);
    Http::assertSent(fn (Request $request) => $request->header('Authorization') === ['Bearer ' . CALL_SECRET_TOKEN]);

    $row = ConnectionCall::query()->sole();
    expect($row->input)->toContain('sales')->toContain('[removed]')->not->toContain('abc-123-secret')
        ->and(mb_strlen($row->input))->toBe(2000)
        ->and([$row->thread_id, $row->tool, $row->is_error, $row->error])->toBe([$thread->id, 'read_report', false, null])
        ->and(json_encode($row->toArray()))->not->toContain('Revenue: 42');

    $job = new CallConnectionJob($thread->id, FIRST_CALL_ID, $this->connection->id, null, 'read_report', []);
    expect(serialize($job) . json_encode($row->toArray()) . json_encode(DB::table('thread_events')->get()))->not->toContain(CALL_SECRET_TOKEN);
    Log::shouldNotHaveReceived('error');
});

it('writes the log row before the request leaves and completes it after the answer', function () {
    $seenWhileSending = null;
    fakeMcpServer(function () use (&$seenWhileSending) {
        $seenWhileSending = ConnectionCall::query()->first()?->only(['tool', 'duration_ms']);

        return Http::response(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['content' => [['type' => 'text', 'text' => 'ok']], 'isError' => false]]);
    }, urls: 'mcp.example.com/*');

    callAnalytics($this->connection);

    expect($seenWhileSending)->toBe(['tool' => 'read_report', 'duration_ms' => null])
        ->and(ConnectionCall::query()->sole())->duration_ms->not->toBeNull()->thread_id->toBeNull();
});

it('keeps an error text of the server out of the log', function () {
    fakeMcpServer('Query failed for customer jane@example.com', isError: true, urls: 'mcp.example.com/*');

    expect(callAnalytics($this->connection))->isError->toBeTrue()->text->toContain('jane@example.com')
        ->and(ConnectionCall::query()->sole())->is_error->toBeTrue()->error->toBe('The tool reported an error.');
});

it('turns a failure into one sentence without the token or the address, and logs it', function (Closure $answer, string $sentence, bool $isBroken) {
    Log::spy();
    Http::fake(['mcp.example.com/*' => $answer()]);

    $result = callAnalytics($this->connection);

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toContain($sentence)->not->toContain(CALL_SECRET_TOKEN)->not->toContain('mcp.example.com')
        ->and(ConnectionCall::query()->sole()->error)->toContain($sentence)
        ->and($this->connection->credentials()->sole()->broken_at !== null)->toBe($isBroken);
    Log::shouldNotHaveReceived('error');
})->with([
    'a web page that repeats the token' => [fn () => Http::response('<html>' . CALL_SECRET_TOKEN . '</html>', 200, ['Content-Type' => 'text/html']), 'not a tool answer', false],
    'a server error' => [fn () => Http::response('boom', 500), 'not a tool answer', false],
    'a redirect' => [fn () => Http::response('', 302, ['Location' => 'http://169.254.169.254/latest']), 'not a tool answer', false],
    'a timeout' => [fn () => fn () => throw new ConnectionException('cURL error 28: Operation timed out'), 'Analytics did not answer in time.', false],
    'no connection' => [fn () => fn () => throw new ConnectionException('cURL error 7: Failed to connect'), 'Yak could not reach Analytics.', false],
    'a 403' => [fn () => Http::response('', 403), 'did not permit this call', false],
    'a 401' => [fn () => Http::response('', 401), 'Analytics refused the sign-in.', true],
]);

it('cuts an answer at 64 KB of text', function () {
    fakeMcpServer(str_repeat('a', 70 * 1024), urls: 'mcp.example.com/*');

    expect(callAnalytics($this->connection)->text)->toBe(str_repeat('a', 64 * 1024) . "\n[Cut: the answer was longer than 64 KB.]");
});

it('limits the calls to a connection in a minute, 60 by default', function () {
    expect(config('yak.connections.calls_per_minute'))->toBe(60);
    config(['yak.connections.calls_per_minute' => 2]);
    fakeMcpServer(urls: 'mcp.example.com/*');

    expect([callAnalytics($this->connection)->isError, callAnalytics($this->connection)->isError])->toBe([false, false])
        ->and(callAnalytics($this->connection))->isError->toBeTrue()->text->toContain('Too many calls to Analytics');

    $this->travel(61)->seconds();
    expect(callAnalytics($this->connection)->isError)->toBeFalse();
});

it('refuses a tool that is not allowed, in the router and at the call', function () {
    $this->connection->update(['allowed_tools' => ['read_*']]);
    [$thread] = runningTurnFor();

    expect(routeToConnection($thread, connectionToolCall(tool: 'delete_report')))->isError->toBeTrue()->content->toContain('not allowed')
        ->and(app(ConnectionCaller::class)->call($this->connection, null, 'delete_report', []))->isError->toBeTrue()->text->toContain('not allowed');

    Http::assertNothingSent();
    Queue::assertNothingPushed();
});

it('calls nothing for a runner that was replaced', function () {
    [$thread] = runningTurnFor();
    recordToolCall($thread, connectionToolCall());
    $thread->forceFill(['runner_generation' => 2])->save();

    handleConnectionCall($thread, connectionToolCall(), $this->connection);

    Http::assertNothingSent();
    expect(toolAnswersOf($thread))->toBe([]);
});

it('uses the account of the person, refuses one who lost access and shows one line per turn for the reads', function () {
    $this->connection->update(['account_mode' => ConnectionAccountMode::Personal, 'access' => ConnectionAccess::Chosen]);
    ConnectionCredential::query()->delete();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    foreach (['priya-token-1234' => $priya, 'sam-token-5678' => User::factory()->create()] as $token => $person) {
        ConnectionCredential::factory()->create(['connection_id' => $this->connection->id, 'user_id' => $person->id, 'secret' => ['token' => $token]]);
    }
    $this->connection->users()->attach($priya->id);
    fakeMcpServer(urls: 'mcp.example.com/*');
    [$thread] = runningTurnFor();

    handleConnectionCall($thread, connectionToolCall(), $this->connection, $priya);
    handleConnectionCall($thread, connectionToolCall(SECOND_CALL_ID), $this->connection, $priya);

    Http::assertSent(fn (Request $request) => $request->header('Authorization') === ['Bearer priya-token-1234']);
    Http::assertNotSent(fn (Request $request) => $request->header('Authorization') === ['Bearer sam-token-5678']);
    $line = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'action')->sole();
    expect($line->payload)->toMatchArray(['kind' => 'connection.read', 'text' => 'Analytics'])
        ->and($line->payload['actor']['name'])->toBe('Priya Shah');

    $this->connection->users()->detach($priya->id);
    actAs($priya);

    expect(callAnalytics($this->connection, $priya))->isError->toBeTrue()->text->toBe('You may not use Analytics.')
        ->and(routeToConnection($thread, connectionToolCall('33333333-3333-4333-8333-333333333333')))->isError->toBeTrue()->content->toContain('may not use');
});

it('uses shared accounts only in a turn without a person', function () {
    $this->connection->update(['account_mode' => ConnectionAccountMode::Personal]);
    Connection::factory()->create(['slug' => 'docs', 'auth' => 'none']);
    actAs(null);
    [$thread] = runningTurnFor();

    expect(routeToConnection($thread, connectionToolCall()))->isError->toBeTrue()->content->toContain('needs a person who signed in')
        ->and(routeToConnection($thread, connectionToolCall(SECOND_CALL_ID, 'docs'))->isPending)->toBeTrue();
    Http::assertNothingSent();
});

it('asks a person without a sign-in on one card, which names the latest turn', function () {
    $this->connection->update(['account_mode' => ConnectionAccountMode::Personal]);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    actAs($priya);
    [$thread] = runningTurnFor();

    $result = routeToConnection($thread, connectionToolCall());
    $laterRun = TaskRun::factory()->create(['thread_id' => $thread->id]);
    routeToConnection($thread, connectionToolCall(SECOND_CALL_ID));

    expect($result)->isError->toBeTrue()->content->toContain('Priya Shah must sign in to Analytics')
        ->and(ThreadConnectionRequest::query()->sole())->toMatchArray(['thread_id' => $thread->id, 'user_id' => $priya->id, 'kind' => 'sign_in', 'state' => 'open', 'task_run_id' => $laterRun->id]);
    Queue::assertNothingPushed();
});

it('puts the sensitive-data rule before the answer of a sensitive connection', function () {
    fakeMcpServer('Revenue: 42', urls: 'mcp.example.com/*');
    $this->connection->update(['is_sensitive' => true]);
    [$thread] = runningTurnFor();
    $thread->forceFill(['owner_user_id' => User::factory()->create()->id])->save();

    handleConnectionCall($thread, connectionToolCall(), $this->connection);

    expect(toolAnswersOf($thread)[0])->toStartWith('SENSITIVE DATA:')->toEndWith('Revenue: 42');
});

it('names the calling turn on the card for sensitive data and calls nothing before the answer', function () {
    $owner = User::factory()->create();
    $this->connection->update(['is_sensitive' => true, 'access' => ConnectionAccess::Chosen]);
    $this->connection->users()->attach($owner->id);
    User::factory()->create();
    [$thread] = runningTurnFor();
    $thread->forceFill(['owner_user_id' => $owner->id, 'visibility' => ThreadVisibility::Team])->save();

    handleConnectionCall($thread, connectionToolCall(), $this->connection, $owner);

    expect(ThreadConnectionRequest::query()->sole())->kind->toBe('sensitive')->task_run_id->toBe($thread->runs()->max('id'))->not->toBeNull()
        ->and(toolAnswersOf($thread)[0])->toContain('Yak asked on the thread');
    Http::assertNothingSent();
});

it('applies the sensitive-data rule in the job, so the router never locks the root of a sub-thread', function () {
    fakeMcpServer(urls: 'mcp.example.com/*');
    $this->connection->update(['is_sensitive' => true]);
    $owner = User::factory()->create();
    $root = Thread::factory()->create(['owner_user_id' => $owner->id]);
    $child = Thread::factory()->child($root)->create(['runner_generation' => 1]);
    actAs($owner);
    $transactions = 0;
    Event::listen(TransactionBeginning::class, function () use (&$transactions): void {
        $transactions++;
    });

    expect(routeToConnection($child, connectionToolCall())->isPending)->toBeTrue()
        ->and($transactions)->toBe(0)
        ->and($root->fresh()->visibility)->toBe(ThreadVisibility::Team);

    handleConnectionCall($child->fresh(), connectionToolCall(), $this->connection, $owner);

    expect($transactions)->toBeGreaterThan(0)
        ->and($root->fresh()->visibility)->toBe(ThreadVisibility::Private);
});
