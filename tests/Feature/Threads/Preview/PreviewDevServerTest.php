<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\Threads\StartThreadPreviewJob;
use App\Models\ThreadDiff;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

const PREVIEW_YAML = "port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n";
const PREVIEW_YAML_WITH_KEY = PREVIEW_YAML . "api:\n  test_keys:\n    - {label: Key, command: make, in: query, name: k}\n";

beforeEach(function () {
    Queue::fake();
    $this->thread = previewSandboxThread();
    $this->server = app(ThreadPreviewDevServer::class);
});

/** @return list<list<string>> */
function devServerCommands(): array
{
    return array_map(fn (array $call): array => $call['arguments']['command'], app(SandboxManager::class)->calls);
}

/** A manifest read and a failed health probe: the dev server is down. */
function queueDownPreview(): void
{
    queueSandboxOutput(PREVIEW_YAML);
    queueSandboxOutput('curl: (7) refused', 7);
}

/** A cold start whose dev server answers at once, with this log and these stored test keys. */
function queueColdStart(string $log, string $keys = '', int $keysExitCode = 0, string $manifest = PREVIEW_YAML): void
{
    queueSandboxOutput($manifest);
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput($log);
    queueSandboxOutput($keys, $keysExitCode);
}

it('is ready without a cold start when the health probe answers', function () {
    queueSandboxOutput(PREVIEW_YAML);
    queueSandboxOutput('');

    expect($this->server->ensureStarted($this->thread))->toBe('ready')
        ->and($this->server->state($this->thread))->toBe('ready')
        ->and($this->server->readyPort($this->thread))->toBe(3000)
        ->and(devServerCommands()[1])->toBe(['curl', '-fsS', '-o', '/dev/null', '--max-time', '60', 'http://127.0.0.1:3000/up']);
    Queue::assertNothingPushed();
});

it('queues one cold start for two requests that find the server down', function () {
    queueDownPreview();
    queueDownPreview();

    expect([$this->server->ensureStarted($this->thread), $this->server->ensureStarted($this->thread)])->toBe(['starting', 'starting'])
        ->and($this->server->isStarting($this->thread))->toBeTrue()
        ->and($this->thread->fresh()->has_preview_app)->toBeTrue();
    Queue::assertPushed(StartThreadPreviewJob::class, 1);
    Queue::assertPushed(StartThreadPreviewJob::class, fn (StartThreadPreviewJob $job): bool => $job->queue === 'yak-deployments' && $job->timeout === 900);
});

it('starts nothing without a usable manifest and says why', function (string $output, int $exitCode, string $state, ?string $error) {
    queueSandboxOutput($output, $exitCode);

    expect($this->server->ensureStarted($this->thread))->toBe($state)
        ->and(devServerCommands())->toHaveCount(1)
        ->and($this->thread->fresh()->has_preview_app)->toBeFalse();
    $error === null
        ? expect($this->server->error($this->thread))->toBeNull()
        : expect($this->server->error($this->thread))->toContain($error);
    Queue::assertNothingPushed();
})->with([
    'no file' => ['', 1, 'no_manifest', null],
    'broken yaml' => ["port: [unclosed\n", 0, 'invalid_manifest', 'preview.yml'],
]);

it('is failing when the server is down and there is no cold start command', function () {
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\n");
    queueSandboxOutput('', 7);

    expect($this->server->ensureStarted($this->thread))->toBe('failing')
        ->and($this->server->error($this->thread))->toBe('The dev server is not answering and preview.yml has no cold_start.');
    Queue::assertNothingPushed();
});

it('keeps a failed preview failing until a person retries or a turn ends', function (bool $retries, bool $forgets, string $state, int $jobs) {
    Cache::put("thread-preview:state:{$this->thread->id}", 'failing');
    Cache::put("thread-preview:error:{$this->thread->id}", 'connection refused');
    if ($forgets) {
        $this->server->forgetState($this->thread);
        expect($this->server->error($this->thread))->toBeNull();
    }
    queueDownPreview();

    expect($this->server->ensureStarted($this->thread, retryFailure: $retries))->toBe($state);
    Queue::assertPushed(StartThreadPreviewJob::class, $jobs);
})->with([
    'a visit' => [false, false, 'failing', 0],
    'a retry' => [true, false, 'starting', 1],
    'after a turn' => [false, true, 'starting', 1],
]);

it('reports a failed preview ready once its app answers again', function () {
    Cache::put("thread-preview:state:{$this->thread->id}", 'failing');
    queueSandboxOutput(PREVIEW_YAML);
    queueSandboxOutput('');

    expect($this->server->ensureStarted($this->thread))->toBe('ready');
    Queue::assertNothingPushed();
});

it('starts the command in the background, saves the log after every failed probe and becomes ready', function () {
    queueSandboxOutput(PREVIEW_YAML);
    queueSandboxOutput('');
    queueSandboxOutput('', 7);
    queueSandboxOutput("booting\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput("listening\n");
    queueSandboxOutput('');

    $this->server->runColdStart($this->thread);

    $commands = devServerCommands();
    expect($commands[1][0])->toBe('bash')
        ->and($commands[1][2])->toBe('nohup setsid bash -lc "$1" > /tmp/yak-preview.log 2>&1 < /dev/null &')
        ->and($commands[1][4])->toBe('bin/serve')
        ->and(collect($commands)->where('0', 'tail'))->toHaveCount(2)
        ->and($this->server->state($this->thread))->toBe('ready')
        ->and($this->server->logTail($this->thread))->toBe(['listening'])
        ->and($this->server->isStarting($this->thread))->toBeFalse();
});

it('ends a cold start that never answers as failing, with the failed check under the log', function () {
    Sleep::fake(syncWithCarbon: true);
    queueSandboxOutput(PREVIEW_YAML . "cold_start_timeout_seconds: 2\n");
    queueSandboxOutput('');
    foreach ([1, 2, 3] as $read) {
        if ($read < 3) {
            app(SandboxManager::class)->queueExecResult(Process::result(errorOutput: "curl: (56) Recv failure: Connection reset by peer\n", exitCode: 56));
        }
        queueSandboxOutput("Container app-1 Running\n");
        queueSandboxOutput('');
    }

    $this->server->runColdStart($this->thread);

    expect($this->server->state($this->thread))->toBe('failing')
        ->and($this->server->error($this->thread))->toBe('curl: (56) Recv failure: Connection reset by peer')
        ->and($this->server->logTail($this->thread))->toBe([
            'Container app-1 Running',
            'Checking http://127.0.0.1:3000/up: Recv failure: Connection reset by peer (attempt 2)',
        ]);
});

it('shows the last 40 log lines with secrets removed', function () {
    $lines = array_map(fn (int $number): string => "line {$number}", range(1, 60));
    $lines[59] = 'token sk-ant-abcdefgh12345678';
    queueColdStart(implode("\n", $lines));

    $this->server->runColdStart($this->thread);

    $tail = $this->server->logTail($this->thread);
    expect($tail)->toHaveCount(40)->and($tail[0])->toBe('line 21')->and($tail[39])->toBe('token [redacted]');
});

it('removes the stored test keys from the log', function (string $key, string $log, array $shown, string $manifest) {
    queueColdStart($log, base64_encode($key) . "\n", manifest: $manifest);

    $this->server->runColdStart($this->thread);

    expect($this->server->logTail($this->thread))->toBe($shown);
})->with([
    'plain and encoded' => ['secret/value-123', "GET /orders?k=secret%2Fvalue-123 200\nGET /x?k=secret/value-123", ['GET /orders?k=[redacted] 200', 'GET /x?k=[redacted]'], PREVIEW_YAML_WITH_KEY],
    'a manifest that names no key' => ['left-over-key-123', 'GET /x?k=left-over-key-123 200', ['GET /x?k=[redacted] 200'], PREVIEW_YAML],
    'a key that a general pattern matches in part' => ['my-sk-ant-abcdefgh12345678.rest-of-key', 'GET /x?k=my-sk-ant-abcdefgh12345678.rest-of-key 200', ['GET /x?k=[redacted] 200'], PREVIEW_YAML_WITH_KEY],
    'an empty log' => ['unused-key-123', '', [], PREVIEW_YAML],
]);

it('hides the whole log when the test keys cannot be read', function () {
    queueColdStart('GET /x?k=secret-value-123', keysExitCode: 1, manifest: PREVIEW_YAML_WITH_KEY);

    $this->server->runColdStart($this->thread);

    expect($this->server->logTail($this->thread))->toBe(['The log is not shown: the test keys could not be read to hide them.']);
});

it('leaves a paused sandbox alone and forgets the state, so the next open starts again', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    Cache::put("thread-preview:starting:{$this->thread->id}", true, 300);
    Cache::put("thread-preview:state:{$this->thread->id}", 'failing', 300);

    $this->server->runColdStart($this->thread);

    expect(devServerCommands())->toBe([])
        ->and($this->server->isStarting($this->thread))->toBeFalse()
        ->and($this->server->state($this->thread))->toBe('starting');
});

it('runs one cold start per thread at a time', function () {
    Cache::lock("thread-preview:start:{$this->thread->id}", 600)->get();

    $this->server->runColdStart($this->thread);

    expect(devServerCommands())->toBe([]);
});

it('ends quietly when the sandbox is frozen under a cold start, and fails on any other fault', function (string $output, bool $throws) {
    Cache::put("thread-preview:starting:{$this->thread->id}", true, 300);
    app(SandboxManager::class)->queueExecResult(SandboxCommandFailed::for('exec', Process::result(errorOutput: $output, exitCode: 1)));

    $thrown = null;
    try {
        $this->server->runColdStart($this->thread);
    } catch (SandboxCommandFailed $failure) {
        $thrown = $failure;
    }

    expect($thrown !== null)->toBe($throws)->and($this->server->isStarting($this->thread))->toBeFalse();
})->with([['Error: Instance is frozen', false], ['Error: websocket: close 1006', true]]);

it('pauses an idle sandbox once the cold start has ended, not while it runs', function () {
    Cache::put("thread-preview:starting:{$this->thread->id}", true, 300);
    app(ThreadSandbox::class)->pauseIfIdle($this->thread);
    expect($this->thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);

    queueColdStart('');
    (new StartThreadPreviewJob($this->thread))->handle($this->server, app(ThreadSandbox::class));

    expect($this->thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

it('starts the server after a turn that left changes, and not after one without', function (int $files, int $jobs) {
    ThreadDiff::factory()->create(['thread_id' => $this->thread->id, 'files_count' => $files]);
    queueDownPreview();

    $this->server->warmAfterTurn($this->thread);

    Queue::assertPushed(StartThreadPreviewJob::class, $jobs);
})->with([[2, 1], [0, 0]]);

it('reads an idea after every turn and remembers whether it has an app', function () {
    $this->thread->forceFill(['is_idea' => true])->save();

    queueSandboxOutput('', 1);
    $this->server->warmAfterTurn($this->thread);
    expect($this->thread->fresh()->has_preview_app)->toBeFalse();

    queueDownPreview();
    $this->server->warmAfterTurn($this->thread);
    expect($this->thread->fresh()->has_preview_app)->toBeTrue();
});

it('lets a turn finish when warming the preview breaks', function () {
    $this->thread->forceFill(['is_idea' => true])->save();
    Exceptions::fake();
    app(SandboxManager::class)->queueExecResult(new RuntimeException('sandbox gone'));

    $this->server->warmAfterTurn($this->thread);

    Exceptions::assertReported(RuntimeException::class);
});

it('keeps the cached apps in step with the checkout', function () {
    queueSandboxOutput(PREVIEW_YAML . "apps:\n  - name: dashboard\n    default: true\n  - name: api\n");
    $this->server->refreshManifest($this->thread);

    expect(array_column($this->server->cachedManifest($this->thread)->apps, 'name'))->toBe(['dashboard', 'api'])
        ->and($this->server->declaresApp($this->thread, 'api'))->toBeTrue()
        ->and($this->server->declaresApp($this->thread, 'nope'))->toBeFalse()
        ->and($this->server->manifestHint($this->thread))->toBe(['port' => 3000, 'coldStart' => 'bin/serve']);

    queueSandboxOutput('', 1);
    $this->server->refreshManifest($this->thread);

    expect($this->server->cachedManifest($this->thread))->toBeNull()
        ->and($this->thread->fresh()->has_preview_app)->toBeFalse()
        ->and($this->server->declaresApp($this->thread, 'nope'))->toBeTrue()
        ->and($this->server->declaresApp($this->thread, 'Not An App'))->toBeFalse();
});
