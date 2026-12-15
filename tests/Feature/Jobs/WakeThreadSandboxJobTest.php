<?php

use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\PushRightNotTaken;
use App\Jobs\RefreshGitHubKeysJob;
use App\Jobs\WakeThreadSandboxJob;
use App\Models\GithubKeySync;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ssh\GitHubKeyDirectory;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Http;

it('wakes a paused sandbox in the job', function () {
    $thread = Thread::factory()->paused()->create();

    expect(WakeThreadSandboxJob::isAwake($thread))->toBeFalse();

    (new WakeThreadSandboxJob($thread->id))->handle(app(ThreadSandbox::class));

    expect($thread->fresh()->sandbox_state)->toBe(ThreadSandboxState::Running)
        ->and(WakeThreadSandboxJob::isAwake($thread->fresh()))->toBeTrue();
});

it('counts a running sandbox as awake unless it needs a restart or a failed restore', function () {
    $running = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);

    expect(WakeThreadSandboxJob::isAwake($running))->toBeTrue()
        ->and(WakeThreadSandboxJob::isAwake(tap($running)->forceFill(['needs_sandbox_restart' => true])))->toBeFalse()
        ->and(WakeThreadSandboxJob::isAwake(Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'blocked_reason' => ThreadBlockReason::RestoreFailed])))->toBeFalse();
});

it('keeps a push right refusal for the next request instead of failing', function () {
    $thread = Thread::factory()->paused()->create();
    $sandbox = Mockery::mock(ThreadSandbox::class);
    $sandbox->shouldReceive('ensureAwake')->andThrow(new PushRightNotTaken);

    (new WakeThreadSandboxJob($thread->id))->handle($sandbox);

    expect(WakeThreadSandboxJob::takeRefusal($thread))->toBe(PushRightNotTaken::CODE)
        ->and(WakeThreadSandboxJob::takeRefusal($thread))->toBeNull();
});

it('reads the GitHub keys of a person once per freshness window', function () {
    config()->set('yak.ssh.github_ttl_seconds', 3600);
    $user = User::factory()->create(['github_id' => 4242]);
    Http::fake([
        'api.github.com/user/4242' => Http::response(['login' => 'octo']),
        'github.com/octo.keys' => Http::response(''),
    ]);

    (new RefreshGitHubKeysJob($user->id))->handle(app(GitHubKeyDirectory::class));
    (new RefreshGitHubKeysJob($user->id))->handle(app(GitHubKeyDirectory::class));

    expect(GithubKeySync::query()->find($user->id)->github_login)->toBe('octo');
    Http::assertSentCount(2);
});
