<?php

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\EvictionReason;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\PushRightNotTaken;
use App\Jobs\Threads\StartThreadPreviewJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\TerminalSessions;
use App\Services\Ssh\TerminalTokens;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

require_once __DIR__ . '/../../Support/ThreadPreviewHelpers.php';

const SESSIONS_ORIGIN = 'https://yak.example.test';

beforeEach(function () {
    shellsReadyForNewThreads();
    config()->set('app.url', SESSIONS_ORIGIN);
    config()->set('yak.ssh.terminal_ws_url', 'wss://yak.example.test/terminal/ws');
});

function sessions(): TerminalSessions
{
    return app(TerminalSessions::class);
}

it('opens a shell in an awake sandbox', function () {
    $thread = Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $user = User::factory()->create();

    $result = sessions()->open($user, $thread, SESSIONS_ORIGIN);

    expect($result->outcome)->toBe(TerminalSessionResult::READY)
        ->and($result->url)->toBe('wss://yak.example.test/terminal/ws?token=' . $result->token);
    expect(app(TerminalTokens::class)->redeem($result->token, SESSIONS_ORIGIN))->not->toBeNull();
    expect(app(TerminalTokens::class)->redeem($result->token, SESSIONS_ORIGIN))->toBeNull();
});

it('refuses a foreign origin before anything else', function () {

    $result = sessions()->open(User::factory()->create(), Thread::factory()->paused()->create(), 'https://other.example.test');

    expect($result->outcome)->toBe(TerminalSessionResult::REFUSED)->and($result->refusal)->toBe('origin_not_allowed');
});

it('maps every denial to its code', function (string $code, Closure $make) {
    [$user, $thread] = $make();

    $result = sessions()->open($user, $thread, SESSIONS_ORIGIN);

    expect($result->outcome)->toBe(TerminalSessionResult::REFUSED)->and($result->refusal)->toBe($code);
})->with([
    'not_found for a person a private thread is not shared with' => ['not_found', fn () => [User::factory()->create(), Thread::factory()->paused()->private()->create()]],
    'thread_closed' => ['thread_closed', fn () => [User::factory()->create(), Thread::factory()->paused()->closed()->create()]],
    'thread_owned_by_device' => ['thread_owned_by_device', fn () => [User::factory()->create(), Thread::factory()->ownedByDevice()->create()]],
    'sandbox_destroyed' => ['sandbox_destroyed', fn () => [User::factory()->create(), Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed])]],
    'no_sandbox' => ['no_sandbox', fn () => [User::factory()->create(), Thread::factory()->create(['sandbox_state' => ThreadSandboxState::None])]],
]);

it('waits while a restore is queued', function () {
    $destroyed = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'restore_requested_at' => now()]);
    $failed = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'blocked_reason' => ThreadBlockReason::RestoreFailed, 'restore_requested_at' => now()]);

    foreach ([$destroyed, $failed] as $thread) {
        $result = sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN, false);

        expect($result->outcome)->toBe(TerminalSessionResult::WAITING)->and($result->limit)->toBeNull()->and($result->restoring)->toBeTrue();
    }
});

it('names the slot a queued restore waits for', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'restore_requested_at' => now(), 'blocked_reason' => ThreadBlockReason::WaitingForSandbox]);
    $capacity = Mockery::mock(SandboxCapacity::class);
    $capacity->shouldReceive('needsEviction')->andReturn(EvictionReason::PersonShare);
    app()->instance(SandboxCapacity::class, $capacity);

    $result = sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN);

    expect($result->limit)->toBe('person_share')->and($result->restoring)->toBeTrue();
});

it('treats an expired guard as no restore', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'restore_requested_at' => now()->subMinutes(31)]);

    expect(sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN)->refusal)->toBe('sandbox_destroyed');
});

it('reports a failed restore without rebuilding inline', function (ThreadSandboxState $state) {
    $thread = Thread::factory()->create(['sandbox_state' => $state, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);

    $result = sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN, false);

    expect($result->outcome)->toBe(TerminalSessionResult::RESTORE_FAILED);
})->with([ThreadSandboxState::Destroyed, ThreadSandboxState::None, ThreadSandboxState::Running]);

it('keeps the denial for the web when a restore failed', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Destroyed, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);

    expect(sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN, true)->refusal)->toBe('sandbox_destroyed');
});

it('answers waiting at once and queues the wake for a sleeping sandbox', function (ThreadSandboxState $state) {
    Queue::fake();
    Process::preventStrayProcesses();
    $thread = Thread::factory()->create(['sandbox_state' => $state]);

    $result = sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN);

    expect($result->outcome)->toBe(TerminalSessionResult::WAITING)->and($result->restoring)->toBeFalse()->and($result->limit)->toBeNull()
        ->and(app(SandboxManager::class)->calls)->toBe([]);
    Queue::assertPushed(WakeThreadSandboxJob::class, fn (WakeThreadSandboxJob $job): bool => $job->threadId === $thread->id);
})->with([ThreadSandboxState::Paused, ThreadSandboxState::Stopped]);

it('says restoring while a failed restore is rebuilt for the web', function () {
    Queue::fake();
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'blocked_reason' => ThreadBlockReason::RestoreFailed]);

    $result = sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN);

    expect($result->outcome)->toBe(TerminalSessionResult::WAITING)->and($result->restoring)->toBeTrue();
    Queue::assertPushed(WakeThreadSandboxJob::class);
});

it('names the full cap while waiting for a slot', function (?EvictionReason $reason) {
    Queue::fake();
    $capacity = Mockery::mock(SandboxCapacity::class);
    $capacity->shouldReceive('needsEviction')->andReturn($reason);
    app()->instance(SandboxCapacity::class, $capacity);

    $result = sessions()->open(User::factory()->create(), Thread::factory()->paused()->create(['blocked_reason' => ThreadBlockReason::WaitingForSandbox]), SESSIONS_ORIGIN);

    expect($result->outcome)->toBe(TerminalSessionResult::WAITING)->and($result->limit)->toBe($reason?->value);
})->with([...EvictionReason::cases(), null]);

it('hands a push right refusal from the wake job to the next request, once', function () {
    $thread = Thread::factory()->paused()->create();
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('markSessionOpen');
    $sandbox->shouldReceive('ensureAwake')->once()->andThrow(new PushRightNotTaken);
    app()->instance(ThreadSandbox::class, $sandbox);

    $result = sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN);

    expect($result->outcome)->toBe(TerminalSessionResult::REFUSED)->and($result->refusal)->toBe(PushRightNotTaken::CODE)
        ->and(WakeThreadSandboxJob::takeRefusal($thread))->toBeNull();
});

it('never calls GitHub', function () {
    Http::fake();

    sessions()->open(User::factory()->create(), Thread::factory()->paused()->create(['sandbox_state' => ThreadSandboxState::Running]), SESSIONS_ORIGIN);

    Http::assertNothingSent();
});

it('builds the socket URL from config or the app URL', function () {
    config()->set('yak.ssh.terminal_ws_url', 'wss://terminal.example.test/ws');

    expect(TerminalSessions::socketUrl())->toBe('wss://terminal.example.test/ws');

    config()->set('yak.ssh.terminal_ws_url', '');

    expect(TerminalSessions::socketUrl())->toBe('wss://yak.example.test/terminal/ws');
});

it('keeps the sandbox awake when a cold start settles before the terminal connects', function () {
    Sleep::fake();
    $thread = previewSandboxThread();
    Cache::put("thread-preview:starting:{$thread->id}", true, 300);

    sessions()->open(User::factory()->create(), $thread, SESSIONS_ORIGIN);

    queueSandboxOutput("port: 3000\nhealth_probe_path: /up\ncold_start: bin/serve\n");
    queueSandboxResults(3);
    (new StartThreadPreviewJob($thread))->handle(app(ThreadPreviewDevServer::class), app(ThreadSandbox::class));

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running);
});
