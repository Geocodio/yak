<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Enums\ApiResponseState;
use App\Enums\DatasetStatus;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Jobs\Threads\SendApiRequestJob;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

const KEY_COMMAND = 'docker compose exec -T app php artisan app:make-secret-key';

beforeEach(function (): void {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->thread = apiThread(['api' => ['test_keys' => [['label' => 'Main', 'command' => KEY_COMMAND, 'in' => 'query', 'name' => 'api_key'], ['label' => 'Lists', 'command' => KEY_COMMAND . ' --lists', 'in' => 'bearer']]]]);
    $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $this->owner->id, 'created_by_user_id' => $this->owner->id])->save();
    $this->url = fn (string $name, mixed ...$parameters): string => route("threads.api-requests.{$name}", array_merge([$this->thread], ...array_map(fn (mixed $parameter): array => is_array($parameter) ? $parameter : [$parameter], $parameters)));
    $this->payload = fn (array $data = []): array => [
        'clientKey' => (string) Str::uuid(),
        'app' => 'default',
        'method' => 'GET',
        'path' => '/v2/widgets',
        'parameters' => [['name' => 'limit', 'value' => '5', 'isOn' => true]],
        'headers' => [],
        'body' => '',
        'keyLabel' => 'Main',
        ...$data,
    ];
});

/** The routes that name one record, keyed by route name. */
function apiRecordCalls(object $test, ThreadApiResponse $row): array
{
    return [
        'show' => ['get', ($test->url)('show', $row->request)],
        'update' => ['patch', ($test->url)('update', $row->request), ['name' => 'Renamed']],
        'destroy' => ['delete', ($test->url)('destroy', $row->request)],
        'responses.show' => ['get', ($test->url)('responses.show', $row)],
        'responses.cancel' => ['post', ($test->url)('responses.cancel', $row)],
    ];
}

it('keeps every route of the API client from a person who may not use it', function (Closure $deny, int $status): void {
    $row = apiRow($this->thread, ApiResponseState::Queued);
    $calls = [
        'index' => ['get', ($this->url)('index')],
        'missing' => ['get', ($this->url)('missing')],
        'store' => ['post', ($this->url)('store'), ($this->payload)()],
        'endpoints' => ['get', ($this->url)('endpoints')],
        'keys.reset' => ['post', ($this->url)('keys.reset')],
        ...apiRecordCalls($this, $row),
    ];
    $routes = collect(Route::getRoutes()->getRoutesByName())->keys()->filter(fn (string $name): bool => str_starts_with($name, 'threads.api-requests.'));
    expect($routes->map(fn (string $name): string => Str::after($name, 'threads.api-requests.'))->sort()->values()->all())->toBe(collect($calls)->keys()->sort()->values()->all());
    $deny($this);
    $sandboxCalls = count(app(SandboxManager::class)->calls);

    foreach ($calls as $name => $call) {
        expect($this->json(...$call)->status())->toBe($status, $name);
    }

    expect(ThreadApiRequest::query()->pluck('name')->all())->toBe(['List widgets'])
        ->and(ThreadApiResponse::query()->pluck('id')->all())->toBe([$row->id])
        ->and($row->fresh()->state)->toBe(ApiResponseState::Queued)
        ->and(app(SandboxManager::class)->calls)->toHaveCount($sandboxCalls);
    Queue::assertNotPushed(SendApiRequestJob::class);
})->with([
    'a guest' => [fn (object $test) => null, 401],
    'a stranger to a private thread' => [fn (object $test) => $test->actingAs(User::factory()->create()), 404],
    'a teammate who cannot open the repository' => [function (object $test): void {
        $test->thread->forceFill(['visibility' => 'team'])->save();
        askGitHubWhoOpensRepositories();
        letOpen(Repository::factory()->create(['slug' => $test->thread->repo]), RepositoryPermission::Write, $test->owner);
        $test->actingAs(User::factory()->create());
    }, 404],
    'a person the policy does not let view' => [function (object $test): void {
        Gate::before(fn (User $user, string $ability): ?bool => $ability === 'view' ? false : null);
        $test->actingAs($test->owner);
    }, 404],
    'a person the policy does not let drive' => [function (object $test): void {
        Gate::before(fn (User $user, string $ability): ?bool => $ability === 'drive' ? false : null);
        $test->actingAs($test->owner);
    }, 403],
]);

it('gives 404 for a record that is not a listed record of this thread', function (Closure $make): void {
    $row = $make($this);

    foreach (apiRecordCalls($this, $row) as $name => $call) {
        expect($this->actingAs($this->owner)->json(...$call)->status())->toBe(404, $name);
    }

    $this->postJson(($this->url)('store'), ($this->payload)(['requestId' => $row->request->public_id]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.requestId.0', 'This request was deleted. Send it as a new request.');

    expect($row->fresh()->state)->toBe(ApiResponseState::Queued)
        ->and($row->request->fresh()->name)->toBe('List widgets')
        ->and(ThreadApiResponse::count())->toBe(1);
})->with([
    'of another thread' => [fn (object $test) => apiRow(Thread::factory()->create(), ApiResponseState::Queued)],
    'hidden because Claude only explored' => [fn (object $test) => apiRow($test->thread, ApiResponseState::Queued, [], ['is_kept' => false, 'created_by' => 'yak'])],
]);

it('lists requests and responses without the exact request, the answer or a key command', function (): void {
    $answered = apiRow($this->thread, ApiResponseState::Answered, [
        'method' => 'POST',
        'body' => 'marker-body',
        'parameters' => [['name' => 'marker-parameter', 'value' => 'v', 'isOn' => true]],
        'headers' => [['name' => 'X-Marker-Header', 'value' => 'a', 'isOn' => true]],
        'response_body' => '{"marker":"marker-answer"}',
        'response_headers' => '[{"name":"X-Marker-Out","value":"1"}]',
        'sent_by_user_id' => $this->owner->id,
        'code_fingerprint' => str_repeat('b', 64),
    ]);
    apiRow($this->thread, ApiResponseState::Failed, ['code_fingerprint' => null, 'error' => 'No answer after 5 minutes.']);
    $base = apiRow($this->thread, ApiResponseState::Answered, ['code_fingerprint' => 'base:abc']);
    ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'name' => 'marker-hidden', 'is_kept' => false]);
    $this->thread->forceFill(['code_fingerprint' => str_repeat('a', 64)])->save();
    DB::enableQueryLog();

    $json = $this->actingAs($this->owner)->getJson(($this->url)('index'))->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();
    $data = $json->json();
    $responses = $data['requests'][0]['responses'];

    expect($data['threadFingerprint'])->toBe(str_repeat('a', 64))
        ->and($data['isTurnRunning'])->toBeFalse()
        ->and($data['port'])->toBe(3000)
        ->and($data['dataNotice'])->toBeNull()
        ->and($data['keys'])->toBe([['label' => 'Main', 'placement' => 'query', 'name' => 'api_key'], ['label' => 'Lists', 'placement' => 'bearer', 'name' => null]])
        ->and($data['requests'])->toHaveCount(1)
        ->and($data['requests'][0]['method'])->toBe('GET')
        ->and($responses)->toHaveCount(2)
        ->and($responses[1]['id'])->toBe($answered->public_id)
        ->and($responses[1]['method'])->toBe('POST')
        ->and($responses[1]['hasBody'])->toBeTrue()
        ->and($responses[1]['sentByUser'])->toBe(['id' => $this->owner->id, 'name' => $this->owner->name])
        ->and($responses[1]['codeFingerprint'])->toBe(str_repeat('b', 64))
        ->and($responses[0]['codeFingerprint'])->toBeNull()
        ->and($responses[0]['error'])->toBe('No answer after 5 minutes.')
        ->and($json->getContent())->not->toContain('marker')
        ->and($json->getContent())->not->toContain('make-secret-key')
        ->and($json->getContent())->not->toContain('"command"')
        ->and($json->getContent())->not->toContain($base->public_id)
        ->and(preg_match('/[`"](body|headers|parameters|response_headers)[`"]/', $queries->implode("\n")))->toBe(0)
        ->and(preg_match('/[`"]response_body[`"](?! IS NOT NULL)/', $queries->implode("\n")))->toBe(0)
        ->and($queries->filter(fn (string $query): bool => str_contains($query, 'thread_api_responses'))->implode("\n"))->not->toContain('*');

    $this->getJson(($this->url)('show', $answered->request, ['response' => $base->public_id]))->assertNotFound();
});

it('gives the exact request of the newest send, or of the one that is asked for', function (): void {
    $older = apiRow($this->thread, ApiResponseState::Answered, ['method' => 'POST', 'path' => '/old', 'body' => 'old body', 'parameters' => [['name' => 'p', 'value' => 'v', 'isOn' => true]], 'headers' => [['name' => 'X-A', 'value' => 'a', 'isOn' => false]], 'key_label' => 'Main']);
    $newer = apiRow($this->thread, ApiResponseState::Answered, ['path' => '/new', 'body' => 'new body']);
    $sibling = ThreadApiResponse::factory()->create(['thread_api_request_id' => ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id])->id]);
    $request = $older->request;

    $this->actingAs($this->owner)->getJson(($this->url)('show', $request))->assertOk()->assertJsonPath('response.id', $newer->public_id)->assertJsonPath('response.body', 'new body');
    $this->getJson(($this->url)('show', $request, ['response' => $older->public_id]))->assertOk()->assertExactJson([
        'id' => $request->public_id,
        'response' => ['id' => $older->public_id, 'method' => 'POST', 'path' => '/old', 'body' => 'old body', 'parameters' => [['name' => 'p', 'value' => 'v', 'isOn' => true]], 'headers' => [['name' => 'X-A', 'value' => 'a', 'isOn' => false]], 'keyLabel' => 'Main'],
    ]);
    $this->getJson(($this->url)('show', $request, ['response' => $sibling->public_id]))->assertNotFound();
});

it('leaves out what is not known and tells when a turn runs', function (): void {
    Cache::forget("thread-preview:manifest:{$this->thread->id}");
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);
    Dataset::factory()->create(['repository_id' => Repository::factory()->create(['slug' => $this->thread->repo])->id, 'status' => DatasetStatus::Fetching]);

    $this->actingAs($this->owner)->getJson(($this->url)('index'))->assertOk()->assertExactJson([
        'threadFingerprint' => null,
        'isTurnRunning' => true,
        'keys' => null,
        'port' => null,
        'dataNotice' => 'Dataset is being fetched on this server. Work that needs it stays on your computer.',
        'requests' => [],
    ]);
});

it('names the keys and the port of the app that is asked for, and sends to the default app when none is named', function (): void {
    $thread = apiThread(['apps' => [
        ['name' => 'web', 'default' => true, 'port' => 3000, 'api' => ['test_keys' => [['label' => 'Web', 'command' => 'x', 'in' => 'header', 'name' => 'X-Key']]]],
        ['name' => 'api', 'port' => 4000, 'api' => ['test_keys' => [['label' => 'Service', 'command' => 'y', 'in' => 'query', 'name' => 'k']]]],
    ], 'api' => null]);
    wakerAnswers(PreviewWakeOutcome::waking());

    $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $thread))->assertJsonPath('keys.0.label', 'Web')->assertJsonPath('port', 3000);
    $this->getJson(route('threads.api-requests.index', [$thread, 'app' => 'api']))->assertJsonPath('keys.0.label', 'Service')->assertJsonPath('port', 4000);

    $id = $this->postJson(route('threads.api-requests.store', $thread), array_diff_key(($this->payload)(['keyLabel' => null]), ['app' => true]))->assertCreated()->json('requestId');

    expect(ThreadApiRequest::query()->where('public_id', $id)->value('app'))->toBe('web');
});

it('lists and reads the endpoints without waking a sandbox', function (): void {
    $this->mock(ThreadPreviewWaker::class)->shouldNotReceive('requestWake');
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Stopped])->save();
    $sandbox = app(SandboxManager::class);
    $before = count($sandbox->calls);

    $this->actingAs($this->owner)->getJson(($this->url)('index'))->assertOk();
    $this->getJson(($this->url)('endpoints'))->assertOk()->assertExactJson(['state' => 'asleep', 'file' => null, 'error' => null, 'isCut' => false, 'endpoints' => []]);

    expect($sandbox->calls)->toHaveCount($before)->and($this->thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('answers the endpoints of the file in the sandbox', function (): void {
    queueSandboxOutput("openapi.yml\n40\npaths:\n  /ping:\n    get:\n      summary: Ping\n");

    $data = $this->actingAs($this->owner)->getJson(($this->url)('endpoints'))->assertOk()->json();

    expect($data['state'])->toBe('ready')->and($data['file'])->toBe('openapi.yml')->and($data['endpoints'][0])->toMatchArray(['method' => 'GET', 'path' => '/ping', 'summary' => 'Ping', 'isChanged' => false, 'isUploadOnly' => false]);
});

it('sends a request once for one client key and answers 201 with the response row', function (): void {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $payload = ($this->payload)(['requestId' => '']);

    $json = $this->actingAs($this->owner)->postJson(($this->url)('store'), $payload)->assertCreated()->json();
    $this->postJson(($this->url)('store'), $payload)->assertCreated()->assertJsonPath('id', $json['id']);

    $response = ThreadApiResponse::query()->sole();

    expect($json['id'])->toBe($response->public_id)
        ->and($json['requestId'])->toBe($response->request->public_id)
        ->and($json['state'])->toBe('queued')
        ->and($json['method'])->toBe('GET')
        ->and($json['path'])->toBe('/v2/widgets')
        ->and($json['keyLabel'])->toBe('Main')
        ->and($json['sentBy'])->toBe('person')
        ->and($json['sentByUser']['id'])->toBe($this->owner->id)
        ->and($response->request->name)->toBe('/v2/widgets, limit 5')
        ->and($response->request->created_by_user_id)->toBe($this->owner->id);
    Queue::assertPushed(SendApiRequestJob::class, 1);
});

it('lets a teammate on a team thread send, on a copy when the request changed, also for a public repository', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    Repository::factory()->create(['slug' => $this->thread->repo, 'github_visibility' => GitHubVisibility::Public]);
    $this->thread->forceFill(['visibility' => 'team'])->save();
    $first = $this->actingAs($this->owner)->postJson(($this->url)('store'), ($this->payload)())->assertCreated()->json();

    $this->actingAs(User::factory()->create());
    $this->getJson(($this->url)('index'))->assertOk()->assertJsonCount(1, 'requests');
    $copy = $this->postJson(($this->url)('store'), ($this->payload)(['requestId' => $first['requestId'], 'path' => '/v2/changed']))->assertCreated()->json();

    expect($copy['requestId'])->not->toBe($first['requestId'])
        ->and(ThreadApiRequest::query()->where('public_id', $copy['requestId'])->sole()->source->public_id)->toBe($first['requestId']);
});

it('refuses a send with the reason under the field it concerns', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $this->actingAs($this->owner);
    $send = fn (array $data) => $this->postJson(($this->url)('store'), ($this->payload)($data))->assertUnprocessable();

    $send(['path' => 'http://evil.example/x'])->assertJsonPath('errors.request.0', 'The path must start with one / and cannot hold a host or a scheme.');
    $send(['clientKey' => 'twice'])->assertJsonValidationErrors('clientKey');
    $send(['method' => null])->assertJsonValidationErrors('method');
    $send(['app' => 'nope'])->assertJsonPath('errors.app.0', 'This app is not in the preview settings of this branch.');

    $this->thread->forceFill(['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'merged'])->save();
    $send([])->assertJsonPath('errors.request.0', 'This thread is closed. You can read the responses, but not send.');

    expect(ThreadApiResponse::count())->toBe(0);
});

it('takes the own app of a request also when the preview settings no longer name it', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $row = apiRow($this->thread, ApiResponseState::Answered, [], ['app' => 'gone', 'created_by_user_id' => $this->owner->id]);

    $this->actingAs($this->owner)->postJson(($this->url)('store'), ($this->payload)(['app' => 'gone', 'requestId' => $row->request->public_id]))->assertCreated();
    $this->postJson(($this->url)('store'), ($this->payload)(['app' => 'nope', 'requestId' => $row->request->public_id]))->assertJsonValidationErrors('app');

    expect(ThreadApiRequest::count())->toBe(1);
});

it('stores the request as typed: edge spaces, line breaks and an empty header value', function (): void {
    wakerAnswers(PreviewWakeOutcome::waking());
    $body = "  {\n  \"a\": 1\n}\n\n  ";
    $headers = [['name' => 'X-Empty', 'value' => '', 'isOn' => true], ['name' => 'X-Spaced', 'value' => '  a b  ', 'isOn' => true]];
    $parameters = [['name' => 'q', 'value' => " line\nbreak ", 'isOn' => true], ['name' => 'blank', 'value' => '', 'isOn' => true]];

    $this->actingAs($this->owner)->postJson(($this->url)('store'), ($this->payload)(['method' => 'POST', 'body' => $body, 'headers' => $headers, 'parameters' => $parameters, 'keyLabel' => null]))->assertCreated();

    $row = ThreadApiResponse::query()->sole();
    expect($row->body)->toBe($body)->and($row->headers)->toBe($headers)->and($row->parameters)->toBe($parameters);
});

it('renames and deletes a request with its responses', function (): void {
    $request = apiRow($this->thread, ApiResponseState::Answered)->request;
    $update = ($this->url)('update', $request);

    $this->actingAs($this->owner)->patchJson($update, ['name' => '  Widgets list  '])->assertOk()->assertExactJson(['id' => $request->public_id, 'name' => 'Widgets list']);
    $this->patchJson($update, ['name' => ''])->assertJsonValidationErrors('name');
    $this->patchJson($update, ['name' => str_repeat('a', 201)])->assertJsonValidationErrors('name');
    expect($request->fresh()->name)->toBe('Widgets list');

    $this->deleteJson(($this->url)('destroy', $request))->assertNoContent();

    expect(ThreadApiRequest::count())->toBe(0)->and(ThreadApiResponse::count())->toBe(0);
});

it('answers one response with its body and headers', function (): void {
    $row = apiRow($this->thread, ApiResponseState::Answered, ['response_body' => '{"ok":true}', 'body_bytes' => 11, 'response_headers' => '[{"name":"Content-Type","value":"application\/json"},{"name":"X-One","value":"1"}]']);
    $bare = apiRow($this->thread, ApiResponseState::Failed, ['response_body' => null, 'response_headers' => null]);

    $this->actingAs($this->owner)->getJson(($this->url)('responses.show', $row))->assertOk()->assertExactJson([
        'id' => $row->public_id,
        'body' => '{"ok":true}',
        'headers' => [['name' => 'Content-Type', 'value' => 'application/json'], ['name' => 'X-One', 'value' => '1']],
        'contentType' => 'application/json',
        'bodyBytes' => 11,
        'cutBytes' => 0,
        'isBodyCut' => false,
    ]);
    $this->getJson(($this->url)('responses.show', $bare))->assertOk()->assertJsonPath('body', null)->assertJsonPath('headers', []);
});

it('cancels a response that has not finished and leaves a finished one alone', function (): void {
    $queued = apiRow($this->thread, ApiResponseState::Queued);
    $done = apiRow($this->thread, ApiResponseState::Answered);

    $this->actingAs($this->owner)->postJson(($this->url)('responses.cancel', $queued))->assertOk()->assertJsonPath('state', 'canceled')->assertJsonPath('error', 'Canceled.');
    $this->postJson(($this->url)('responses.cancel', $done))->assertOk()->assertJsonPath('state', 'answered');

    expect($queued->fresh()->state)->toBe(ApiResponseState::Canceled);
});

it('names the requests of a list that are not in the thread any more', function (): void {
    $kept = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id]);
    $hidden = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'is_kept' => false]);
    $other = ThreadApiRequest::factory()->byYak()->create(['thread_id' => Thread::factory()->create()->id]);

    $this->actingAs($this->owner)->getJson(($this->url)('missing', ['ids' => [$kept->public_id, $hidden->public_id, $other->public_id, 'gone']]))
        ->assertOk()
        ->assertExactJson(['missing' => [$hidden->public_id, $other->public_id, 'gone']]);
});

it('deletes the stored keys and answers neither a key nor a command', function (): void {
    $sandbox = app(SandboxManager::class);
    $before = count($sandbox->calls);

    $this->actingAs($this->owner)->postJson(($this->url)('keys.reset'))->assertOk()->assertExactJson(['ok' => true]);

    expect($sandbox->calls)->toHaveCount($before + 1)
        ->and(implode(' ', $sandbox->calls[$before]['arguments']['command']))->toContain('rm -rf');
});

it('does not show output of a failed key reset', function (): void {
    app(SandboxManager::class)->queueExecResult(Process::result(errorOutput: 'sk-live-secret-value', exitCode: 1));

    $response = $this->actingAs($this->owner)->postJson(($this->url)('keys.reset'))
        ->assertUnprocessable()
        ->assertJsonPath('errors.request.0', 'Yak could not delete the stored keys. Try again.');

    expect($response->getContent())->not->toContain('sk-live-secret-value');
});

it('does not wake or reach a sandbox to make new keys', function (Closure $away): void {
    $away($this->thread);
    $sandbox = app(SandboxManager::class);
    $before = count($sandbox->calls);
    $state = $this->thread->fresh()->sandbox_state;

    $this->actingAs($this->owner)->postJson(($this->url)('keys.reset'))
        ->assertUnprocessable()
        ->assertJsonPath('errors.request.0', 'The sandbox is asleep. Send a request to wake it, then make new keys.');

    expect($sandbox->calls)->toHaveCount($before)->and($this->thread->fresh()->sandbox_state)->toBe($state);
})->with([
    'paused' => [fn (Thread $thread) => $thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused])->save()],
    'on a computer' => [fn (Thread $thread) => $thread->forceFill(['owner_side' => 'device'])->save()],
]);
