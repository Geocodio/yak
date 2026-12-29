<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\InstallThreadGhTokenJob;
use App\Jobs\RenewRunningSandboxTokensJob;
use App\Models\Thread;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Support\Facades\Queue;

it('queues a renewal only for open threads whose sandbox runs', function () {
    Queue::fake();
    $running = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->closed()->create(['sandbox_state' => ThreadSandboxState::Running]);
    Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Paused]);

    RenewRunningSandboxTokensJob::dispatchForRunningSandboxes();

    Queue::assertPushed(RenewRunningSandboxTokensJob::class, 1);
    Queue::assertPushed(RenewRunningSandboxTokensJob::class, fn (RenewRunningSandboxTokensJob $job): bool => $job->threadId === $running->id && $job->queue === 'yak-deployments');
});

it('mints new tokens for a running sandbox before its marker lapses, and leaves a stopped one alone', function () {
    $running = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $paused = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Paused]);
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('expire')->once()->with(Mockery::on(fn (Thread $thread): bool => $thread->id === $running->id))->ordered();
    $credentials->shouldReceive('ensureFresh')->once()->with(Mockery::on(fn (Thread $thread): bool => $thread->id === $running->id))->ordered();

    (new RenewRunningSandboxTokensJob($running->id))->handle($credentials);
    (new RenewRunningSandboxTokensJob($paused->id))->handle($credentials);
});

it('ends quietly when the server of the sandbox does not answer, and fails for any other reason', function (string $job, string $method) {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('expire');
    $credentials->shouldReceive($method)->twice()->andThrowExceptions([SandboxServerUnreachable::named('runner-1'), new RuntimeException('GitHub is down')]);

    (new $job($thread->id))->handle($credentials);

    expect(fn () => (new $job($thread->id))->handle($credentials))->toThrow(RuntimeException::class, 'GitHub is down');
})->with([[RenewRunningSandboxTokensJob::class, 'ensureFresh'], [InstallThreadGhTokenJob::class, 'install']]);
