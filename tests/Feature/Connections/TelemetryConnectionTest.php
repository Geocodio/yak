<?php

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionKind;
use App\Enums\ThreadVisibility;
use App\Jobs\Connections\CallConnectionJob;
use App\Jobs\Settings\CheckConnectionToolsJob;
use App\Models\Connection;
use App\Models\ConnectionCall;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionCaller;
use App\Services\Connections\ConnectionToolsChecker;
use App\Services\Connections\TelemetryConnectionRow;
use App\Services\Connections\ThreadConnections;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\Contracts\BrokerStreams;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';

const TELEMETRY_STORE = 'http://telemetryd.test:4319';

const TELEMETRY_READ_TOOLS = ['compare_traces', 'list_monitors', 'list_services', 'list_traces', 'query_logs', 'query_metrics', 'query_range', 'search_traces', 'trace_context', 'trace_markdown', 'trace_summary'];

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    setUpOwnTelemetry();
});

function setUpOwnTelemetry(bool $isSetUp = true): void
{
    config()->set('yak.connections.own_telemetry', $isSetUp);

    foreach (['metrics', 'traces', 'logs'] as $store) {
        config()->set("telemetry-ui.connections.{$store}.url", TELEMETRY_STORE);
    }
}

function fakeTelemetryd(array $services = ['yak']): void
{
    Http::fake([
        TELEMETRY_STORE . '/api/v1/status/buildinfo' => Http::response(['status' => 'success', 'data' => ['version' => '0.72.2']]),
        TELEMETRY_STORE . '/api/v1/label/*' => Http::response(['status' => 'success', 'data' => $services]),
        TELEMETRY_STORE . '/api/search/tags*' => Http::response(['tagNames' => []]),
        TELEMETRY_STORE . '/loki/api/v1/labels*' => Http::response(['status' => 'success', 'data' => []]),
        TELEMETRY_STORE . '/api/search*' => Http::response(['traces' => [['traceID' => 'abc123', 'rootServiceName' => 'yak', 'rootTraceName' => 'GET /threads/{thread}', 'startTimeUnixNano' => (string) (now()->getTimestamp() * 1_000_000_000), 'durationMs' => 1234]]]),
    ]);
}

function telemetryRow(array $attributes = []): Connection
{
    app(TelemetryConnectionRow::class)->ensure();
    $row = Connection::query()->where('kind', ConnectionKind::Telemetry)->sole();
    $row->update(['is_active' => true, ...$attributes]);

    return $row;
}

it('has no row while telemetry is not set up', function () {
    setUpOwnTelemetry(false);

    $this->actingAs(User::factory()->admin()->create())->get(route('connections.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('connections', 0));

    expect(Connection::withTrashed()->count())->toBe(0);
});

it('adds its row by itself, turned off and sensitive, with no address to show', function () {
    $this->actingAs(User::factory()->admin()->create())->get(route('connections.index'))
        ->assertInertia(fn (AssertableInertia $page) => $page->has('connections', 1)
            ->where('connections.0.name', 'Yak telemetry')
            ->where('connections.0.kind', 'telemetry')
            ->where('connections.0.url', null)
            ->where('connections.0.status', 'off')
            ->where('connections.0.isSensitive', true)
            ->where('connections.0.canSignIn', false));

    app(TelemetryConnectionRow::class)->ensure();

    expect(Connection::query()->count())->toBe(1);
});

it('takes the row away when telemetry is no longer set up, and brings it back as it was', function () {
    $row = telemetryRow(['is_sensitive' => false]);

    setUpOwnTelemetry(false);
    app(TelemetryConnectionRow::class)->ensure();
    expect(Connection::query()->count())->toBe(0);

    setUpOwnTelemetry();
    app(TelemetryConnectionRow::class)->ensure();
    expect(Connection::query()->sole()->id)->toBe($row->id)
        ->and($row->fresh()->is_active)->toBeTrue()
        ->and($row->fresh()->is_sensitive)->toBeFalse();
});

it('cannot be removed or given an address', function () {
    $row = telemetryRow();
    $this->actingAs(User::factory()->admin()->create());

    $this->delete(route('connections.destroy', $row))->assertSessionHas('error');
    $this->patch(route('connections.update', $row), ['url' => 'https://elsewhere.example.com/mcp', 'auth' => 'token', 'account_mode' => 'personal']);

    expect($row->fresh()->trashed())->toBeFalse()
        ->and($row->fresh()->url)->toBeNull()
        ->and($row->fresh()->auth->value)->toBe('none')
        ->and($row->fresh()->account_mode->value)->toBe('shared');
});

it('reads its tools when an admin turns it on', function () {
    $row = telemetryRow(['is_active' => false]);

    $this->actingAs(User::factory()->admin()->create())->patch(route('connections.update', $row), ['is_active' => true]);

    Queue::assertPushed(CheckConnectionToolsJob::class, fn (CheckConnectionToolsJob $job) => $job->connectionId === $row->id);
});

it('offers and allows the tools that read, never monitor', function (bool $isWriteOn) {
    config()->set('telemetry-ui.mcp.write', $isWriteOn);
    fakeTelemetryd();
    $row = telemetryRow();
    $admin = User::factory()->admin()->create();
    $run = ActionRuns::start($admin, CheckConnectionToolsJob::runKind($row), $admin);

    app()->call([new CheckConnectionToolsJob($row->id, $admin->id, $run->id), 'handle']);

    $row->refresh();
    expect(collect($row->tools)->pluck('name')->sort()->values()->all())->toBe(TELEMETRY_READ_TOOLS)
        ->and(collect($row->allowed_tools)->sort()->values()->all())->toBe(TELEMETRY_READ_TOOLS)
        ->and($row->last_error)->toBeNull();

    $row->update(['allowed_tools' => null]);
    $answer = app(ConnectionCaller::class)->call($row, $admin, 'monitor', ['action' => 'place']);

    expect($answer->isError)->toBeTrue();
})->with(['write off' => [false], 'write on' => [true]]);

it('is offered to a thread with its tools', function () {
    fakeTelemetryd();
    $row = telemetryRow();
    app(ConnectionToolsChecker::class)->check($row, null);
    [$thread] = runningTurnFor();

    $entry = collect(app(ThreadConnections::class)->startLine($thread))->firstWhere('slug', 'yak-telemetry');

    expect(array_column($entry['tools'], 'name'))->toContain('trace_summary')->not->toContain('monitor');
});

it('answers from telemetryd and logs the call', function () {
    fakeTelemetryd();
    $row = telemetryRow();

    $answer = app(ConnectionCaller::class)->call($row, null, 'search_traces', ['query' => '{ status = error }']);

    expect($answer->isError)->toBeFalse()
        ->and($answer->text)->toContain('abc123', 'GET /threads/{thread}')
        ->and(ConnectionCall::query()->sole()->tool)->toBe('search_traces');
    Http::assertSent(fn (Request $request) => str_starts_with($request->url(), TELEMETRY_STORE . '/api/search'));
});

it('answers that there is nothing when telemetryd is empty', function () {
    fakeTelemetryd(services: []);
    $row = telemetryRow();

    $answer = app(ConnectionCaller::class)->call($row, null, 'list_services', []);

    expect($answer->isError)->toBeFalse()->and($answer->text)->toContain('"services":[]');
});

it('refuses a person the connection is not for', function () {
    $row = telemetryRow(['access' => ConnectionAccess::Chosen]);

    $answer = app(ConnectionCaller::class)->call($row, User::factory()->create(), 'list_services', []);

    expect($answer->text)->toBe('You may not use Yak telemetry.');
    Http::assertNothingSent();
});

it('makes the thread private at the first call', function () {
    fakeTelemetryd();
    $row = telemetryRow();
    $person = User::factory()->create();
    [$thread] = runningTurnFor();
    $thread->update(['visibility' => ThreadVisibility::Team, 'owner_user_id' => $person->id]);
    $callId = '22222222-2222-4222-8222-222222222222';
    DB::table('thread_tool_calls')->insert(['thread_id' => $thread->id, 'call_id' => $callId, 'generation' => 1, 'tool' => 'connection_call', 'created_at' => now(), 'updated_at' => now()]);

    app()->call([new CallConnectionJob($thread->id, $callId, $row->id, $person->id, 'list_services', []), 'handle']);

    $result = collect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->firstWhere('type', 'tool_result');
    expect(Thread::query()->withoutGlobalScopes()->find($thread->id)->visibility)->toBe(ThreadVisibility::Private)
        ->and($result['content'])->toContain('yak');
});

it('says in one sentence that telemetryd does not answer', function (string $tool, array $arguments, string $reason, string $sentence) {
    Http::fake(['*' => fn () => throw new ConnectionException($reason)]);
    $row = telemetryRow();

    $answer = app(ConnectionCaller::class)->call($row, null, $tool, $arguments);

    expect($answer->isError)->toBeTrue()->and($answer->text)->toBe($sentence);
})->with([
    'search' => ['search_traces', ['query' => '{}'], 'cURL error 7: Failed to connect', 'Yak could not reach Yak telemetry.'],
    'a slow store' => ['trace_summary', ['trace_id' => 'abc123'], 'cURL error 28: Operation timed out', 'Yak telemetry did not answer in time.'],
    'a tool that hides errors' => ['list_services', [], 'cURL error 7: Failed to connect', 'Yak could not reach Yak telemetry.'],
]);

it('shows on the row that telemetryd does not answer', function () {
    Http::fake(['*' => fn () => throw new ConnectionException('cURL error 7: Failed to connect')]);
    $row = telemetryRow();

    expect(app(ConnectionToolsChecker::class)->check($row, null))->toBeFalse()
        ->and($row->fresh()->last_error)->toBe('Yak telemetry: the metrics store did not answer.');
});

it('starts no request after the time limit of a call', function () {
    fakeTelemetryd();
    $row = telemetryRow();
    config()->set('yak.connections.call_timeout_seconds', 0);

    $answer = app(ConnectionCaller::class)->call($row, null, 'search_traces', ['query' => '{}']);

    expect($answer->text)->toBe('Yak telemetry did not answer in time.');
    Http::assertNothingSent();

    // The limit ends with the call: a later request of the worker is not held to it.
    expect(Http::get(TELEMETRY_STORE . '/api/search')->successful())->toBeTrue();
});

it('passes on why telemetryd refused a query', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 'unsupported_feature', 'message' => 'TraceQL `| count` is not supported by telemetryd']], 400)]);
    $row = telemetryRow();

    $answer = app(ConnectionCaller::class)->call($row, null, 'search_traces', ['query' => '{ } | count() > 3']);

    expect($answer->isError)->toBeTrue()
        ->and($answer->text)->toBe('The telemetry backend refused the query (status 400): TraceQL `| count` is not supported by telemetryd');
});
