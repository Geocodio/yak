<?php

use App\Enums\GitHubVisibility;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\TurnFailed;
use App\Jobs\InstallThreadGhTokenJob;
use App\Jobs\RetirePersonGhTokensJob;
use App\Jobs\RevokeGitHubGrantJob;
use App\Jobs\SpreadPersonGhTokenJob;
use App\Jobs\Threads\EndLostSandboxTokensJob;
use App\Listeners\DispatchAfterTurnWork;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Ssh\ShellGitHubCredentials;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadDeleter;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

/**
 * Sandboxes that keep their gh token file (`files`, by container), and a GitHub that mints a gh token named after the
 * access it was asked for and hands out the next user token on each refresh.
 */
beforeEach(function () {
    $privateKey = testRsaKey();
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $privateKey, 'installation_id' => 42] + (array) config('yak.channels.github'));
    config(['services.github.client_id' => 'client-id', 'services.github.client_secret' => 'client-secret']);
    Cache::flush();
    Queue::fake();
    $world = $this->world = (object) ['files' => [], 'isSandboxStuck' => false, 'refreshes' => [], 'isRefreshDown' => false, 'isRefreshRefused' => false, 'isMintDown' => false, 'revokedTokens' => [], 'revokeStatus' => 204, 'nextTokens' => ['ghu_b', 'ghu_c', 'ghu_d'], 'tokenRequests' => [], 'isShellUserReady' => true, 'isShellSetupFailing' => false];

    Http::fake(function (Request $request) use ($world) {
        if ($request->method() === 'DELETE' && str_ends_with($request->url(), '/token')) {
            $world->revokedTokens[] = $request['access_token'] ?? substr($request->header('Authorization')[0], 7);

            return Http::response(null, $world->revokeStatus);
        }

        if (str_contains($request->url(), 'login/oauth/access_token')) {
            $world->refreshes[] = $request['refresh_token'];

            if ($world->isRefreshDown) {
                return Http::response('', 503);
            }

            if ($world->isRefreshRefused) {
                return Http::response(['error' => 'bad_refresh_token']);
            }

            return Http::response(['access_token' => array_shift($world->nextTokens), 'refresh_token' => 'ghr_next', 'expires_in' => 28800, 'refresh_token_expires_in' => 15897600]);
        }

        if (str_contains($request->url(), '/installation/repositories')) {
            return Http::response(['total_count' => 1, 'repositories' => [['id' => 1, 'full_name' => 'acme/app', 'name' => 'app', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/app.git', 'private' => true]]]);
        }

        if (! str_ends_with($request->url(), '/access_tokens')) {
            return Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'issues' => 'write', 'pull_requests' => 'write', 'actions' => 'write']]);
        }

        if (! isset($request['repositories'])) {
            return Http::response(['token' => 'installation', 'expires_at' => now()->addHour()->toIso8601String()], 201);
        }

        if ($world->isMintDown) {
            return Http::response('', 500);
        }

        $world->tokenRequests[] = $request['permissions'];
        $token = ($request['permissions']['issues'] ?? '') === 'write' ? 'ghs_bot' : (($request['permissions']['contents'] ?? '') === 'write' ? 'ghs_git' : 'ghs_read');

        return Http::response(['token' => $token, 'repository_selection' => 'selected', 'repositories' => [['name' => 'app']], 'permissions' => $request['permissions']], 201);
    });

    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('exec')->andReturnUsing(function (Thread $thread, array $command, ?string $stdin = null) use ($world) {
        if ($world->isSandboxStuck) {
            return Process::result(exitCode: 1);
        }

        if ($command === ['test', '-e', SandboxShellUser::MARKER]) {
            return Process::result(exitCode: $world->isShellUserReady ? 0 : 1);
        }

        if ($command[0] === 'sh' && str_contains((string) ($command[2] ?? ''), 'base64 -d')) {
            return $world->isShellSetupFailing ? Process::result('', 'E: failed', 100) : Process::result();
        }

        if (end($command) === '/home/yak/.config/yak/gh-token') {
            $command[0] === 'rm' ? $world->files[$thread->sandbox_container] = null : $world->files[$thread->sandbox_container] = $stdin;
        }

        return Process::result();
    });
    app()->instance(SandboxManager::class, $sandboxes);
    $sandboxes->shouldReceive('containerName')->andReturnUsing(fn (Thread $thread): string => $thread->sandbox_container);
    $this->wrappers = [];
    $this->mock(IncusSandboxManager::class)->shouldReceive('installGhWrapper')->andReturnUsing(fn (string $container) => $this->wrappers[] = $container);

    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $this->jane = personGhLinkedUser('ghu_a');
});

function personGhLinkedUser(string $token, array $attributes = []): User
{
    return User::factory()->withGitHub(random_int(1000, 999999))->create($attributes + [
        'github_access_token' => $token,
        'github_refresh_token' => 'ghr_old',
        'github_access_token_expires_at' => now()->addHour(),
        'github_refresh_token_expires_at' => now()->addMonths(5),
    ]);
}

function personGhThread(string $container = 'box'): Thread
{
    return Thread::factory()->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => $container]);
}

/** Starts a running turn on the thread that works for the user (or for nobody when the user is null). */
function personGhTurn(Thread $thread, ?User $user, string $source = 'thread'): TaskRun
{
    [, $task] = [null, YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app'])];
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => $source, 'author_user_id' => $user?->id, 'author_name' => $user?->name]);

    return $run;
}

function personGhEndTurn(TaskRun $run): void
{
    $run->update(['turn_state' => TurnState::Completed]);
}

it('a person turn writes the person\'s stored token', function () {
    $thread = personGhThread();
    personGhTurn($thread, $this->jane);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->files['box'])->toBe('ghu_a')
        ->and($this->world->refreshes)->toBe([])
        ->and($this->wrappers)->toBe(['box']);
});

it('a person turn writes no token into a sandbox whose old shells are not locked out yet', function () {
    $thread = personGhThread();
    personGhTurn($thread, $this->jane);
    $this->world->isShellUserReady = false;
    $this->world->isShellSetupFailing = true;
    $this->world->files['box'] = 'stale';

    expect(fn () => app(ThreadGitHubCredentials::class)->install($thread))->toThrow(RuntimeException::class);
    expect($this->world->files['box'])->toBeNull();
});

it('a person turn prepares an unprepared sandbox first and then writes the token', function () {
    $thread = personGhThread();
    personGhTurn($thread, $this->jane);
    $this->world->isShellUserReady = false;

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->files['box'])->toBe('ghu_a');
});

it('a bot turn writes the installation token as today', function () {
    $thread = personGhThread();
    personGhTurn($thread, null, 'system');

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->files['box'])->toBe('ghs_bot')
        ->and($this->wrappers)->toBe([]);
});

it('an unlinked person\'s turn writes a read-only installation token', function () {
    $thread = personGhThread();
    $nobody = User::factory()->create();
    $nobody->forceFill(['github_id' => null, 'github_access_token' => null])->save();
    personGhTurn($thread, $nobody);

    app(ThreadGitHubCredentials::class)->install($thread);

    $readOnly = ['actions' => 'read', 'contents' => 'read', 'issues' => 'read', 'metadata' => 'read', 'pull_requests' => 'read'];
    expect($this->world->files['box'])->toBe('ghs_read')
        ->and($this->world->tokenRequests)->toContain($readOnly)
        ->and(collect($this->world->tokenRequests)->contains(fn (array $permissions): bool => ($permissions['issues'] ?? '') === 'write'))->toBeFalse();
});

it('a person whose token cannot be renewed gets read-only', function () {
    $user = personGhLinkedUser('ghu_expired', ['github_access_token_expires_at' => now()->subMinute()]);
    $thread = personGhThread();
    personGhTurn($thread, $user);
    $this->world->nextTokens = [];
    Http::fake([
        'github.com/login/oauth/access_token' => Http::response(['error' => 'bad_refresh_token']),
        '*' => fn (Request $request) => str_contains($request->url(), '/installation/repositories')
            ? Http::response(['total_count' => 1, 'repositories' => [['id' => 1, 'full_name' => 'acme/app', 'name' => 'app', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/app.git', 'private' => true]]])
            : (str_ends_with($request->url(), '/access_tokens')
                ? Http::response(['token' => 'ghs_read', 'repository_selection' => 'selected', 'repositories' => [['name' => 'app']], 'permissions' => $request['permissions']], 201)
                : Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'issues' => 'write']])),
    ]);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->files['box'])->toBe('ghs_read');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/access_tokens') && ($request['permissions']['issues'] ?? null) === 'read');
});

it('a thread that lost private access gets no gh token on a person turn', function () {
    $thread = personGhThread();
    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => GitHubVisibility::Public]);
    personGhTurn($thread, $this->jane);
    $this->world->files['box'] = 'stale';

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->files['box'])->toBeNull();
});

it('a person turn on a public-limited thread still gets the person\'s token', function () {
    $thread = personGhThread();
    $thread->forceFill(['has_public_repo_limits' => true])->save();
    personGhTurn($thread, $this->jane);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->files['box'])->toBe('ghu_a');
});

it('a person turn on a thread whose push is held back gets the read-only token, never the person\'s', function () {
    $thread = personGhThread();
    $thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
    personGhTurn($thread, $this->jane);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->files['box'])->toBe('ghs_read')
        ->and($this->wrappers)->toBe([]);
});

it('the end of the turn rewrites the bot token and rotates the person token', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);

    personGhEndTurn($run);
    $credentials->refresh($thread);
    $credentials->retirePersonTokens($thread);

    expect($this->world->files['box'])->toBe('ghs_bot')
        ->and($this->world->refreshes)->toBe(['ghr_old'])
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_b');
});

it('rotates the person token on a rewrite even when the sandbox cannot be written', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    app(ThreadGitHubCredentials::class)->install($thread);
    personGhEndTurn($run);
    $this->world->isSandboxStuck = true;

    expect(fn () => app(ThreadGitHubCredentials::class)->refresh($thread))->toThrow(RuntimeException::class);

    expect($this->world->refreshes)->toBe(['ghr_old'])
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_b');
});

it('renew rewrites the file when the identity changes from person to bot', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    Cache::put("thread-git-token-fresh:{$thread->id}", (new ReflectionMethod($credentials, 'preparedFor'))->invoke($credentials, $thread), 3600);
    expect($credentials->isCurrent($thread))->toBeTrue();

    personGhEndTurn($run);

    expect($credentials->isCurrent($thread))->toBeFalse();
    $credentials->renew($thread);
    expect($this->world->files['box'])->toBe('ghs_bot');
});

it('a person token stays when a queued next turn of the same person is active', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    personGhEndTurn($run);
    personGhTurn($thread, $this->jane);

    $credentials->retirePersonTokens($thread);

    expect($this->world->refreshes)->toBe([])
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_a');
});

it('revokes the exact token when the refresh is refused, then drops it from the list', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    personGhEndTurn($run);
    $this->world->isRefreshRefused = true;

    $credentials->retirePersonTokens($thread);

    expect($this->world->revokedTokens)->toBe(['ghu_a'])
        ->and(Cache::get("thread-gh-person-tokens:{$thread->id}"))->toBe([]);
    Queue::assertNotPushed(RetirePersonGhTokensJob::class);
});

it('revokes the sandbox token of a person who linked GitHub again', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    personGhEndTurn($run);
    $this->jane->forceFill(['github_access_token' => 'ghu_relinked'])->save();

    $credentials->retirePersonTokens($thread);

    expect($this->world->revokedTokens)->toBe(['ghu_a'])
        ->and($this->world->refreshes)->toBe([])
        ->and(Cache::get("thread-gh-person-tokens:{$thread->id}"))->toBe([]);
});

it('keeps a token GitHub answered 422 to and queues a retry, and drops one it answered 404 to', function (int $status, bool $isRetired) {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    personGhEndTurn($run);
    $this->jane->forceFill(['github_access_token' => 'ghu_relinked'])->save();
    $this->world->revokeStatus = $status;

    $credentials->retirePersonTokens($thread);

    expect(Cache::get("thread-gh-person-tokens:{$thread->id}"))->toHaveCount($isRetired ? 0 : 1);
    $isRetired ? Queue::assertNotPushed(RetirePersonGhTokensJob::class) : Queue::assertPushed(RetirePersonGhTokensJob::class);
})->with([[422, false], [404, true]]);

it('keeps the token on the list and queues a retry when the lock times out', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    personGhEndTurn($run);
    $heldElsewhere = Cache::lock("github-user-token:{$this->jane->id}", 60);
    expect($heldElsewhere->get())->toBeTrue();

    $credentials->retirePersonTokens($thread);

    expect($this->world->refreshes)->toBe([])
        ->and(Cache::get("thread-gh-person-tokens:{$thread->id}"))->toHaveCount(1);
    Queue::assertPushed(RetirePersonGhTokensJob::class);
    $heldElsewhere->release();
});

it('ending one person turn moves the person\'s other sandbox to the new token', function () {
    $x = personGhThread('box-x');
    $y = personGhThread('box-y');
    $runX = personGhTurn($x, $this->jane);
    personGhTurn($y, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($x);
    $credentials->install($y);
    expect($this->world->files)->toBe(['box-x' => 'ghu_a', 'box-y' => 'ghu_a']);

    personGhEndTurn($runX);
    $credentials->refresh($x);
    $credentials->retirePersonTokens($x);
    Queue::assertPushed(SpreadPersonGhTokenJob::class, fn (SpreadPersonGhTokenJob $job): bool => $job->userId === $this->jane->id);
    app()->call([new SpreadPersonGhTokenJob($this->jane->id), 'handle']);
    Queue::pushed(InstallThreadGhTokenJob::class)->each(fn (InstallThreadGhTokenJob $job) => app()->call([$job, 'handle']));

    expect($this->world->refreshes)->toBe(['ghr_old'])
        ->and($this->world->files['box-x'])->toBe('ghs_bot')
        ->and($this->world->files['box-y'])->toBe('ghu_b')
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_b');
});

it('a sub-thread sharing the sandbox uses the holder\'s identity', function () {
    $holder = personGhThread();
    personGhTurn($holder, $this->jane);
    $child = Thread::factory()->child($holder)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
    expect($child->sharesParentSandbox())->toBeTrue();

    app(ThreadGitHubCredentials::class)->install($child);

    expect($this->world->files['box'])->toBe('ghu_a');
});

it('retries retiring a token that could not be rotated', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    personGhEndTurn($run);
    $this->world->isRefreshDown = true;

    $credentials->retirePersonTokens($thread);

    Queue::assertPushed(RetirePersonGhTokensJob::class, fn (RetirePersonGhTokensJob $job): bool => $job->threadId === $thread->id);
    expect(fn () => app()->call([new RetirePersonGhTokensJob($thread->id), 'handle']))->toThrow(RuntimeException::class);
});

it('disconnecting GitHub makes no call to GitHub and queues the revocation', function () {
    $thread = personGhThread();
    personGhTurn($thread, $this->jane);
    app(ThreadGitHubCredentials::class)->install($thread);
    Http::preventStrayRequests();
    Http::fake();

    $this->actingAs($this->jane)->delete(route('settings.github.disconnect'))->assertRedirect();

    Http::assertNothingSent();
    Queue::assertPushed(RevokeGitHubGrantJob::class, fn (RevokeGitHubGrantJob $job): bool => $job->accessToken === 'ghu_a' && $job->refreshToken === 'ghr_old');
});

it('the revocation job revokes the grant and moves the person\'s sandboxes to read-only', function () {
    $thread = personGhThread();
    personGhTurn($thread, $this->jane);
    app(ThreadGitHubCredentials::class)->install($thread);
    $this->jane->forceFill(['github_id' => null, 'github_access_token' => null, 'github_refresh_token' => null])->save();
    Http::swap(new Factory);
    Http::fake(['api.github.com/applications/*/grant' => Http::response(null, 204)]);

    app()->call([new RevokeGitHubGrantJob($this->jane->id, 'ghu_a', 'ghr_old'), 'handle']);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/grant') && $request['access_token'] === 'ghu_a');
    Http::assertSentCount(1);
    Queue::assertPushed(InstallThreadGhTokenJob::class, fn (InstallThreadGhTokenJob $job): bool => $job->threadId === $thread->id);
});

it('the revocation job trades the refresh token for a new access token when the first one is unknown', function () {
    $this->jane->forceFill(['github_id' => null])->save();
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/applications/*/grant' => Http::sequence()->push(null, 404)->push(null, 204),
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_fresh', 'refresh_token' => 'ghr_next']),
    ]);

    app()->call([new RevokeGitHubGrantJob($this->jane->id, 'ghu_expired', 'ghr_old'), 'handle']);

    $deleted = Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE')->map(fn (array $pair) => $pair[0]['access_token'])->values()->all();
    expect($deleted)->toBe(['ghu_expired', 'ghu_fresh']);
});

it('the revocation job counts a refused refresh as done and a GitHub outage as a retry', function () {
    $this->jane->forceFill(['github_id' => null])->save();
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/applications/*/grant' => Http::response(null, 404),
        'github.com/login/oauth/access_token' => Http::response(['error' => 'bad_refresh_token']),
    ]);
    app()->call([new RevokeGitHubGrantJob($this->jane->id, 'ghu_expired', 'ghr_old'), 'handle']);
    Http::assertSentCount(2);

    Http::swap(new Factory);
    Http::fake(['api.github.com/applications/*/grant' => Http::response(null, 502)]);
    expect(fn () => app()->call([new RevokeGitHubGrantJob($this->jane->id, 'ghu_a', 'ghr_old'), 'handle']))->toThrow(RequestException::class);
});

it('the revocation job retries when the refresh trade answers with an unknown error', function () {
    $this->jane->forceFill(['github_id' => null])->save();
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/applications/*/grant' => Http::response(null, 404),
        'github.com/login/oauth/access_token' => Http::response(['error' => 'incorrect_client_credentials']),
    ]);

    expect(fn () => app()->call([new RevokeGitHubGrantJob($this->jane->id, 'ghu_expired', 'ghr_old'), 'handle']))->toThrow(RuntimeException::class);
});

it('a failed second delete carries the new token pair in a new job', function () {
    $this->jane->forceFill(['github_id' => null])->save();
    Http::swap(new Factory);
    Http::fake([
        'api.github.com/applications/*/grant' => Http::sequence()->push(null, 404)->push(null, 502),
        'github.com/login/oauth/access_token' => Http::response(['access_token' => 'ghu_fresh', 'refresh_token' => 'ghr_next']),
    ]);

    app()->call([new RevokeGitHubGrantJob($this->jane->id, 'ghu_expired', 'ghr_old'), 'handle']);

    Queue::assertPushed(RevokeGitHubGrantJob::class, fn (RevokeGitHubGrantJob $job): bool => $job->accessToken === 'ghu_fresh' && $job->refreshToken === 'ghr_next');
});

it('an interrupted person turn ends the token through the listener and the next turn writes it again', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    expect($credentials->isCurrent($thread))->toBeTrue();

    $run->update(['turn_state' => TurnState::Interrupted]);
    app(DispatchAfterTurnWork::class)->handle(new TurnFailed($run->refresh()));
    Queue::assertPushed(RetirePersonGhTokensJob::class, fn (RetirePersonGhTokensJob $job): bool => $job->threadId === $thread->id);
    app()->call([new RetirePersonGhTokensJob($thread->id), 'handle']);

    expect($this->world->refreshes)->toBe(['ghr_old'])
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_b')
        ->and($credentials->isCurrent($thread))->toBeFalse();

    personGhTurn($thread, $this->jane);
    $credentials->renew($thread);

    expect($this->world->files['box'])->toBe('ghu_b');
});

it('a failed rewrite after an identity change leaves no file and no freshness marker', function () {
    $thread = personGhThread();
    $run = personGhTurn($thread, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);
    personGhEndTurn($run);
    $this->world->isSandboxStuck = true;

    $credentials->ensureFresh($thread);

    expect($credentials->isCurrent($thread))->toBeFalse();
    $this->world->isSandboxStuck = false;
    $credentials->ensureFresh($thread);
    expect($this->world->files['box'])->toBe('ghs_bot');
});

it('removes the gh file before minting for an unlinked person, so the first write never leaves the bot write token', function () {
    $thread = personGhThread();
    $this->world->files['box'] = 'ghs_bot';
    $unlinked = User::factory()->create(['github_id' => null, 'github_access_token' => null]);
    personGhTurn($thread, $unlinked);
    $this->world->isMintDown = true;

    app(ThreadGitHubCredentials::class)->ensureFresh($thread);

    expect($this->world->files['box'])->toBeNull();
});

it('the revocation job revokes only its own token when the person linked again', function () {
    Http::swap(new Factory);
    Http::fake(['api.github.com/applications/*/token' => Http::response(null, 204), 'api.github.com/applications/*/grant' => Http::response(null, 204)]);

    app()->call([new RevokeGitHubGrantJob($this->jane->id, 'ghu_old', 'ghr_old'), 'handle']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/token') && $request['access_token'] === 'ghu_old');
});

it('ends the person token of a thread that is deleted during its turn, and tries again while GitHub is away', function () {
    $thread = personGhThread();
    personGhTurn($thread, $this->jane);
    app(ThreadGitHubCredentials::class)->install($thread);

    app(ThreadDeleter::class)->delete($thread);

    Queue::assertPushed(RetirePersonGhTokensJob::class, fn (RetirePersonGhTokensJob $job): bool => $job->threadId === $thread->id);
    expect(Thread::query()->whereKey($thread->id)->exists())->toBeFalse();

    $this->world->isRefreshDown = true;
    expect(fn () => app()->call([new RetirePersonGhTokensJob($thread->id), 'handle']))->toThrow(RuntimeException::class);

    $this->world->isRefreshDown = false;
    app()->call([new RetirePersonGhTokensJob($thread->id), 'handle']);
    expect($this->jane->refresh()->github_access_token)->toBe('ghu_b');
});

describe('a sandbox that is given up', function (): void {
    /** The rebuilt sandbox of the thread, which gets its tokens. */
    function personGhRebuild(Thread $thread): Thread
    {
        $thread->forceFill(['sandbox_container' => 'new-box'])->save();
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);

        return $thread;
    }

    it('ends the token of a person whose turn is still active, and the new sandbox gets the next one', function () {
        $thread = personGhThread();
        personGhTurn($thread, $this->jane);
        app(ThreadGitHubCredentials::class)->install($thread);
        expect($this->world->files['box'])->toBe('ghu_a');

        app(ThreadGitHubCredentials::class)->leaveSandbox($thread, [$thread->id]);

        expect($this->world->refreshes)->toBe(['ghr_old'])
            ->and($this->jane->fresh()->github_access_token)->toBe('ghu_b');
        Queue::assertNotPushed(EndLostSandboxTokensJob::class);

        personGhRebuild($thread);
        expect($this->world->files['new-box'])->toBe('ghu_b');
    });

    it('starts the new sandbox without a token that GitHub did not end, and a job ends it during the turn', function () {
        $thread = personGhThread();
        personGhTurn($thread, $this->jane);
        app(ThreadGitHubCredentials::class)->install($thread);
        $this->world->isRefreshDown = true;

        app(ThreadGitHubCredentials::class)->leaveSandbox($thread, [$thread->id]);
        personGhRebuild($thread);

        expect($this->world->files['new-box'])->toBe('ghs_read');
        $job = Queue::pushed(EndLostSandboxTokensJob::class)->sole();
        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);

        $this->world->isRefreshDown = false;
        app()->call([$job, 'handle']);
        expect($this->jane->fresh()->github_access_token)->toBe('ghu_b');

        // The marker is not set, so the next check writes the token of the person.
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);
        expect($this->world->files['new-box'])->toBe('ghu_b');
    });

    it('rotates the token itself when the new sandbox is there before the job', function () {
        $thread = personGhThread();
        personGhTurn($thread, $this->jane);
        app(ThreadGitHubCredentials::class)->install($thread);
        $this->world->isRefreshDown = true;
        app(ThreadGitHubCredentials::class)->leaveSandbox($thread, [$thread->id]);
        $this->world->isRefreshDown = false;

        personGhRebuild($thread);

        expect($this->world->files['new-box'])->toBe('ghu_b');
    });

    it('ends the tokens of the shells in it, also when a turn of the same person is active', function () {
        $thread = personGhThread();
        personGhTurn($thread, $this->jane);
        app(ShellGitHubCredentials::class)->place($this->jane, $thread);

        app(ThreadGitHubCredentials::class)->leaveSandbox($thread, [$thread->id]);

        expect($this->jane->fresh()->github_access_token)->toBe('ghu_b')
            ->and(app(ShellGitHubCredentials::class)->threadsHoldingTokenOf($this->jane->id))->toBe([]);
    });

    it('writes no token for it when it went while the token was made', function () {
        $thread = personGhThread();
        Event::listen(ResponseReceived::class, function (ResponseReceived $event) use ($thread): void {
            if (str_ends_with($event->request->url(), '/access_tokens') && isset($event->request['repositories'])) {
                Thread::query()->whereKey($thread->id)->update(['sandbox_container' => 'new-box', 'sandbox_host' => 'runner-2']);
            }
        });

        expect(fn () => app(ThreadGitHubCredentials::class)->install($thread))->toThrow(RuntimeException::class, 'left the sandbox');

        expect($this->world->files)->toBe([])
            ->and(count($this->world->tokenRequests))->toBe(1);
    });
});
