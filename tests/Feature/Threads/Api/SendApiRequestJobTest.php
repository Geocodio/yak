<?php

use App\DataTransferObjects\ApiCallResult;
use App\DataTransferObjects\PreviewWakeOutcome;
use App\Enums\ApiResponseState;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ApiRequestNotSent;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\TestKeyUnavailable;
use App\Http\Resources\ThreadApiRequestsData;
use App\Jobs\Threads\SendApiRequestJob;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequestCards;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\CodeFingerprint;
use App\Services\Threads\Api\SandboxCurl;
use App\Services\Threads\Api\TimeLimit;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use App\Services\Threads\ThreadEventPublisher;
use App\Support\PreviewHost;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';
require_once __DIR__ . '/../../../Support/ApiRequestHelpers.php';

const TEST_KEY = 'sk-test-key-123456';

beforeEach(function (): void {
    Queue::fake();
    $this->thread = apiThread();
    $this->keys = $this->mock(ApiTestKey::class);
    $this->keys->shouldReceive('value')->andReturn(TEST_KEY)->byDefault();
    $this->keys->shouldReceive('allStored')->andReturn([TEST_KEY])->byDefault();
    $this->fingerprint = $this->mock(CodeFingerprint::class);
    $this->fingerprint->shouldReceive('take')->andReturn('tree-abc')->byDefault();
    $this->curl = $this->mock(SandboxCurl::class);
    $this->run = fn (ThreadApiResponse $response) => (new SendApiRequestJob($response->id))->handle(app(ApiRequests::class));
    $this->keyTakes = fn (int $seconds) => $this->keys->shouldReceive('value')->andReturnUsing(function () use ($seconds) {
        $this->travel($seconds)->seconds();

        return TEST_KEY;
    });
});

it('sends once, stores the answer, records preview activity and starts the next queued row', function () {
    // Ten older responses: the send makes one too many, and the oldest goes.
    $request = ThreadApiRequest::factory()->create(['thread_id' => $this->thread->id]);
    ThreadApiResponse::factory()->count(10)->create(['thread_api_request_id' => $request->id]);
    $response = apiRow($this->thread, ApiResponseState::Queued, ['path' => '/v2/widgets', 'key_label' => 'Main']);
    $next = apiRow($this->thread, ApiResponseState::Queued);
    $captured = null;
    $this->curl->shouldReceive('send')->once()->andReturnUsing(function (...$arguments) use (&$captured) {
        $captured = $arguments;

        return answered(['contentType' => "text/plain; x=\xFF\xFE"]);
    });

    ($this->run)($response);
    ($this->run)($response);

    $fresh = $response->fresh();
    [, $callId, $port, , $keyConfig, $key, $secrets, $seconds, $host] = $captured;

    expect($fresh->state)->toBe(ApiResponseState::Answered)
        ->and($fresh->status)->toBe(200)
        ->and($fresh->response_body)->toBe('{"ok":true}')
        ->and(json_decode($fresh->response_headers, true))->toBe([['name' => 'Content-Type', 'value' => 'application/json']])
        ->and($fresh->content_type)->toBe('text/plain; x=??')
        ->and($fresh->duration_ms)->toBe(12)
        ->and($fresh->code_fingerprint)->toBe('tree-abc')
        ->and($fresh->sent_at)->not->toBeNull()
        ->and($fresh->finished_at)->not->toBeNull()
        ->and($callId)->toBe($response->public_id)
        ->and($port)->toBe(3000)
        ->and($keyConfig->label)->toBe('Main')
        ->and($key)->toBe(TEST_KEY)
        ->and($secrets)->toBe([TEST_KEY])
        ->and($seconds)->toBe(300)
        ->and($host)->toBeNull()
        ->and($this->thread->fresh()->preview_last_request_at)->not->toBeNull()
        ->and($response->request->responses()->count())->toBe(10)
        ->and(json_encode(ThreadApiResponse::all()))->not->toContain(TEST_KEY);
    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $next->id);
});

it('is one try on its own queue with only the response id as payload', function () {
    $job = new SendApiRequestJob(7);

    expect(get_object_vars($job))->toMatchArray(['responseId' => 7, 'tries' => 1, 'timeout' => 340, 'queue' => 'yak-api-requests']);
});

it('gives Claude 100 seconds and sends no key without a label, but still hands over the stored keys', function () {
    $thread = apiThread(['api' => null]);
    $response = apiRow($thread, ApiResponseState::Queued, ['sent_by' => 'yak']);
    $this->curl->shouldReceive('send')->once()->withArgs(fn ($thread, $id, $port, $input, $config, $key, $secrets, $seconds) => $seconds === 100 && $key === null && $config === null && $secrets === [TEST_KEY])->andReturn(answered());
    $this->keys->shouldNotReceive('value');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('gives the host and port of an app declared under apps, and the default app for the stored name default', function () {
    $thread = apiThread(['apps' => [['name' => 'web', 'default' => true, 'port' => 3100], ['name' => 'api', 'port' => 4000]], 'api' => null]);
    $hostname = app(ThreadPreviewHosts::class)->hostnameFor($thread);
    $named = apiRow($thread, ApiResponseState::Queued, [], ['app' => 'api']);
    $older = ThreadApiResponse::factory()->inState(ApiResponseState::Queued)->create([
        'thread_api_request_id' => ThreadApiRequest::factory()->create(['thread_id' => $thread->id, 'app' => 'default'])->id,
    ]);
    $sent = [];
    $this->curl->shouldReceive('send')->twice()->andReturnUsing(function (...$arguments) use (&$sent) {
        $sent[] = [$arguments[2], $arguments[8]];

        return answered();
    });

    ($this->run)($named);
    ($this->run)($older);

    expect($sent)->toBe([[4000, PreviewHost::appHostname($hostname, 'api')], [3100, PreviewHost::appHostname($hostname, null)]]);
});

it('drops the answer of a send that was canceled while it ran', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['method' => 'POST']);
    $this->curl->shouldReceive('cancel')->once()->with(Mockery::any(), $response->public_id);
    $this->curl->shouldReceive('send')->once()->andReturnUsing(function () use ($response) {
        app(ApiRequests::class)->cancel($response);

        return answered();
    });

    ($this->run)($response);

    $fresh = $response->fresh();
    expect($fresh->state)->toBe(ApiResponseState::Canceled)
        ->and($fresh->status)->toBeNull()
        ->and($fresh->response_body)->toBeNull();
});

it('does not call the sandbox when the row was canceled before the send began', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Main']);
    $this->keys->shouldReceive('value')->andReturnUsing(function () use ($response) {
        app(ApiRequests::class)->cancel($response);

        return TEST_KEY;
    });
    $this->curl->shouldReceive('cancel')->once();
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Canceled);
});

it('says in plain words how a send went wrong and keeps what arrived', function (string $error, string $method, string $sentence, ApiResponseState $state, ?string $kind) {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['method' => $method]);
    $this->curl->shouldReceive('send')->once()->andReturn($error === 'incomplete' ? answered(['error' => $error, 'body' => 'par', 'bodyBytes' => 100]) : ApiCallResult::failed($error));

    ($this->run)($response);

    $fresh = $response->fresh();
    expect($fresh->state)->toBe($state)
        ->and($fresh->error)->toBe($sentence)
        ->and($fresh->error_kind)->toBe($kind)
        ->and([$fresh->status, $fresh->response_body])->toBe($error === 'incomplete' ? [200, 'par'] : [null, null]);
})->with([
    'timeout of a GET' => ['timeout', 'GET', 'No answer after 5 minutes.', ApiResponseState::Failed, 'timeout'],
    'timeout of a POST' => ['timeout', 'POST', 'No answer after 5 minutes. The app may still have done the work.', ApiResponseState::Failed, 'timeout'],
    'unreachable' => ['unreachable', 'POST', 'Yak could not reach the app.', ApiResponseState::Failed, null],
    'canceled' => ['canceled', 'GET', 'Canceled.', ApiResponseState::Canceled, null],
    'too large after a DELETE' => ['too_large', 'DELETE', 'The answer was too large to handle. The app may still have done the work.', ApiResponseState::Failed, null],
    'address too long before sending' => ['url_too_large', 'POST', 'The address is too long to send.', ApiResponseState::Failed, null],
    'incomplete' => ['incomplete', 'PUT', 'The answer is not complete: the connection broke before it ended. The app may still have done the work.', ApiResponseState::Failed, null],
]);

it('ends a failure before an answer as a sentence without a key, a command or an exception message', function (Closure $fail, string $sentence, ?string $kind = null) {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['method' => 'POST', 'key_label' => 'Main']);
    $fail($this);

    ($this->run)($response);

    $fresh = $response->fresh();
    expect($fresh->state)->toBe(ApiResponseState::Failed)
        ->and($fresh->error)->toBe($sentence)
        ->and($fresh->error_kind)->toBe($kind)
        ->and(json_encode($fresh))->not->toContain(TEST_KEY)
        ->and(json_encode($fresh))->not->toContain('make-key');
})->with([
    'sandbox gone' => [fn ($test) => $test->curl->shouldReceive('send')->andThrow(SandboxCommandFailed::for('send request', Process::result(errorOutput: TEST_KEY . ' make-key', exitCode: 1))), 'The sandbox went away while the request was sent. The app may still have done the work.'],
    'key unavailable' => [function ($test) {
        $test->keys->shouldReceive('value')->andThrow(TestKeyUnavailable::because('The command printed nothing.'));
        $test->curl->shouldNotReceive('send');
    }, 'The test key could not be made. The command printed nothing.', 'key'],
    'body not taken' => [fn ($test) => $test->curl->shouldReceive('send')->andThrow(new ApiRequestNotSent('Sandbox prepare request failed: x')), 'The sandbox could not take the request, so nothing was sent.'],
    'stored keys unreadable' => [function ($test) {
        $test->keys->shouldReceive('allStored')->andThrow(TestKeyUnavailable::because('The sandbox did not answer in time.'));
        $test->curl->shouldNotReceive('send');
    }, 'Yak could not read the stored test keys, so the request was not sent.'],
    'bad argument' => [fn ($test) => $test->curl->shouldReceive('send')->andThrow(new InvalidArgumentException('key ' . TEST_KEY)), 'Yak could not send this request as written.'],
    'anything else' => [fn ($test) => $test->curl->shouldReceive('send')->andThrow(new RuntimeException('boom ' . TEST_KEY)), 'Yak could not send this request. The app may still have done the work.'],
]);

it('does not send to a key or an app that the preview settings of this branch do not have', function (array $attributes, array $request, string $sentence) {
    $response = apiRow($this->thread, ApiResponseState::Queued, $attributes, $request);
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($response->fresh()->error)->toBe($sentence);
})->with([
    'key label' => [['key_label' => 'Lists key'], [], 'This branch has no key named Lists key.'],
    'app' => [[], ['app' => 'admin'], 'The app of this request is not in the preview settings of this branch.'],
]);

it('ends the row when storing the answer fails and never leaves it sending', function (string $method, string $sentence) {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['method' => $method]);
    $this->curl->shouldReceive('send')->once()->andReturn(answered());
    $requests = Mockery::mock(ApiRequests::class, [app(ThreadEventPublisher::class), $this->curl, app(ApiRequestCards::class)])->makePartial();
    $requests->shouldReceive('conclude')->withArgs(fn ($row, $from, $to) => $to === ApiResponseState::Answered)->once()->andThrow(new RuntimeException('disk full ' . TEST_KEY));
    $requests->shouldReceive('conclude')->passthru();

    (new SendApiRequestJob($response->id))->handle($requests);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($response->fresh()->error)->toBe($sentence);
})->with([['GET', 'Yak could not store the answer.'], ['POST', 'Yak could not store the answer. The app may still have done the work.']]);

it('sends and ends the row although the broadcast fails', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued);
    $this->mock(ThreadEventPublisher::class)->shouldReceive('append')->andThrow(new RuntimeException('redis down'));
    $this->curl->shouldReceive('send')->once()->andReturn(answered());

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('does nothing for a row that is gone, ended or already sending', function () {
    $this->curl->shouldNotReceive('send');
    $final = apiRow($this->thread, ApiResponseState::Answered);
    $sending = apiRow($this->thread, ApiResponseState::Sending);

    ($this->run)($final);
    ($this->run)($sending);
    (new SendApiRequestJob(999999))->handle(app(ApiRequests::class));

    expect($final->fresh()->state)->toBe(ApiResponseState::Answered)
        ->and($sending->fresh()->state)->toBe(ApiResponseState::Sending);
});

it('leaves the request only what is left of the job time after making a key', function (int $keySeconds, int $seconds, string $sentence) {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Main']);
    ($this->keyTakes)($keySeconds);
    $this->curl->shouldReceive('send')->once()->withArgs(fn (...$arguments) => $arguments[7] === $seconds)->andReturn(ApiCallResult::failed('timeout'));

    ($this->run)($response);

    expect($response->fresh()->error)->toBe($sentence);
})->with([
    'part of it' => [170, 130, 'No answer after 130 seconds.'],
    'one minute' => [240, 60, 'No answer after 1 minute.'],
    'the minimum of 10 seconds' => [290, 10, 'No answer after 10 seconds.'],
]);

it('does not send when less than 10 seconds are left', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Main']);
    ($this->keyTakes)(291);
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($response->fresh()->error)->toBe('Preparing the request took too long, so it was not sent.');
});

it('reads the preview settings under a time limit when they are not cached', function () {
    $thread = previewSandboxThread();
    $response = apiRow($thread, ApiResponseState::Queued);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    $this->curl->shouldReceive('send')->once()->andReturn(answered());

    ($this->run)($response);

    $first = collect(app(SandboxManager::class)->calls)->firstWhere('operation', 'exec');
    expect($response->fresh()->state)->toBe(ApiResponseState::Answered)
        ->and($first['arguments']['command'][2])->toBe(TimeLimit::SCRIPT)
        ->and($first['arguments']['command'][5])->toBe('cat')
        ->and($first['arguments']['timeout'])->toBe(TimeLimit::hostSeconds(20));
});

it('puts a claimed row back to waiting when the sandbox is not running, and asks the waker', function () {
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused])->save();
    $response = apiRow($this->thread, ApiResponseState::Queued);
    $asked = 0;
    wakerAnswers(PreviewWakeOutcome::waking(), function () use (&$asked): void {
        $asked++;
    });
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Waiting)
        ->and($response->fresh()->error)->toBeNull()
        ->and($asked)->toBe(1);
});

it('ends a claimed row with a sentence when the sandbox is asleep and cannot be woken', function () {
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Stopped])->save();
    $response = apiRow($this->thread, ApiResponseState::Queued);
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andThrow(new RuntimeException('no host'));
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($response->fresh()->error)->toBe('The sandbox was asleep, so the request was not sent.');
});

it('sends from a thread under the limits of a public repository, which has its own sandbox and no data notice', function () {
    Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['has_public_repo_limits' => true]);
    $response = apiRow($this->thread->fresh(), ApiResponseState::Queued, ['key_label' => 'Main']);
    $this->curl->shouldReceive('send')->once()->andReturn(answered());

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered)
        ->and(ThreadApiRequestsData::for($this->thread->fresh(), null)['dataNotice'])->toBeNull();
});
