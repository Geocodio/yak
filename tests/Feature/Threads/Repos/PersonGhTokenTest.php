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
use App\Services\Ssh\ShellGitHubCredentials;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadDeleter;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/RepoTokenHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->world = repoTokenWorld();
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
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app']);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Do it', 'source' => $source, 'author_user_id' => $user?->id, 'author_name' => $user?->name]);

    return $run;
}

/**
 * A thread whose sandbox holds jane's token after a turn that works for her.
 *
 * @return array{0: Thread, 1: TaskRun, 2: ThreadGitHubCredentials}
 */
function personGhInstalled(User $jane): array
{
    $thread = personGhThread();
    $run = personGhTurn($thread, $jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->install($thread);

    return [$thread, $run, $credentials];
}

function personGhEndTurn(TaskRun $run): void
{
    $run->update(['turn_state' => TurnState::Completed]);
}

function personGhList(Thread $thread): array
{
    return Cache::get("thread-gh-person-tokens:{$thread->id}");
}

it('writes the stored token of the person the turn works for', function () {
    [$thread] = personGhInstalled($this->jane);

    expect($this->world->gh)->toBe(['box' => 'ghu_a'])
        ->and($this->world->refreshes)->toBe([])
        ->and($this->world->wrappers)->toBe(['box']);

    $child = Thread::factory()->child($thread)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
    $this->world->gh = [];
    app(ThreadGitHubCredentials::class)->install($child);

    expect($this->world->gh)->toBe(['box' => 'ghu_a']);
});

it('writes no token into a sandbox whose old shells are not locked out yet', function () {
    $thread = personGhThread();
    personGhTurn($thread, $this->jane);
    $this->world->isShellUserReady = false;
    $this->world->isShellSetupFailing = true;
    $this->world->gh['box'] = 'stale';

    expect(fn () => app(ThreadGitHubCredentials::class)->install($thread))->toThrow(RuntimeException::class);
    expect($this->world->gh)->toBe([]);

    $this->world->isShellSetupFailing = false;
    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->gh)->toBe(['box' => 'ghu_a']);
});

it('writes the token of Yak for a turn of Yak itself', function () {
    $thread = personGhThread();
    personGhTurn($thread, null, 'system');

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->gh['box'])->toBe('ghs_bot')
        ->and($this->world->wrappers)->toBe([]);
});

it('writes a token that only reads for a person without a usable token', function (Closure $person) {
    $thread = personGhThread();
    personGhTurn($thread, $person());
    $this->world->refreshError = 'bad_refresh_token';

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->gh['box'])->toBe('ghs_read')
        ->and($this->world->asked[1]['permissions'])->toBe(['contents' => 'read', 'issues' => 'read', 'metadata' => 'read', 'pull_requests' => 'read'])
        ->and($this->world->asked)->toHaveCount(2);
})->with([
    'never linked GitHub' => [fn (): User => User::factory()->create(['github_id' => null, 'github_access_token' => null])],
    'token cannot be renewed' => [fn (): User => personGhLinkedUser('ghu_expired', ['github_access_token_expires_at' => now()->subMinute()])],
]);

it('removes the gh file before minting for an unlinked person, so no write token of Yak stays', function () {
    $thread = personGhThread();
    $this->world->gh['box'] = 'ghs_bot';
    personGhTurn($thread, User::factory()->create(['github_id' => null, 'github_access_token' => null]));
    $this->world->isMintDown = true;

    app(ThreadGitHubCredentials::class)->ensureFresh($thread);

    expect($this->world->gh)->toBe([]);
});

it('takes every token back from a thread that lost private access and mints none', function () {
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $this->world->installationRepositories['acme/docs'] = true;
    $thread = personGhThread();
    personGhTurn($thread, null, 'system');
    app(ThreadGitHubCredentials::class)->install($thread);
    expect($this->world->git)->toBe(['box' => 'write-1'])->and($this->world->gh)->toBe(['box' => 'ghs_bot']);

    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => GitHubVisibility::Public]);
    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->git)->toBe([])
        ->and($this->world->gh)->toBe([])
        ->and($this->world->revoked)->toEqualCanonicalizing(['write-1', 'ghs_bot'])
        ->and($this->world->asked)->toHaveCount(2);
});

it('leaves no file that a thread may not have when the tokens cannot be changed at all', function (Closure $lose, ?string $author) {
    $thread = personGhThread();
    personGhTurn($thread, $author === null ? null : User::factory()->create(['github_id' => null, 'github_access_token' => null]), $author ?? 'system');
    $lose($thread);
    $this->world->git['box'] = 'write-stale';
    $this->world->gh['box'] = 'stale';
    // Another process holds the lock of the sandbox, so nothing is written.
    Cache::lock("thread-git-token:{$thread->id}", 600)->get();

    app(ThreadGitHubCredentials::class)->ensureFresh($thread);

    expect($this->world->gh)->toBe([])
        ->and($this->world->git)->toBe($author === null ? [] : ['box' => 'write-stale']);
})->with([
    'a person without a linked account' => [function (Thread $thread): void {}, 'thread'],
    'private access lost' => [function (Thread $thread): void {
        Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => GitHubVisibility::Public]);
    }, null],
]);

it('keeps the token of the person on a thread with public repository limits, not on one whose push is held back', function (GitHubVisibility $repository, array $attributes, string $token, array $wrappers) {
    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => $repository]);
    $thread = personGhThread();
    $thread->forceFill($attributes)->save();
    expect($thread->hasPublicRepoLimits())->toBe($repository === GitHubVisibility::Public);
    personGhTurn($thread, $this->jane);

    app(ThreadGitHubCredentials::class)->install($thread);

    expect($this->world->gh['box'])->toBe($token)->and($this->world->wrappers)->toBe($wrappers);
})->with([
    'public limits' => [GitHubVisibility::Public, [], 'ghu_a', ['box']],
    'held back' => [GitHubVisibility::Private, ['visibility' => ThreadVisibility::Private], 'ghs_read', []],
]);

it('writes the token of Yak and rotates the token of the person at the end of the turn', function () {
    [$thread, $run, $credentials] = personGhInstalled($this->jane);
    Cache::put("thread-git-token-fresh:{$thread->id}", (new ReflectionMethod($credentials, 'preparedFor'))->invoke($credentials, $thread), 3600);
    expect($credentials->isCurrent($thread))->toBeTrue();

    personGhEndTurn($run);
    expect($credentials->isCurrent($thread))->toBeFalse();
    $credentials->renew($thread);
    $credentials->retirePersonTokens($thread);

    expect($this->world->gh['box'])->toBe('ghs_bot')
        ->and($this->world->refreshes)->toBe(['ghr_old'])
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_b');
});

it('rotates the person token on a rewrite even when the sandbox cannot be written, and writes again later', function () {
    [$thread, $run, $credentials] = personGhInstalled($this->jane);
    personGhEndTurn($run);
    $this->world->isStuck = true;

    expect(fn () => $credentials->refresh($thread))->toThrow(RuntimeException::class);
    $credentials->ensureFresh($thread);

    expect($this->world->refreshes)->toBe(['ghr_old'])
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_b')
        ->and($credentials->isCurrent($thread))->toBeFalse();

    $this->world->isStuck = false;
    $credentials->ensureFresh($thread);
    expect($this->world->gh['box'])->toBe('ghs_bot');
});

it('leaves the person token when a queued next turn of the same person is active', function () {
    [$thread, $run, $credentials] = personGhInstalled($this->jane);
    personGhEndTurn($run);
    personGhTurn($thread, $this->jane);

    $credentials->retirePersonTokens($thread);

    expect($this->world->refreshes)->toBe([])
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_a');
});

it('revokes the exact token when the refresh is refused, then drops it from the list', function () {
    [$thread, $run, $credentials] = personGhInstalled($this->jane);
    personGhEndTurn($run);
    $this->world->refreshError = 'bad_refresh_token';

    $credentials->retirePersonTokens($thread);

    expect($this->world->revokedUserTokens)->toBe(['ghu_a'])
        ->and(personGhList($thread))->toBe([]);
    Queue::assertNotPushed(RetirePersonGhTokensJob::class);
});

it('revokes the sandbox token of a person who linked GitHub again, and keeps it until GitHub confirms', function (int $status, int $kept) {
    [$thread, $run, $credentials] = personGhInstalled($this->jane);
    personGhEndTurn($run);
    $this->jane->forceFill(['github_access_token' => 'ghu_relinked'])->save();
    $this->world->tokenStatus = $status;

    $credentials->retirePersonTokens($thread);

    expect($this->world->revokedUserTokens)->toBe(['ghu_a'])
        ->and($this->world->refreshes)->toBe([])
        ->and(personGhList($thread))->toHaveCount($kept);
    Queue::assertPushed(RetirePersonGhTokensJob::class, $kept);
})->with(['revoked' => [204, 0], 'unknown to GitHub' => [404, 0], 'not confirmed' => [422, 1]]);

it('keeps the token on the list and queues a retry while another process holds the lock of the person', function () {
    [$thread, $run, $credentials] = personGhInstalled($this->jane);
    personGhEndTurn($run);
    expect(Cache::lock("github-user-token:{$this->jane->id}", 60)->get())->toBeTrue();

    $credentials->retirePersonTokens($thread);

    expect($this->world->refreshes)->toBe([])
        ->and(personGhList($thread))->toHaveCount(1);
    Queue::assertPushed(RetirePersonGhTokensJob::class);
});

it('moves the other sandbox of the person to the new token when one turn ends', function () {
    [$x, $run, $credentials] = [personGhThread('box-x'), null, app(ThreadGitHubCredentials::class)];
    $y = personGhThread('box-y');
    $run = personGhTurn($x, $this->jane);
    personGhTurn($y, $this->jane);
    $credentials->install($x);
    $credentials->install($y);
    expect($this->world->gh)->toBe(['box-x' => 'ghu_a', 'box-y' => 'ghu_a']);

    personGhEndTurn($run);
    $credentials->refresh($x);
    $credentials->retirePersonTokens($x);
    Queue::assertPushed(SpreadPersonGhTokenJob::class, fn (SpreadPersonGhTokenJob $job): bool => $job->userId === $this->jane->id);
    app()->call([new SpreadPersonGhTokenJob($this->jane->id), 'handle']);
    Queue::pushed(InstallThreadGhTokenJob::class)->each(fn (InstallThreadGhTokenJob $job) => app()->call([$job, 'handle']));

    expect($this->world->refreshes)->toBe(['ghr_old'])
        ->and($this->world->gh['box-x'])->toBe('ghs_bot')
        ->and($this->world->gh['box-y'])->toBe('ghu_b');
});

it('retries retiring a token that could not be rotated', function () {
    [$thread, $run, $credentials] = personGhInstalled($this->jane);
    personGhEndTurn($run);
    $this->world->isRefreshDown = true;

    $credentials->retirePersonTokens($thread);

    Queue::assertPushed(RetirePersonGhTokensJob::class, fn (RetirePersonGhTokensJob $job): bool => $job->threadId === $thread->id);
    expect(fn () => app()->call([new RetirePersonGhTokensJob($thread->id), 'handle']))->toThrow(RuntimeException::class);
});

it('ends the token of an interrupted turn through the listener, and the next turn writes the new one', function () {
    [$thread, $run, $credentials] = personGhInstalled($this->jane);

    $run->update(['turn_state' => TurnState::Interrupted]);
    app(DispatchAfterTurnWork::class)->handle(new TurnFailed($run->refresh()));
    Queue::assertPushed(RetirePersonGhTokensJob::class, fn (RetirePersonGhTokensJob $job): bool => $job->threadId === $thread->id);
    app()->call([new RetirePersonGhTokensJob($thread->id), 'handle']);

    expect($this->world->refreshes)->toBe(['ghr_old'])
        ->and($this->jane->refresh()->github_access_token)->toBe('ghu_b')
        ->and($credentials->isCurrent($thread))->toBeFalse();

    personGhTurn($thread, $this->jane);
    $credentials->renew($thread);

    expect($this->world->gh['box'])->toBe('ghu_b');
});

it('ends the person token of a thread that is deleted during its turn, and tries again while GitHub is away', function () {
    [$thread] = personGhInstalled($this->jane);

    app(ThreadDeleter::class)->delete($thread);

    Queue::assertPushed(RetirePersonGhTokensJob::class, fn (RetirePersonGhTokensJob $job): bool => $job->threadId === $thread->id);
    expect(Thread::query()->whereKey($thread->id)->exists())->toBeFalse();

    $this->world->isRefreshDown = true;
    expect(fn () => app()->call([new RetirePersonGhTokensJob($thread->id), 'handle']))->toThrow(RuntimeException::class);

    $this->world->isRefreshDown = false;
    app()->call([new RetirePersonGhTokensJob($thread->id), 'handle']);
    expect($this->jane->refresh()->github_access_token)->toBe('ghu_b');
});

it('queues the revocation when a person disconnects GitHub, without calling GitHub in the request', function () {
    $this->actingAs($this->jane)->delete(route('settings.github.disconnect'))->assertRedirect();

    Http::assertNothingSent();
    Queue::assertPushed(RevokeGitHubGrantJob::class, fn (RevokeGitHubGrantJob $job): bool => $job->accessToken === 'ghu_a' && $job->refreshToken === 'ghr_old');
});

function personGhRevoke(User $user, string $token = 'ghu_a'): void
{
    app()->call([new RevokeGitHubGrantJob($user->id, $token, 'ghr_old'), 'handle']);
}

it('deletes the grant and moves the sandboxes of the person to read-only access', function () {
    [$thread] = personGhInstalled($this->jane);
    $this->jane->forceFill(['github_id' => null, 'github_access_token' => null, 'github_refresh_token' => null])->save();

    personGhRevoke($this->jane);

    expect($this->world->grantTokens)->toBe(['ghu_a'])->and($this->world->revokedUserTokens)->toBe([]);
    Queue::assertPushed(InstallThreadGhTokenJob::class, fn (InstallThreadGhTokenJob $job): bool => $job->threadId === $thread->id);
});

it('revokes only its own token when the person linked again', function () {
    personGhRevoke($this->jane, 'ghu_old');

    expect($this->world->revokedUserTokens)->toBe(['ghu_old'])->and($this->world->grantTokens)->toBe([]);
});

it('trades the refresh token for a new access token when GitHub does not know the first one', function () {
    $this->jane->forceFill(['github_id' => null])->save();
    $this->world->grantStatuses = [404];
    $this->world->nextTokens = ['ghu_fresh'];

    personGhRevoke($this->jane, 'ghu_expired');

    expect($this->world->grantTokens)->toBe(['ghu_expired', 'ghu_fresh']);
});

it('counts a refused refresh token as done', function () {
    $this->jane->forceFill(['github_id' => null])->save();
    $this->world->grantStatuses = [404];
    $this->world->refreshError = 'bad_refresh_token';

    personGhRevoke($this->jane, 'ghu_expired');

    expect($this->world->grantTokens)->toBe(['ghu_expired'])->and($this->world->refreshes)->toBe(['ghr_old']);
});

it('retries the revocation when GitHub fails', function (array $grantStatuses, ?string $refreshError, string $exception) {
    $this->jane->forceFill(['github_id' => null])->save();
    $this->world->grantStatuses = $grantStatuses;
    $this->world->refreshError = $refreshError;

    expect(fn () => personGhRevoke($this->jane))->toThrow($exception);
})->with([
    'GitHub is away' => [[502], null, RequestException::class],
    'the refresh answers with another error' => [[404], 'incorrect_client_credentials', RuntimeException::class],
]);

it('carries the new token pair in a new job when the second delete fails', function () {
    $this->jane->forceFill(['github_id' => null])->save();
    $this->world->grantStatuses = [404, 502];
    $this->world->nextTokens = ['ghu_fresh'];

    personGhRevoke($this->jane, 'ghu_expired');

    Queue::assertPushed(RevokeGitHubGrantJob::class, fn (RevokeGitHubGrantJob $job): bool => $job->accessToken === 'ghu_fresh' && $job->refreshToken === 'ghr_next');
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
        expect($this->world->gh['box'])->toBe('ghu_a');

        app(ThreadGitHubCredentials::class)->leaveSandbox($thread, [$thread->id]);

        expect($this->world->refreshes)->toBe(['ghr_old'])
            ->and($this->jane->fresh()->github_access_token)->toBe('ghu_b');
        Queue::assertNotPushed(EndLostSandboxTokensJob::class);

        personGhRebuild($thread);
        expect($this->world->gh['new-box'])->toBe('ghu_b');
    });

    it('starts the new sandbox without a token that GitHub did not end, and a job ends it during the turn', function () {
        $thread = personGhThread();
        personGhTurn($thread, $this->jane);
        app(ThreadGitHubCredentials::class)->install($thread);
        $this->world->isRefreshDown = true;

        app(ThreadGitHubCredentials::class)->leaveSandbox($thread, [$thread->id]);
        personGhRebuild($thread);

        expect($this->world->gh['new-box'])->toBe('ghs_read');
        $job = Queue::pushed(EndLostSandboxTokensJob::class)->sole();
        expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class);

        $this->world->isRefreshDown = false;
        app()->call([$job, 'handle']);
        expect($this->jane->fresh()->github_access_token)->toBe('ghu_b');

        // The marker is not set, so the next check writes the token of the person.
        app(ThreadGitHubCredentials::class)->ensureFresh($thread);
        expect($this->world->gh['new-box'])->toBe('ghu_b');
    });

    it('rotates the token itself when the new sandbox is there before the job', function () {
        $thread = personGhThread();
        personGhTurn($thread, $this->jane);
        app(ThreadGitHubCredentials::class)->install($thread);
        $this->world->isRefreshDown = true;
        app(ThreadGitHubCredentials::class)->leaveSandbox($thread, [$thread->id]);
        $this->world->isRefreshDown = false;

        personGhRebuild($thread);

        expect($this->world->gh['new-box'])->toBe('ghu_b');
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

        expect($this->world->git)->toBe([])
            ->and($this->world->gh)->toBe([])
            ->and($this->world->asked)->toHaveCount(1);
    });
});
