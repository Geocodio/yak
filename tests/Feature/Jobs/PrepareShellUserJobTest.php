<?php

use App\Enums\ThreadSandboxState;
use App\Jobs\PrepareShellUserJob;
use App\Models\Thread;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;

beforeEach(function () {
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
});

it('prepares a running sandbox and heals its workspace', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
    $this->sandboxes->state = ThreadSandboxState::Running;

    (new PrepareShellUserJob($thread->id))->handle($this->sandboxes);

    $commands = array_map(fn (array $call): array => $call['arguments']['command'], $this->sandboxes->calls);
    expect($commands)->toHaveCount(2)
        ->and($commands[0])->toBe(['test', '-e', SandboxShellUser::MARKER])
        ->and($commands[1][2])->toContain(base64_encode(SandboxShellUser::healScript()));
});

it('does nothing for a sandbox that is not running', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Paused]);

    (new PrepareShellUserJob($thread->id))->handle($this->sandboxes);

    expect($this->sandboxes->calls)->toBe([]);
});

it('runs one preparation per thread at a time', function () {
    expect((new PrepareShellUserJob(7))->uniqueId())->toBe('7')
        ->and(SandboxShellUser::healScript())->toContain('flock 9')
        ->and(SandboxShellUser::prepareScript('Yak', 'y@n'))->toContain('flock 9');
});

it('holds its unique lock at least as long as it can run, and that covers both steps', function () {
    $job = new PrepareShellUserJob(1);

    expect($job->uniqueFor)->toBeGreaterThanOrEqual($job->timeout)
        ->and($job->timeout)->toBeGreaterThanOrEqual(900 + 600);
});
