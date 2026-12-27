<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Jobs\Threads\StartThreadPreviewJob;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/../../../Support/ThreadPreviewHelpers.php';

function sandboxCommands(): array
{
    return array_map(fn (array $call): array => $call['arguments']['command'], app(SandboxManager::class)->calls);
}

it('skips cold_start when the probe is healthy', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('');

    $state = app(ThreadPreviewDevServer::class)->ensureStarted($thread);

    expect($state)->toBe('ready')->and(app(ThreadPreviewDevServer::class)->state($thread))->toBe('ready');
    Queue::assertNothingPushed();
});

it('starts cold_start once even when two requests arrive together', function () {
    Queue::fake();
    $thread = previewSandboxThread();

    foreach ([1, 2] as $request) {
        queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
        queueSandboxOutput('curl: (7) refused', 7);
    }

    $first = app(ThreadPreviewDevServer::class)->ensureStarted($thread);
    $second = app(ThreadPreviewDevServer::class)->ensureStarted($thread);

    expect([$first, $second])->toBe(['starting', 'starting']);
    Queue::assertPushed(StartThreadPreviewJob::class, 1);
});

it('runs cold_start in the background and becomes ready once the probe answers', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('');
    queueSandboxOutput('', 7);
    queueSandboxOutput("booting\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput("listening\n");
    queueSandboxOutput('');

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    $commands = sandboxCommands();
    expect($commands[1][0])->toBe('bash')->and($commands[1][4])->toBe('bin/serve')
        ->and(app(ThreadPreviewDevServer::class)->state($thread))->toBe('ready')
        ->and(app(ThreadPreviewDevServer::class)->logTail($thread))->toBe(['listening']);
});

it('saves the log tail after every failed probe so the waking card shows live output', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('');
    queueSandboxOutput('', 7);
    queueSandboxOutput("booting\n");
    queueSandboxOutput('');
    queueSandboxOutput('', 7);
    queueSandboxOutput("booting\ncompiling\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput("listening\n");
    queueSandboxOutput('');

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    $tails = array_values(array_filter(sandboxCommands(), fn (array $command): bool => $command[0] === 'tail'));
    expect($tails)->toHaveCount(3);
});

it('ends the log tail with the failed health check so the waking card shows what Yak waits for', function () {
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo(now()->startOfSecond());
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\ncold_start_timeout_seconds: 2\n");
    queueSandboxOutput('');

    foreach ([1, 2] as $attempt) {
        app(SandboxManager::class)->queueExecResult(Process::result(errorOutput: "curl: (56) Recv failure: Connection reset by peer\n", exitCode: 56));
        queueSandboxOutput("Container app-1 Running\n");
        queueSandboxOutput('');
    }
    queueSandboxOutput("Container app-1 Running\n");
    queueSandboxOutput('');

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(app(ThreadPreviewDevServer::class)->logTail($thread))->toBe([
        'Container app-1 Running',
        'Checking http://127.0.0.1:3000/up: Recv failure: Connection reset by peer (attempt 2)',
    ]);
});

it('keeps an empty log tail empty instead of one blank line', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput('');

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(app(ThreadPreviewDevServer::class)->logTail($thread))->toBe([]);
});

it('becomes failing when the probe keeps failing after the cold start timeout', function () {
    Sleep::fake(syncWithCarbon: true);
    $this->travelTo(now()->startOfSecond());
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\ncold_start_timeout_seconds: 3\n");
    queueSandboxOutput('');
    queueSandboxResults(10, 'connection refused', 7);

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(app(ThreadPreviewDevServer::class)->state($thread))->toBe('failing')
        ->and(app(ThreadPreviewDevServer::class)->error($thread))->toContain('connection refused');
});

function failColdStart(Thread $thread): void
{
    Cache::put("thread-preview:state:{$thread->id}", 'failing');
    Cache::put("thread-preview:error:{$thread->id}", 'connection refused');
}

it('keeps a failed preview failing instead of running cold_start again on the next request', function () {
    $thread = previewSandboxThread();
    Queue::fake();
    failColdStart($thread);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('curl: (7) refused', 7);

    $state = app(ThreadPreviewDevServer::class)->ensureStarted($thread);

    expect($state)->toBe('failing')
        ->and(app(ThreadPreviewDevServer::class)->error($thread))->toContain('connection refused');
    Queue::assertNothingPushed();
});

it('runs cold_start again for a failed preview when asked to retry', function () {
    $thread = previewSandboxThread();
    Queue::fake();
    failColdStart($thread);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('curl: (7) refused', 7);

    $state = app(ThreadPreviewDevServer::class)->ensureStarted($thread, retryFailure: true);

    expect($state)->toBe('starting');
    Queue::assertPushed(StartThreadPreviewJob::class, 1);
});

it('reports ready for a failed preview whose app answers again', function () {
    $thread = previewSandboxThread();
    Queue::fake();
    failColdStart($thread);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('');

    expect(app(ThreadPreviewDevServer::class)->ensureStarted($thread))->toBe('ready');
    Queue::assertNothingPushed();
});

it('runs cold_start again once a turn has forgotten the failure', function () {
    $thread = previewSandboxThread();
    Queue::fake();
    failColdStart($thread);
    app(ThreadPreviewDevServer::class)->forgetState($thread);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('curl: (7) refused', 7);

    expect(app(ThreadPreviewDevServer::class)->ensureStarted($thread))->toBe('starting');
    Queue::assertPushed(StartThreadPreviewJob::class, 1);
});

it('redacts the log tail and caps it at 40 lines', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    $lines = array_map(fn (int $number): string => "line {$number}", range(1, 60));
    $lines[59] = 'token sk-ant-abcdefgh12345678';
    queueSandboxOutput(implode("\n", $lines));

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    $tail = app(ThreadPreviewDevServer::class)->logTail($thread);
    expect($tail)->toHaveCount(40)->and($tail[0])->toBe('line 21')->and($tail[39])->toBe('token [redacted]');
});

it('reports no_manifest and runs nothing when the file is missing', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput('', 1);

    expect(app(ThreadPreviewDevServer::class)->ensureStarted($thread))->toBe('no_manifest')
        ->and(sandboxCommands())->toHaveCount(1);
    Queue::assertNothingPushed();
});

it('replaces the cached manifest when the checkout changes preview.yml', function () {
    $thread = previewSandboxThread();
    $devServer = app(ThreadPreviewDevServer::class);
    queueSandboxOutput("port: 80\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    $devServer->refreshManifest($thread);

    queueSandboxOutput("port: 80\nhealth_probe_path: /up\ncold_start: bin/serve\napps:\n  - name: dashboard\n    default: true\n  - name: api\n");
    $devServer->refreshManifest($thread);

    expect(array_map(fn ($app) => $app->name, $devServer->cachedManifest($thread)->apps))->toBe(['dashboard', 'api']);

    queueSandboxOutput('cat: .yak/preview.yml: No such file or directory', 1);
    $devServer->refreshManifest($thread);

    expect($devServer->cachedManifest($thread))->toBeNull();
});

it('starts the dev server after a turn that left changes', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 2]);
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('curl: (7) refused', 7);

    app(ThreadPreviewDevServer::class)->warmAfterTurn($thread);

    Queue::assertPushed(StartThreadPreviewJob::class, 1);
    expect(app(ThreadPreviewDevServer::class)->isStarting($thread))->toBeTrue();
});

it('leaves the dev server alone after a turn with no changes', function () {
    Queue::fake();
    $thread = previewSandboxThread();

    app(ThreadPreviewDevServer::class)->warmAfterTurn($thread);

    Queue::assertNothingPushed();
    expect(sandboxCommands())->toBe([]);
});

it('reads an idea after every turn, and remembers whether it has an app', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    $thread->forceFill(['is_idea' => true])->save();

    queueSandboxOutput('cat: .yak/preview.yml: No such file or directory', 1);
    app(ThreadPreviewDevServer::class)->warmAfterTurn($thread);
    expect($thread->fresh()->has_preview_app)->toBeFalse();

    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('curl: (7) refused', 7);
    app(ThreadPreviewDevServer::class)->warmAfterTurn($thread);
    expect($thread->fresh()->has_preview_app)->toBeTrue();
    Queue::assertPushed(StartThreadPreviewJob::class, 1);
});

it('does not rerun a failing cold_start when a turn ends', function () {
    Queue::fake();
    $thread = previewSandboxThread();
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 1]);
    queueHealthyPreview();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('curl: (7) refused', 7);
    app(ThreadPreviewDevServer::class)->ensureStarted($thread);
    Cache::put("thread-preview:state:{$thread->id}", 'failing');
    Cache::forget("thread-preview:starting:{$thread->id}");
    Queue::assertNothingPushed();

    app(ThreadPreviewDevServer::class)->warmAfterTurn($thread);

    Queue::assertNothingPushed();
});

it('swallows a failure while warming so the turn still finishes', function () {
    $thread = previewSandboxThread();
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'files_count' => 1]);
    queueSandboxOutput('', 1);

    app(ThreadPreviewDevServer::class)->warmAfterTurn($thread);

    expect(app(ThreadPreviewDevServer::class)->state($thread))->not->toBe('ready');
});

it('pauses the sandbox once the cold start settles, and not while it runs', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    Cache::put("thread-preview:starting:{$thread->id}", true, 300);

    app(ThreadSandbox::class)->pauseIfIdle($thread);
    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);

    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput('');
    (new StartThreadPreviewJob($thread))->handle(app(ThreadPreviewDevServer::class), app(ThreadSandbox::class));

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Paused);
});

it('removes the stored test keys from the log tail when the manifest names a test key', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\napi:\n  test_keys:\n    - {label: Key, command: make, in: query, name: k}\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput("GET /orders?k=secret%2Fvalue-123 200\nGET /x?k=secret/value-123");
    queueSandboxOutput(base64_encode('secret/value-123') . "\n");

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(app(ThreadPreviewDevServer::class)->logTail($thread))->toBe(['GET /orders?k=[redacted] 200', 'GET /x?k=[redacted]']);
});

it('replaces the log tail with one line when the stored test keys cannot be read', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\napi:\n  test_keys:\n    - {label: Key, command: make, in: query, name: k}\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput('GET /x?k=secret-value-123');
    queueSandboxOutput('', 1);

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(app(ThreadPreviewDevServer::class)->logTail($thread))->toBe(['The log is not shown: the test keys could not be read to hide them.']);
});

it('removes stored test keys from the log of a manifest that names none', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput('GET /x?k=left-over-key-123 200');
    queueSandboxOutput(base64_encode('left-over-key-123') . "\n");

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(app(ThreadPreviewDevServer::class)->logTail($thread))->toBe(['GET /x?k=[redacted] 200']);
});

it('removes a stored key before the general patterns can take a piece of it', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    $key = 'my-sk-ant-abcdefgh12345678.rest-of-key';
    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\napi:\n  test_keys:\n    - {label: Key, command: make, in: query, name: k}\n");
    queueSandboxOutput('');
    queueSandboxOutput('');
    queueSandboxOutput("GET /x?k={$key} 200");
    queueSandboxOutput(base64_encode($key) . "\n");

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(app(ThreadPreviewDevServer::class)->logTail($thread))->toBe(['GET /x?k=[redacted] 200']);
});

it('skips a cold start whose sandbox was paused before the job ran, so the next open starts it again', function () {
    $thread = previewSandboxThread(['sandbox_state' => ThreadSandboxState::Paused]);
    Cache::put("thread-preview:starting:{$thread->id}", true, 300);
    Cache::put("thread-preview:state:{$thread->id}", 'failing', 300);

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(sandboxCommands())->toBe([])
        ->and(app(ThreadPreviewDevServer::class)->isStarting($thread))->toBeFalse()
        ->and(app(ThreadPreviewDevServer::class)->state($thread))->toBe('starting');
});

it('ends a cold start quietly when the sandbox is frozen under it', function () {
    $thread = previewSandboxThread();
    Cache::put("thread-preview:starting:{$thread->id}", true, 300);
    app(SandboxManager::class)->queueExecResult(SandboxCommandFailed::for('exec', Process::result(errorOutput: 'Error: Instance is frozen', exitCode: 1)));

    app(ThreadPreviewDevServer::class)->runColdStart($thread);

    expect(app(ThreadPreviewDevServer::class)->isStarting($thread))->toBeFalse()
        ->and(app(ThreadPreviewDevServer::class)->state($thread))->toBe('starting');
});

it('still reports a sandbox failure that is not a pause', function () {
    $thread = previewSandboxThread();
    app(SandboxManager::class)->queueExecResult(SandboxCommandFailed::for('exec', Process::result(errorOutput: 'Error: websocket: close 1006', exitCode: 1)));

    app(ThreadPreviewDevServer::class)->runColdStart($thread);
})->throws(SandboxCommandFailed::class);
