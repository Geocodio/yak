<?php

use App\DataTransferObjects\PreviewWakeOutcome;
use App\Enums\ApiResponseState;
use App\Enums\DatasetStatus;
use App\Enums\GitHubVisibility;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Jobs\Threads\SendApiRequestJob;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

const KEY_COMMAND = 'docker compose exec -T app php artisan app:make-secret-key';

beforeEach(function (): void {
    Queue::fake();
    $this->bodyMarker = 'body-' . Str::uuid();
    $this->owner = User::factory()->create();
    $this->stranger = User::factory()->create();
    $this->thread = apiThread(['api' => ['test_keys' => [['label' => 'Main', 'command' => KEY_COMMAND, 'in' => 'query', 'name' => 'api_key'], ['label' => 'Lists', 'command' => KEY_COMMAND . ' --lists', 'in' => 'bearer']]]]);
    $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $this->owner->id, 'created_by_user_id' => $this->owner->id])->save();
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

it('hides every route of a private thread from a stranger', function () {
    $row = apiRow($this->thread, ApiResponseState::Answered);
    $request = $row->request;
    $routes = [
        ['get', route('threads.api-requests.index', $this->thread)],
        ['post', route('threads.api-requests.store', $this->thread), ($this->payload)()],
        ['get', route('threads.api-requests.endpoints', $this->thread)],
        ['get', route('threads.api-requests.show', [$this->thread, $request])],
        ['post', route('threads.api-requests.keys.reset', $this->thread)],
        ['patch', route('threads.api-requests.update', [$this->thread, $request]), ['name' => 'x']],
        ['delete', route('threads.api-requests.destroy', [$this->thread, $request])],
        ['get', route('threads.api-requests.responses.show', [$this->thread, $row])],
        ['post', route('threads.api-requests.responses.cancel', [$this->thread, $row])],
    ];

    foreach ($routes as $route) {
        [$method, $url, $data] = array_pad($route, 3, []);
        $this->actingAs($this->stranger)->json($method, $url, $data)->assertNotFound();
    }

    $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $this->thread))->assertOk();
    expect(ThreadApiRequest::count())->toBe(1);
});

it('gives 404 for a response or a request of another thread', function () {
    $other = apiThread();
    $foreign = apiRow($other, ApiResponseState::Answered);

    $this->actingAs($this->owner)->getJson(route('threads.api-requests.responses.show', [$this->thread, $foreign]))->assertNotFound();
    $this->actingAs($this->owner)->postJson(route('threads.api-requests.responses.cancel', [$this->thread, $foreign]))->assertNotFound();
    $this->actingAs($this->owner)->patchJson(route('threads.api-requests.update', [$this->thread, $foreign->request]), ['name' => 'x'])->assertNotFound();
    $this->actingAs($this->owner)->deleteJson(route('threads.api-requests.destroy', [$this->thread, $foreign->request]))->assertNotFound();

    expect(ThreadApiRequest::count())->toBe(1);
});

it('lists requests and responses without a response body and never a key or its command', function () {
    $answered = apiRow($this->thread, ApiResponseState::Answered, ['response_body' => '{"marker":"' . $this->bodyMarker . '"}', 'key_label' => 'Main', 'sent_by_user_id' => $this->owner->id, 'code_fingerprint' => str_repeat('b', 64)]);
    apiRow($this->thread, ApiResponseState::Failed, ['code_fingerprint' => null, 'error' => 'No answer after 5 minutes.']);
    $this->thread->forceFill(['code_fingerprint' => str_repeat('a', 64)])->save();

    $json = $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $this->thread))->assertOk();
    $data = $json->json();
    $responses = $data['requests'][0]['responses'];

    expect($data['threadFingerprint'])->toBe(str_repeat('a', 64))
        ->and($data['isTurnRunning'])->toBeFalse()
        ->and($data['port'])->toBe(3000)
        ->and($data['dataNotice'])->toBeNull()
        ->and($data['keys'])->toBe([['label' => 'Main', 'placement' => 'query', 'name' => 'api_key'], ['label' => 'Lists', 'placement' => 'bearer', 'name' => null]])
        ->and($responses)->toHaveCount(2)
        ->and($responses[1]['id'])->toBe($answered->public_id)
        ->and($responses[1]['hasBody'])->toBeTrue()
        ->and($responses[1]['sentByUser'])->toBe(['id' => $this->owner->id, 'name' => $this->owner->name])
        ->and($responses[1]['codeFingerprint'])->toBe(str_repeat('b', 64))
        ->and($responses[0]['codeFingerprint'])->toBeNull()
        ->and($responses[0]['error'])->toBe('No answer after 5 minutes.')
        ->and($responses[1])->not->toHaveKey('response_body')
        ->and($json->getContent())->not->toContain($this->bodyMarker)->not->toContain(KEY_COMMAND)->not->toContain('make-secret-key')->not->toContain('"command"');
});

it('lists no exact request: not the body, the parameters or the headers of a response', function () {
    $bigBody = str_repeat('x', 1048576);
    $row = apiRow($this->thread, ApiResponseState::Answered, ['method' => 'POST', 'body' => $bigBody, 'parameters' => [['name' => 'p', 'value' => 'v', 'isOn' => true]], 'headers' => [['name' => 'X-A', 'value' => 'a', 'isOn' => true]], 'response_body' => $bigBody, 'response_headers' => '[{"name":"X-Out","value":"1"}]']);
    DB::enableQueryLog();

    $json = $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $this->thread))->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    $item = $json->json('requests.0.responses.0');

    expect(strlen($json->getContent()))->toBeLessThan(10000)
        ->and($item)->not->toHaveKeys(['parameters', 'headers', 'body', 'response_body', 'response_headers'])
        ->and($item['hasBody'])->toBeTrue()
        ->and($json->json('requests.0.method'))->toBe('POST')
        ->and($json->json('requests.0.path'))->toBe('/api/widgets')
        ->and(preg_match('/[`"](body|headers|parameters|response_headers)[`"]/', $queries))->toBe(0)
        ->and(preg_match('/[`"]response_body[`"](?! IS NOT NULL)/', $queries))->toBe(0)
        ->and(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'thread_api_responses'))->implode("\n"))->not->toContain('*');

    $this->actingAs($this->owner)->getJson(route('threads.api-requests.show', [$this->thread, $row->request]))->assertOk()->assertJson([
        'id' => $row->request->public_id,
        'response' => ['id' => $row->public_id, 'method' => 'POST', 'path' => '/api/widgets', 'body' => $bigBody, 'parameters' => [['name' => 'p', 'value' => 'v', 'isOn' => true]], 'headers' => [['name' => 'X-A', 'value' => 'a', 'isOn' => true]], 'keyLabel' => null],
    ]);
});

it('gives the newest send of a request, or the one that is asked for', function () {
    $older = apiRow($this->thread, ApiResponseState::Answered, ['path' => '/old', 'body' => 'old body']);
    $newer = apiRow($this->thread, ApiResponseState::Answered, ['path' => '/new', 'body' => 'new body']);
    $other = apiRow(apiThread(), ApiResponseState::Answered);
    $request = $older->request;

    $this->actingAs($this->owner)->getJson(route('threads.api-requests.show', [$this->thread, $request]))->assertOk()->assertJsonPath('response.id', $newer->public_id)->assertJsonPath('response.body', 'new body');
    $this->actingAs($this->owner)->getJson(route('threads.api-requests.show', [$this->thread, $request, 'response' => $older->public_id]))->assertOk()->assertJsonPath('response.path', '/old')->assertJsonPath('response.body', 'old body');
    $this->actingAs($this->owner)->getJson(route('threads.api-requests.show', [$this->thread, $request, 'response' => $other->public_id]))->assertNotFound();
});

it('leaves the fingerprint of a thread without one null and tells when a turn runs', function () {
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);

    $data = $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $this->thread))->json();

    expect($data['threadFingerprint'])->toBeNull()->and($data['isTurnRunning'])->toBeTrue()->and($data['requests'])->toBe([]);
});

it('gives no keys and no port while the preview settings are not cached', function () {
    Cache::forget("thread-preview:manifest:{$this->thread->id}");

    $data = $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $this->thread))->assertOk()->json();

    expect($data['keys'])->toBeNull()->and($data['port'])->toBeNull();
});

it('names the keys and the port of the app that is asked for', function () {
    $thread = apiThread(['apps' => [
        ['name' => 'web', 'default' => true, 'port' => 3000, 'api' => ['test_keys' => [['label' => 'Web', 'command' => 'x', 'in' => 'header', 'name' => 'X-Key']]]],
        ['name' => 'api', 'port' => 4000, 'api' => ['test_keys' => [['label' => 'Service', 'command' => 'y', 'in' => 'query', 'name' => 'k']]]],
    ], 'api' => null]);
    $thread->forceFill(['owner_user_id' => $this->owner->id])->save();

    $default = $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $thread))->json();
    $api = $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', [$thread, 'app' => 'api']))->json();

    expect($default['keys'][0]['label'])->toBe('Web')->and($default['port'])->toBe(3000)
        ->and($api['keys'][0]['label'])->toBe('Service')->and($api['port'])->toBe(4000);
});

it('gives the notice of a dataset that is not ready', function () {
    $repository = Repository::factory()->create(['slug' => $this->thread->repo]);
    Dataset::factory()->create(['repository_id' => $repository->id, 'status' => DatasetStatus::Fetching]);

    $data = $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $this->thread))->json();

    expect($data['dataNotice'])->toBe('Dataset is being fetched on this server. Work that needs it stays on your computer.');
});

it('never wakes a sandbox when it lists or reads the endpoints', function () {
    $this->mock(ThreadPreviewWaker::class)->shouldNotReceive('requestWake');
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Stopped])->save();
    $this->thread->refresh();
    $sandbox = app(SandboxManager::class);
    $before = count($sandbox->calls);
    apiRow($this->thread, ApiResponseState::Answered);

    $this->actingAs($this->owner)->getJson(route('threads.api-requests.index', $this->thread))->assertOk()->assertJsonCount(1, 'requests');
    $this->actingAs($this->owner)->getJson(route('threads.api-requests.endpoints', $this->thread))->assertOk()->assertExactJson(['state' => 'asleep', 'file' => null, 'error' => null, 'isCut' => false, 'endpoints' => []]);

    expect(count($sandbox->calls))->toBe($before)->and($this->thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Stopped);
});

it('answers the endpoints of the file in the sandbox', function () {
    $sandbox = app(SandboxManager::class);
    $sandbox->queueExecResult(Process::result(output: "openapi.yml\n40\npaths:\n  /ping:\n    get:\n      summary: Ping\n"));

    $data = $this->actingAs($this->owner)->getJson(route('threads.api-requests.endpoints', $this->thread))->assertOk()->json();

    expect($data['state'])->toBe('ready')->and($data['file'])->toBe('openapi.yml')->and($data['endpoints'][0])->toMatchArray(['method' => 'GET', 'path' => '/ping', 'summary' => 'Ping', 'isChanged' => false, 'isUploadOnly' => false]);
});

it('sends a request, queues one job and answers 201 with the response row', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));

    $json = $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)())->assertCreated()->json();

    $response = ThreadApiResponse::query()->firstOrFail();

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

it('gives the same response for the same client key sent twice', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    $payload = ($this->payload)();

    $first = $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), $payload)->assertCreated()->json('id');
    $second = $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), $payload)->assertCreated()->json('id');

    expect($second)->toBe($first)->and(ThreadApiResponse::count())->toBe(1)->and(ThreadApiRequest::count())->toBe(1);
    Queue::assertPushed(SendApiRequestJob::class, 1);
});

it('adds a response to the own request and copies the request of another sender when it changed', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $first = $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)())->json();

    $again = $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['requestId' => $first['requestId'], 'path' => '/v2/other']))->assertCreated()->json();

    expect($again['requestId'])->toBe($first['requestId'])->and(ThreadApiRequest::count())->toBe(1);

    $this->thread->forceFill(['visibility' => 'team'])->save();
    $copy = $this->actingAs($this->stranger)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['requestId' => $first['requestId'], 'path' => '/v2/changed']))->assertCreated()->json();

    expect($copy['requestId'])->not->toBe($first['requestId'])
        ->and(ThreadApiRequest::count())->toBe(2)
        ->and(ThreadApiRequest::query()->where('public_id', $copy['requestId'])->first()->source->public_id)->toBe($first['requestId']);
});

it('answers a refused request with the sentence under request', function (array $change, string $sentence) {
    wakerAnswers(PreviewWakeOutcome::waking());

    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)($change))
        ->assertUnprocessable()
        ->assertJsonPath('errors.request.0', $sentence);

    expect(ThreadApiResponse::count())->toBe(0);
})->with([
    'a host in the path' => [['path' => 'http://evil.example/x'], 'The path must start with one / and cannot hold a host or a scheme.'],
    'a method that is not offered' => [['method' => 'TRACE'], 'The method must be GET, POST, PUT, PATCH or DELETE.'],
    'too many parameters' => [['parameters' => array_fill(0, 51, ['name' => 'a', 'value' => 'b', 'isOn' => true])], 'Use at most 50 parameters.'],
    'too many headers' => [['headers' => array_fill(0, 51, ['name' => 'X-A', 'value' => 'b', 'isOn' => true])], 'Use at most 50 headers.'],
    'a body over 1 MB' => [['method' => 'POST', 'body' => str_repeat('a', 1048577)], 'The body can be at most 1 MB.'],
    'an empty path parameter' => [['path' => '/v2/widgets/{id}', 'parameters' => []], 'Fill in id.'],
]);

it('refuses a send to a closed thread with the sentence of the design', function () {
    $this->thread->forceFill(['status' => 'closed', 'closed_at' => now(), 'close_reason' => 'merged'])->save();

    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)())
        ->assertUnprocessable()
        ->assertJsonPath('errors.request.0', 'This thread is closed. You can read the responses, but not send.');
});

it('refuses a send that is not a request of this thread or has no client key', function () {
    $foreign = apiRow(apiThread(), ApiResponseState::Answered)->request;

    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['requestId' => $foreign->public_id]))
        ->assertUnprocessable()
        ->assertJsonPath('errors.requestId.0', 'This request was deleted. Send it as a new request.');
    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['clientKey' => 'twice']))->assertJsonValidationErrors('clientKey');
    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), [...($this->payload)(), 'method' => null])->assertJsonValidationErrors('method');
});

it('renames and deletes a request with its responses', function () {
    $row = apiRow($this->thread, ApiResponseState::Answered);
    $request = $row->request;

    $this->actingAs($this->owner)->patchJson(route('threads.api-requests.update', [$this->thread, $request]), ['name' => '  Widgets list  '])->assertOk()->assertJson(['id' => $request->public_id, 'name' => 'Widgets list']);
    $this->actingAs($this->owner)->patchJson(route('threads.api-requests.update', [$this->thread, $request]), ['name' => ''])->assertJsonValidationErrors('name');
    $this->actingAs($this->owner)->patchJson(route('threads.api-requests.update', [$this->thread, $request]), ['name' => str_repeat('a', 201)])->assertJsonValidationErrors('name');

    expect($request->fresh()->name)->toBe('Widgets list');

    $this->actingAs($this->owner)->deleteJson(route('threads.api-requests.destroy', [$this->thread, $request]))->assertNoContent();

    expect(ThreadApiRequest::count())->toBe(0)->and(ThreadApiResponse::count())->toBe(0);
});

it('answers one response with its body and headers', function () {
    $row = apiRow($this->thread, ApiResponseState::Answered, ['response_body' => '{"ok":true}', 'body_bytes' => 11, 'response_headers' => '[{"name":"Content-Type","value":"application\/json"},{"name":"X-One","value":"1"}]']);
    $bare = apiRow($this->thread, ApiResponseState::Failed, ['response_body' => null, 'response_headers' => null]);

    $this->actingAs($this->owner)->getJson(route('threads.api-requests.responses.show', [$this->thread, $row]))->assertOk()->assertExactJson([
        'id' => $row->public_id,
        'body' => '{"ok":true}',
        'headers' => [['name' => 'Content-Type', 'value' => 'application/json'], ['name' => 'X-One', 'value' => '1']],
        'contentType' => 'application/json',
        'bodyBytes' => 11,
        'cutBytes' => 0,
        'isBodyCut' => false,
    ]);
    $this->actingAs($this->owner)->getJson(route('threads.api-requests.responses.show', [$this->thread, $bare]))->assertOk()->assertJsonPath('body', null)->assertJsonPath('headers', []);
});

it('cancels a response that has not finished and leaves a finished one alone', function () {
    $queued = apiRow($this->thread, ApiResponseState::Queued);
    $done = apiRow($this->thread, ApiResponseState::Answered);

    $this->actingAs($this->owner)->postJson(route('threads.api-requests.responses.cancel', [$this->thread, $queued]))->assertOk()->assertJsonPath('state', 'canceled')->assertJsonPath('error', 'Canceled.');
    $this->actingAs($this->owner)->postJson(route('threads.api-requests.responses.cancel', [$this->thread, $done]))->assertOk()->assertJsonPath('state', 'answered');

    expect($queued->fresh()->state)->toBe(ApiResponseState::Canceled);
});

it('deletes the stored keys and answers neither a key nor a command', function () {
    $sandbox = app(SandboxManager::class);
    $before = count($sandbox->calls);

    $response = $this->actingAs($this->owner)->postJson(route('threads.api-requests.keys.reset', $this->thread))->assertOk()->assertExactJson(['ok' => true]);

    expect(count($sandbox->calls))->toBe($before + 1)
        ->and(implode(' ', $sandbox->calls[$before]['arguments']['command']))->toContain('rm -rf')
        ->and($response->getContent())->not->toContain('make-secret-key');
});

it('does not show output of a failed key reset', function () {
    app(SandboxManager::class)->queueExecResult(Process::result(errorOutput: 'sk-live-secret-value', exitCode: 1));

    $response = $this->actingAs($this->owner)->postJson(route('threads.api-requests.keys.reset', $this->thread))
        ->assertUnprocessable()
        ->assertJsonPath('errors.request.0', 'Yak could not delete the stored keys. Try again.');

    expect($response->getContent())->not->toContain('sk-live-secret-value');
});

it('does not wake a sandbox to make new keys', function () {
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused])->save();
    $sandbox = app(SandboxManager::class);
    $before = count($sandbox->calls);

    $this->actingAs($this->owner)->postJson(route('threads.api-requests.keys.reset', $this->thread))
        ->assertUnprocessable()
        ->assertJsonPath('errors.request.0', 'The sandbox is asleep. Send a request to wake it, then make new keys.');

    expect(count($sandbox->calls))->toBe($before)->and($this->thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

it('shows the same list to everyone who can see a team thread', function () {
    $this->thread->forceFill(['visibility' => 'team'])->save();
    apiRow($this->thread, ApiResponseState::Answered);

    $this->actingAs($this->stranger)->getJson(route('threads.api-requests.index', $this->thread))->assertOk()->assertJsonCount(1, 'requests');
});

it('stores the request as typed: edge spaces, line breaks and an empty header value', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $body = "  {\n  \"a\": 1\n}\n\n  ";

    $json = $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)([
        'method' => 'POST',
        'body' => $body,
        'headers' => [['name' => 'X-Empty', 'value' => '', 'isOn' => true], ['name' => 'X-Spaced', 'value' => '  a b  ', 'isOn' => true]],
        'parameters' => [['name' => 'q', 'value' => " line\nbreak ", 'isOn' => true], ['name' => 'blank', 'value' => '', 'isOn' => true]],
        'keyLabel' => null,
    ]))->assertCreated()->json();

    $row = ThreadApiResponse::query()->where('public_id', $json['id'])->firstOrFail();

    expect($row->body)->toBe($body)
        ->and($row->headers)->toBe([['name' => 'X-Empty', 'value' => '', 'isOn' => true], ['name' => 'X-Spaced', 'value' => '  a b  ', 'isOn' => true]])
        ->and($row->parameters)->toBe([['name' => 'q', 'value' => " line\nbreak ", 'isOn' => true], ['name' => 'blank', 'value' => '', 'isOn' => true]]);
});

it('refuses an app that is not in the preview settings and takes the own app of a request', function () {
    wakerAnswers(PreviewWakeOutcome::waking());
    $first = $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)())->assertCreated()->json();

    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['app' => 'nope']))
        ->assertUnprocessable()
        ->assertJsonPath('errors.app.0', 'This app is not in the preview settings of this branch.');
    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['app' => 'nope', 'requestId' => $first['requestId']]))->assertUnprocessable();
    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['app' => 'default', 'requestId' => $first['requestId']]))->assertCreated();

    expect(ThreadApiRequest::count())->toBe(1);
});

it('lets a thread of a public repository use the client like any other, under the drive rule', function () {
    wakerAnswers(PreviewWakeOutcome::ready('10.0.0.7', 3000));
    Repository::factory()->create(['slug' => $this->thread->repo, 'github_visibility' => GitHubVisibility::Public]);
    $this->thread->forceFill(['visibility' => 'team'])->save();

    expect(Repository::isPublicByName($this->thread->repo))->toBeTrue();

    $this->actingAs($this->stranger)->getJson(route('threads.api-requests.index', $this->thread))->assertOk();
    $this->actingAs($this->stranger)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)())->assertCreated();

    $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $this->owner->id])->save();

    $this->actingAs($this->stranger)->getJson(route('threads.api-requests.index', $this->thread))->assertNotFound();
    $this->actingAs($this->stranger)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)())->assertNotFound();
    expect(ThreadApiResponse::count())->toBe(1);
});

it('treats an empty request id as none', function () {
    wakerAnswers(PreviewWakeOutcome::waking());

    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['requestId' => '']))->assertCreated();

    expect(ThreadApiRequest::count())->toBe(1);
});

it('stores the name of the default app when a send names no app', function () {
    $thread = apiThread(['apps' => [
        ['name' => 'web', 'default' => true, 'port' => 3000],
        ['name' => 'api', 'port' => 4000],
    ], 'api' => null]);
    $thread->forceFill(['owner_user_id' => $this->owner->id])->save();
    $payload = array_diff_key(($this->payload)(['keyLabel' => null]), ['app' => true]);

    $id = $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $thread), $payload)->assertCreated()->json('requestId');

    expect(ThreadApiRequest::query()->where('public_id', $id)->value('app'))->toBe('web');
});

it('names the requests of a list that are not in the thread any more', function (): void {
    $kept = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id]);
    $hidden = ThreadApiRequest::factory()->byYak()->create(['thread_id' => $this->thread->id, 'is_kept' => false]);
    $other = ThreadApiRequest::factory()->byYak()->create();

    $answer = $this->actingAs($this->owner)->getJson(route('threads.api-requests.missing', ['thread' => $this->thread->public_id, 'ids' => [$kept->public_id, $hidden->public_id, $other->public_id, 'gone']]));

    expect($answer->assertOk()->json('missing'))->toBe([$hidden->public_id, $other->public_id, 'gone']);
    $this->actingAs($this->stranger)->getJson(route('threads.api-requests.missing', ['thread' => $this->thread->public_id, 'ids' => ['gone']]))->assertNotFound();
});

it('treats the responses and the id of a hidden request as not there', function (): void {
    $hidden = apiRow($this->thread, ApiResponseState::Answered, [], ['is_kept' => false, 'created_by' => 'yak']);

    $this->actingAs($this->owner)->getJson(route('threads.api-requests.responses.show', [$this->thread, $hidden]))->assertNotFound();
    $this->actingAs($this->owner)->postJson(route('threads.api-requests.store', $this->thread), ($this->payload)(['requestId' => $hidden->request->public_id]))
        ->assertUnprocessable()->assertJsonValidationErrors('requestId');
});
