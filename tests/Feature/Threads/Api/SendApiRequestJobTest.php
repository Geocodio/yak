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
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequestCards;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiTestKey;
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
    $this->curl = $this->mock(SandboxCurl::class);
    $this->run = fn (ThreadApiResponse $response) => (new SendApiRequestJob($response->id))->handle(app(ApiRequests::class));
});

it('sends once, stores the answer and records preview activity', function () {
    $this->freezeTime();
    $response = apiRow($this->thread, ApiResponseState::Queued, ['path' => '/v2/widgets', 'key_label' => 'Main']);
    $captured = null;
    $this->curl->shouldReceive('send')->once()->andReturnUsing(function (...$arguments) use (&$captured) {
        $captured = $arguments;

        return answered();
    });

    ($this->run)($response);
    ($this->run)($response);

    $fresh = $response->fresh();
    [, $callId, $port, $input, $keyConfig, $key, $secrets, $seconds, $host] = $captured;

    expect($fresh->state)->toBe(ApiResponseState::Answered)
        ->and($fresh->status)->toBe(200)
        ->and($fresh->response_body)->toBe('{"ok":true}')
        ->and(json_decode($fresh->response_headers, true))->toBe([['name' => 'Content-Type', 'value' => 'application/json']])
        ->and($fresh->duration_ms)->toBe(12)
        ->and($fresh->sent_at)->not->toBeNull()
        ->and($fresh->finished_at)->not->toBeNull()
        ->and($callId)->toBe($response->public_id)
        ->and($port)->toBe(3000)
        ->and($keyConfig->label)->toBe('Main')
        ->and($key)->toBe(TEST_KEY)
        ->and($secrets)->toBe([TEST_KEY])
        ->and($seconds)->toBe(300)
        ->and($host)->toBeNull()
        ->and($this->thread->fresh()->preview_last_request_at)->not->toBeNull();
});

it('gives Claude 100 seconds and sends no key without a label', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['sent_by' => 'yak']);
    $this->curl->shouldReceive('send')->once()->withArgs(fn ($thread, $id, $port, $input, $config, $key, $secrets, $seconds) => $seconds === 100 && $key === null && $config === null)->andReturn(answered());
    $this->keys->shouldNotReceive('value');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('gives the host of an app that is declared under apps and the port of its own', function () {
    $thread = apiThread(['apps' => [['name' => 'web', 'default' => true, 'port' => 3000], ['name' => 'api', 'port' => 4000]], 'api' => null]);
    $request = ['app' => 'api'];
    $response = apiRow($thread, ApiResponseState::Queued, [], $request);
    $expected = PreviewHost::appHostname(app(ThreadPreviewHosts::class)->hostnameFor($thread), 'api');
    $this->curl->shouldReceive('send')->once()->withArgs(fn ($thread, $id, $port, $input, $config, $key, $secrets, $seconds, $host) => $port === 4000 && $host === $expected)->andReturn(answered());

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('drops the answer of a send that was canceled while it ran', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['method' => 'POST']);
    $this->curl->shouldReceive('send')->once()->andReturnUsing(function () use ($response) {
        $this->curl->shouldReceive('cancel')->once()->with(Mockery::any(), $response->public_id);
        app(ApiRequests::class)->cancel($response);

        return answered();
    });

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Canceled)->and($response->fresh()->status)->toBeNull()->and($response->fresh()->response_body)->toBeNull();
});

it('does not call the sandbox when the row was canceled before the send began', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Main']);
    $this->keys->shouldReceive('value')->andReturnUsing(function () use ($response) {
        $this->curl->shouldReceive('cancel')->once();
        app(ApiRequests::class)->cancel($response);

        return TEST_KEY;
    });
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Canceled);
});

it('says in plain words how a send went wrong', function (string $error, string $method, string $sentence, ApiResponseState $state) {
    // The limit counts the seconds the job has used, so a slow runner would otherwise name 299 seconds.
    $this->freezeTime();
    $response = apiRow($this->thread, ApiResponseState::Queued, ['method' => $method]);
    $this->curl->shouldReceive('send')->once()->andReturn($error === 'incomplete' ? answered(['error' => $error, 'body' => 'par', 'bodyBytes' => 100, 'isBodyCut' => false]) : ApiCallResult::failed($error));

    ($this->run)($response);

    expect($response->fresh()->state)->toBe($state)->and($response->fresh()->error)->toBe($sentence);
})->with([
    'timeout of a GET' => ['timeout', 'GET', 'No answer after 5 minutes.', ApiResponseState::Failed],
    'timeout of a POST' => ['timeout', 'POST', 'No answer after 5 minutes. The app may still have done the work.', ApiResponseState::Failed],
    'unreachable' => ['unreachable', 'POST', 'Yak could not reach the app.', ApiResponseState::Failed],
    'canceled' => ['canceled', 'GET', 'Canceled.', ApiResponseState::Canceled],
    'too large for a GET' => ['too_large', 'GET', 'The answer was too large to handle.', ApiResponseState::Failed],
    'too large after a DELETE' => ['too_large', 'DELETE', 'The answer was too large to handle. The app may still have done the work.', ApiResponseState::Failed],
    'address too long before sending' => ['url_too_large', 'POST', 'The address is too long to send.', ApiResponseState::Failed],
    'incomplete' => ['incomplete', 'PUT', 'The answer is not complete: the connection broke before it ended. The app may still have done the work.', ApiResponseState::Failed],
]);

it('stores the kind of the two failures that the panel acts on', function () {
    $timedOut = apiRow($this->thread, ApiResponseState::Queued);
    $this->curl->shouldReceive('send')->once()->andReturn(ApiCallResult::failed('timeout'));
    ($this->run)($timedOut);

    $unreachable = apiRow($this->thread, ApiResponseState::Queued);
    $this->curl->shouldReceive('send')->once()->andReturn(ApiCallResult::failed('unreachable'));
    ($this->run)($unreachable);

    $keyless = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Main']);
    $this->keys->shouldReceive('value')->andThrow(TestKeyUnavailable::because('The command printed nothing.'));
    ($this->run)($keyless);

    expect($timedOut->fresh()->error_kind)->toBe('timeout')
        ->and($unreachable->fresh()->error_kind)->toBeNull()
        ->and($keyless->fresh()->error_kind)->toBe('key');
});

it('keeps the partial answer of an incomplete one', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued);
    $this->curl->shouldReceive('send')->once()->andReturn(answered(['error' => 'incomplete', 'body' => 'par', 'bodyBytes' => 100]));

    ($this->run)($response);

    expect($response->fresh()->status)->toBe(200)->and($response->fresh()->response_body)->toBe('par')->and($response->fresh()->body_bytes)->toBe(100);
});

it('ends a failure of the sandbox or the key as a sentence without a key, a command or an answer', function (Closure $fail, string $sentence) {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['method' => 'POST', 'key_label' => 'Main']);
    $fail($this);

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)
        ->and($response->fresh()->error)->toBe($sentence)
        ->and(json_encode(ThreadApiResponse::all()))->not->toContain(TEST_KEY)->not->toContain('make-key');
})->with([
    'sandbox gone' => [fn ($test) => $test->curl->shouldReceive('send')->andThrow(SandboxCommandFailed::for('send request', Process::result(errorOutput: TEST_KEY . ' make-key', exitCode: 1))), 'The sandbox went away while the request was sent. The app may still have done the work.'],
    'key unavailable' => [fn ($test) => $test->keys->shouldReceive('value')->andThrow(TestKeyUnavailable::because('The command printed nothing.')), 'The test key could not be made. The command printed nothing.'],
    'body not taken' => [fn ($test) => $test->curl->shouldReceive('send')->andThrow(new ApiRequestNotSent('Sandbox prepare request failed: x')), 'The sandbox could not take the request, so nothing was sent.'],
    'stored keys unreadable' => [fn ($test) => $test->keys->shouldReceive('allStored')->andThrow(TestKeyUnavailable::because('The sandbox did not answer in time.')), 'Yak could not read the stored test keys, so the request was not sent.'],
    'bad argument' => [fn ($test) => $test->curl->shouldReceive('send')->andThrow(new InvalidArgumentException('key ' . TEST_KEY)), 'Yak could not send this request as written.'],
]);

it('reads the stored keys even when the manifest names none', function () {
    $thread = apiThread(['api' => null]);
    $response = apiRow($thread, ApiResponseState::Queued);
    $this->keys->shouldReceive('allStored')->once()->andReturn([TEST_KEY]);
    $this->curl->shouldReceive('send')->once()->withArgs(fn ($t, $id, $port, $input, $config, $key, $secrets) => $secrets === [TEST_KEY])->andReturn(answered());

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('ends the row when storing the answer fails and never leaves it sending', function (string $method, string $sentence) {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['method' => $method]);
    $this->curl->shouldReceive('send')->once()->andReturn(answered());
    $requests = Mockery::mock(ApiRequests::class, [app(ThreadEventPublisher::class), $this->curl, app(ApiRequestCards::class)])->makePartial();
    $requests->shouldReceive('conclude')->withArgs(fn ($row, $from, $to) => $to === ApiResponseState::Answered)->once()->andThrow(new RuntimeException('disk full ' . TEST_KEY));
    $requests->shouldReceive('conclude')->passthru();

    (new SendApiRequestJob($response->id))->handle($requests);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)->and($response->fresh()->error)->toBe($sentence);
})->with([['GET', 'Yak could not store the answer.'], ['POST', 'Yak could not store the answer. The app may still have done the work.']]);

it('sends and ends the row although a broadcast or the next start fails', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued);
    $this->mock(ThreadEventPublisher::class)->shouldReceive('append')->andThrow(new RuntimeException('redis down'));
    $this->curl->shouldReceive('send')->once()->andReturn(answered());

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('fails a request whose key label is not in the manifest of this branch', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Lists key']);
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)->and($response->fresh()->error)->toBe('This branch has no key named Lists key.');
});

it('keeps the key out of the payload and every stored column', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Main']);
    $this->curl->shouldReceive('send')->once()->andReturn(answered(['body' => '{"ok":true}']));

    ($this->run)($response);

    expect(serialize(new SendApiRequestJob($response->id)))->not->toContain(TEST_KEY)->and(json_encode((new SendApiRequestJob($response->id))))->toContain('"responseId":' . $response->id)
        ->and((new SendApiRequestJob($response->id))->queue)->toBe('yak-api-requests')
        ->and((new SendApiRequestJob(1))->tries)->toBe(1)
        ->and((new SendApiRequestJob(1))->timeout)->toBe(340)
        ->and(json_encode(ThreadApiResponse::all()))->not->toContain(TEST_KEY);
});

it('keeps only the newest responses of a request after a send', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued);
    ThreadApiResponse::factory()->count(11)->create(['thread_api_request_id' => $response->thread_api_request_id]);
    $this->curl->shouldReceive('send')->once()->andReturn(answered());

    ($this->run)($response);

    expect($response->request->responses()->count())->toBe(10);
});

it('starts the next queued row when a send ends', function () {
    $first = apiRow($this->thread, ApiResponseState::Queued);
    $next = apiRow($this->thread, ApiResponseState::Queued);
    $this->curl->shouldReceive('send')->once()->andReturn(answered());

    ($this->run)($first);

    Queue::assertPushed(SendApiRequestJob::class, fn (SendApiRequestJob $job): bool => $job->responseId === $next->id);
});

it('does nothing for a row that is gone or ended', function () {
    $this->curl->shouldNotReceive('send');
    $final = apiRow($this->thread, ApiResponseState::Answered);

    ($this->run)($final);
    (new SendApiRequestJob(999999))->handle(app(ApiRequests::class));

    expect($final->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('leaves the request only what is left of the job time after making a key', function (int $keySeconds, ?int $expected) {
    $this->freezeTime();
    $response = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Main']);
    $this->keys->shouldReceive('value')->andReturnUsing(function () use ($keySeconds) {
        $this->travel($keySeconds)->seconds();

        return TEST_KEY;
    });

    if ($expected === null) {
        $this->curl->shouldNotReceive('send');
    } else {
        $this->curl->shouldReceive('send')->once()->withArgs(fn ($thread, $id, $port, $input, $config, $key, $secrets, $seconds) => $seconds === $expected)->andReturn(answered());
    }

    ($this->run)($response);

    expect($response->fresh()->state)->toBe($expected === null ? ApiResponseState::Failed : ApiResponseState::Answered);
})->with([[0, 300], [170, 130], [295, null]]);

it('ends a send that ran out of time before curl with a sentence about the preparation', function () {
    $this->freezeTime();
    $response = apiRow($this->thread, ApiResponseState::Queued, ['key_label' => 'Main']);
    $this->keys->shouldReceive('value')->andReturnUsing(function () {
        $this->travel(295)->seconds();

        return TEST_KEY;
    });
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->error)->toBe('Preparing the request took too long, so it was not sent.');
});

it('reads the preview settings under a time limit when they are not cached', function () {
    $thread = previewSandboxThread();
    $response = apiRow($thread, ApiResponseState::Queued, [], ['thread_id' => $thread->id]);
    $sandbox = app(SandboxManager::class);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    $this->curl->shouldReceive('send')->once()->andReturn(answered());

    ($this->run)($response);

    $first = collect($sandbox->calls)->firstWhere('operation', 'exec');

    expect($response->fresh()->error)->toBeNull()->and($response->fresh()->state)->toBe(ApiResponseState::Answered)
        ->and($first['arguments']['command'][2])->toBe(TimeLimit::SCRIPT)
        ->and($first['arguments']['command'][5])->toBe('cat')
        ->and($first['arguments']['timeout'])->toBe(TimeLimit::hostSeconds(20));
});

it('sends to the default app when a request of an older send stored the name default', function () {
    $thread = apiThread(['apps' => [['name' => 'web', 'default' => true, 'port' => 3100], ['name' => 'api', 'port' => 4000]], 'api' => null]);
    $response = apiRow($thread, ApiResponseState::Queued, [], ['app' => 'default']);
    $this->curl->shouldReceive('send')->once()->withArgs(fn ($t, $id, $port) => $port === 3100)->andReturn(answered());

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered);
});

it('puts a claimed row back to waiting when the sandbox is not running, and asks the waker', function () {
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Paused])->save();
    $response = apiRow($this->thread, ApiResponseState::Queued);
    wakerAnswers(PreviewWakeOutcome::waking());
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Waiting)->and($response->fresh()->error)->toBeNull();
});

it('ends a claimed row with a sentence when the sandbox is asleep and cannot be woken', function () {
    $this->thread->forceFill(['sandbox_state' => ThreadSandboxState::Stopped])->save();
    $response = apiRow($this->thread, ApiResponseState::Queued);
    $this->mock(ThreadPreviewWaker::class)->shouldReceive('requestWake')->andThrow(new RuntimeException('no host'));
    $this->curl->shouldNotReceive('send');

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Failed)->and($response->fresh()->error)->toBe('The sandbox was asleep, so the request was not sent.');
});

it('stores a Content-Type that is not valid UTF-8 as text', function () {
    $response = apiRow($this->thread, ApiResponseState::Queued);
    $this->curl->shouldReceive('send')->once()->andReturn(answered(['contentType' => "text/plain; x=\xFF\xFE"]));

    ($this->run)($response);

    expect($response->fresh()->state)->toBe(ApiResponseState::Answered)->and($response->fresh()->content_type)->toBe('text/plain; x=??');
});

it('sends from a thread under the limits of a public repository, which has its own sandbox and no dataset', function () {
    Thread::withoutGlobalScopes()->whereKey($this->thread->id)->update(['has_public_repo_limits' => true]);
    $response = apiRow($this->thread->fresh(), ApiResponseState::Queued, ['key_label' => 'Main']);
    $this->curl->shouldReceive('send')->once()->andReturn(answered());

    ($this->run)($response);

    expect($this->thread->fresh()->hasPublicRepoLimits())->toBeTrue()
        ->and($response->fresh()->state)->toBe(ApiResponseState::Answered)
        ->and(ThreadApiRequestsData::for($this->thread->fresh(), null)['dataNotice'])->toBeNull();
});
