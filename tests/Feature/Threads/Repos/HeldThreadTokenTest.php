<?php

use App\DataTransferObjects\TerminalSessionResult;
use App\Enums\RepositoryPermission;
use App\Enums\TeleportState;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Exceptions\PushRightNotTaken;
use App\Jobs\PrepareTeleportDownJob;
use App\Jobs\PrepareTeleportUpJob;
use App\Jobs\SyncSandboxKeysJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\PushHold;
use App\Services\Ssh\SandboxAuthorizedKeys;
use App\Services\Ssh\SshWake;
use App\Services\Ssh\TerminalSessions;
use App\Services\Stacks\ChildSandboxProvisioner;
use App\Services\Teleport\Teleports;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSharing;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/**
 * GitHub and sandboxes that keep their token file. `files` has the git token in each sandbox, `revoked` the tokens that
 * ended at GitHub. `isGitHubAway` and `isSandboxStuck` break them.
 */
beforeEach(function () {
    $privateKey = testRsaKey();
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $privateKey, 'installation_id' => 42] + (array) config('yak.channels.github'));
    $world = $this->world = (object) ['files' => [], 'revoked' => [], 'isGitHubAway' => false, 'isSandboxStuck' => false, 'minted' => 0];

    Http::fake(function (Request $request) use ($world) {
        if ($world->isGitHubAway) {
            return Http::response('', 503);
        }

        if ($request->method() === 'DELETE') {
            $world->revoked[] = str_replace('Bearer ', '', $request->header('Authorization')[0]);

            return Http::response('', 204);
        }

        if (str_contains($request->url(), '/installation/repositories')) {
            return Http::response(['total_count' => 1, 'repositories' => [['id' => 1, 'full_name' => 'acme/app', 'name' => 'app', 'default_branch' => 'main', 'clone_url' => 'https://github.com/acme/app.git', 'private' => true]]]);
        }

        if (! str_ends_with($request->url(), '/access_tokens')) {
            return Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'pull_requests' => 'write']]);
        }

        if (! isset($request['repositories'])) {
            return Http::response(['token' => 'installation', 'expires_at' => now()->addHour()->toIso8601String()], 201);
        }

        $world->minted++;

        return Http::response([
            'token' => isset($request['repositories']) ? "{$request['permissions']['contents']}-{$world->minted}" : 'gh',
            'repository_selection' => 'selected',
            'repositories' => [['name' => 'app']],
            'permissions' => $request['permissions'],
        ], 201);
    });

    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('availableMemoryBytes', 'totalMemoryBytes')->andReturn(64 * 1024 ** 3);
    $sandboxes->shouldReceive('copyFrom')->andReturnUsing(function (Thread $source, Thread $target) use ($world): void {
        $world->files["yak-thread-{$target->id}"] = $world->files[$source->sandbox_container];
    });
    $sandboxes->shouldReceive('cpuCores')->andReturn(16);
    $sandboxes->shouldReceive('reconcile')->andReturnUsing(fn (Thread $thread): ThreadSandboxState => $thread->sandbox_state);
    $sandboxes->shouldReceive('exec')->andReturnUsing(function (Thread $thread, array $command, ?string $stdin = null) use ($world) {
        if ($world->isSandboxStuck) {
            return Process::result(exitCode: 1);
        }

        $box = $thread->sandbox_container ?? "yak-thread-{$thread->id}";

        if (end($command) === '/home/yak/.config/yak/git-token') {
            if ($command[0] === 'rm') {
                unset($world->files[$box]);
            } else {
                $world->files[$box] = $stdin;
            }
        }

        return Process::result();
    });
    app()->instance(SandboxManager::class, $sandboxes);
    $this->mock(SandboxAuthorizedKeys::class)->shouldReceive('sync');

    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->thread = Thread::factory()->create(['repo' => 'acme/app', 'owner_user_id' => $this->jane->id, 'visibility' => ThreadVisibility::Team, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    expect($world->files)->toBe(['box' => 'write-1']);
    Queue::fake([SyncSandboxKeysJob::class]);
});

function becomePrivate(Thread $thread, User $owner): void
{
    app(ThreadSharing::class)->apply($thread->refresh(), $owner, ThreadShareMode::OnlyMe);
}

function runKeySync(): void
{
    Queue::pushed(SyncSandboxKeysJob::class)->each(fn (SyncSandboxKeysJob $job) => app()->call([$job, 'handle']));
}

it('changes the token when an SSH connection wakes a sandbox that slept while its thread became private', function (ThreadSandboxState $asleep) {
    $this->thread->update(['sandbox_state' => $asleep]);
    becomePrivate($this->thread, $this->jane);
    Queue::assertNotPushed(SyncSandboxKeysJob::class);

    expect(app(SshWake::class)->handle($this->thread->refresh())->state)->toBe('ready')
        ->and($this->world->files['box'])->toStartWith('read-')
        ->and($this->world->revoked)->toBe(['write-1']);
})->with(['paused' => ThreadSandboxState::Paused, 'stopped' => ThreadSandboxState::Stopped]);

it('hands over no shell while a sandbox keeps a token that pushes, and says so in one sentence', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    becomePrivate($this->thread, $this->jane);
    $this->world->isSandboxStuck = true;
    config()->set('app.url', 'https://yak.example.test');

    $ssh = app(SshWake::class)->handle($this->thread->refresh());
    $terminal = app(TerminalSessions::class)->open($this->jane, $this->thread->refresh(), 'https://yak.example.test');

    expect($ssh->state)->toBe('push_right_held')->and($ssh->message)->toBe(PushRightNotTaken::SENTENCE)
        ->and($terminal->outcome)->toBe(TerminalSessionResult::REFUSED)->and($terminal->refusal)->toBe('push_right_held');
    $this->actingAs($this->jane)->postJson(route('threads.terminal-sessions.store', $this->thread), [], ['Origin' => 'https://yak.example.test'])->assertStatus(503)->assertJson(['error' => 'push_right_held']);
});

it('fails a teleport with the same sentence when the push right cannot be taken away from somebody who is not the owner', function (string $job) {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    becomePrivate($this->thread, $this->jane);
    $this->world->isSandboxStuck = true;
    $teleport = Teleport::factory()->create(['thread_id' => $this->thread->id, 'user_id' => User::factory()->create(['name' => 'Sam Lee'])->id, 'state' => TeleportState::Preparing, 'expires_at' => now()->addMinutes(30)]);

    app()->call([new $job($teleport->id), 'handle']);

    expect($teleport->refresh()->state)->toBe(TeleportState::Failed)->and($teleport->failure_message)->toBe(PushRightNotTaken::SENTENCE);
})->with(['up' => PrepareTeleportUpJob::class, 'down' => PrepareTeleportDownJob::class]);

it('leaves no token that pushes when GitHub is away, and the job tries again until the old one ended', function () {
    $this->world->isGitHubAway = true;
    becomePrivate($this->thread, $this->jane);

    expect(fn () => runKeySync())->toThrow(Exception::class)
        ->and($this->world->files)->toBe([])
        ->and((new SyncSandboxKeysJob($this->thread))->tries)->toBeGreaterThan(1);

    // A turn can go on without a token.
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    expect($this->world->files)->toBe([]);

    $this->world->isGitHubAway = false;
    runKeySync();

    expect($this->world->files['box'])->toStartWith('read-')->and($this->world->revoked)->toBe(['write-1']);
});

it('takes the token back also when the keys cannot be written, and the job still fails', function () {
    becomePrivate($this->thread, $this->jane);
    $this->mock(SandboxAuthorizedKeys::class)->shouldReceive('sync')->once()->andThrow(new RuntimeException('The keys could not be written.'));

    expect(fn () => runKeySync())->toThrow(RuntimeException::class, 'The keys could not be written.')
        ->and($this->world->files['box'])->toStartWith('read-')
        ->and($this->world->revoked)->toBe(['write-1']);
});

it('ends every token of the last hour that pushes, and no older one', function () {
    $this->travel(46)->minutes();
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    $this->travel(20)->minutes();
    app(ThreadGitHubCredentials::class)->refresh($this->thread);
    $newest = $this->world->files['box'];

    becomePrivate($this->thread, $this->jane);
    runKeySync();

    expect($this->world->revoked)->toHaveCount(2)->toContain($newest)->not->toContain('write-1');
});

it('goes back to reading when the teleport of the owner ends without a move', function (Closure $end) {
    becomePrivate($this->thread, $this->jane);
    runKeySync();
    $teleport = Teleport::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->jane->id, 'state' => TeleportState::Preparing, 'expires_at' => now()->addMinutes(30)]);
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    $pushes = $this->world->files['box'];
    expect($pushes)->toStartWith('write-');

    Queue::fake([SyncSandboxKeysJob::class]);
    $end->call($this, app(Teleports::class), $teleport);
    runKeySync();

    expect($this->world->files['box'])->toStartWith('read-')->and($this->world->revoked)->toContain($pushes);
})->with([
    'cancelled' => [fn (Teleports $teleports, Teleport $teleport) => $teleports->cancel($teleport->device, $teleport, 'user_cancelled', null)],
    'failed' => [fn (Teleports $teleports, Teleport $teleport) => $teleports->fail($teleport, 'failed', 'The branch could not be read.')],
    'expired' => [function (Teleports $teleports, Teleport $teleport) {
        $this->travel(31)->minutes();
        $teleports->expireStale();
    }],
]);

it('asks for the rights the thread has now, also for a caller that holds an older one', function () {
    $older = Thread::query()->findOrFail($this->thread->id);
    $older->rootThread();
    becomePrivate($this->thread, $this->jane);

    app(ThreadGitHubCredentials::class)->refresh($older);

    expect($this->world->files['box'])->toStartWith('read-');
});

it('gives a Research sub-thread the token of the sandbox it works in', function () {
    $research = Thread::factory()->child($this->thread)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
    expect($research->sharesParentSandbox())->toBeTrue();

    app(ThreadGitHubCredentials::class)->ensureFresh($research);
    expect($this->world->files)->toBe(['box' => 'write-1']);

    becomePrivate($this->thread, $this->jane);
    ThreadPublishGuard::acknowledge($this->thread->refresh());
    app(ThreadGitHubCredentials::class)->ensureFresh($research);
    expect($this->world->files)->toBe(['box' => 'write-1'])->and($this->world->revoked)->toBe([]);
});

it('does not leave the token of a parent that may push in the copied sandbox of a sub-thread', function () {
    becomePrivate($this->thread, $this->jane);
    Teleport::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->jane->id, 'state' => TeleportState::Preparing]);
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread->refresh());
    $child = Thread::factory()->child($this->thread)->create(['repo' => 'acme/app', 'kind' => ThreadKind::Implement]);

    app(ChildSandboxProvisioner::class)->provision($child);

    expect($this->world->files['box'])->toBe('write-1')
        ->and($this->world->files["yak-thread-{$child->id}"])->toStartWith('read-')
        ->and($this->world->revoked)->toBe([]);
});

/** The thread's request came from this person, who can do this on GitHub, in a repository with the co-owner gate on. */
function askedBy(Thread $thread, User $person, RepositoryPermission $permission): void
{
    config(['yak.co_owner_gate.default_mode' => 'enforce']);
    askGitHubWhoOpensRepositories();
    letOpen(Repository::query()->where('slug', 'acme/app')->firstOrFail(), $permission, $person);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'source' => 'dashboard', 'started_by_user_id' => $person->id]);
}

test('somebody with only read access leaves every push to Yak', function () {
    askedBy($this->thread, $this->jane, RepositoryPermission::Read);

    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    expect($this->world->files['box'])->toStartWith('read-')->and($this->world->revoked)->toContain('write-1');

    $during = null;
    ThreadPublishGuard::publish($this->thread, function () use (&$during): void {
        $during = $this->world->files['box'];
    });

    expect($during)->toStartWith('write-')
        ->and($this->world->files['box'])->toStartWith('read-')
        ->and($this->world->revoked)->toContain($during);
});

test('a push that fails still takes the token back', function () {
    askedBy($this->thread, $this->jane, RepositoryPermission::Read);

    expect(fn () => ThreadPublishGuard::publish($this->thread, fn () => throw new RuntimeException('rejected')))->toThrow(RuntimeException::class);

    expect($this->world->files['box'])->toStartWith('read-');
});

test('people who can write keep a token that pushes until somebody with less access asks', function () {
    askedBy($this->thread, $this->jane, RepositoryPermission::Write);
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    expect($this->world->files['box'])->toStartWith('write-');

    askedBy($this->thread, User::factory()->create(), RepositoryPermission::Read);
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    expect($this->world->files['box'])->toStartWith('read-');
});

test('work that nobody asked for, and a repository without the gate, keep a token that pushes', function () {
    config(['yak.co_owner_gate.default_mode' => 'enforce']);
    askGitHubWhoOpensRepositories();
    expect(app(PushHold::class)->applies($this->thread))->toBeFalse();

    askedBy($this->thread, $this->jane, RepositoryPermission::Read);
    expect(app(PushHold::class)->applies($this->thread))->toBeTrue();
    config(['yak.co_owner_gate.default_mode' => 'off']);
    expect(app(PushHold::class)->applies($this->thread))->toBeFalse();
});

test('a context repository that somebody cannot write to counts, because the token covers it too', function () {
    askedBy($this->thread, $this->jane, RepositoryPermission::Write);
    $context = Repository::factory()->create(['slug' => 'acme/infrastructure', 'github_full_name' => 'acme/infrastructure']);
    letOpen($context, RepositoryPermission::Read, $this->jane);
    expect(app(PushHold::class)->applies($this->thread))->toBeFalse();

    ThreadRepository::factory()->context()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/infrastructure']);

    expect(app(PushHold::class)->applies($this->thread))->toBeTrue();
});

test('a push that ends leaves the token to the push that still runs', function (string $endsFirst) {
    askedBy($this->thread, $this->jane, RepositoryPermission::Read);
    $credentials = app(ThreadGitHubCredentials::class);
    $pushes = ['the first' => $credentials->startPush($this->thread), 'the second' => $credentials->startPush($this->thread)];

    $credentials->endPush($this->thread, $pushes[$endsFirst]);
    $between = $this->world->files['box'];

    expect($between)->toStartWith('write-')->and($this->world->revoked)->not->toContain($between);

    $credentials->endPush($this->thread, array_values(array_diff_key($pushes, [$endsFirst => true]))[0]);

    expect($this->world->files['box'])->toStartWith('read-')->and($this->world->revoked)->toContain($between);
})->with(['the first', 'the second']);

test('a push whose job died is over after ten minutes, also when others follow it', function () {
    askedBy($this->thread, $this->jane, RepositoryPermission::Read);
    app(ThreadGitHubCredentials::class)->startPush($this->thread);

    foreach ([4, 7] as $minutes) {
        $this->travel($minutes)->minutes();
        ThreadPublishGuard::publish($this->thread, fn (): bool => true);
    }

    expect($this->world->files['box'])->toStartWith('read-');
});

test('a push that cannot get its token does not count as running', function () {
    askedBy($this->thread, $this->jane, RepositoryPermission::Read);
    $run = TaskRun::factory()->create(['yak_task_id' => YakTask::query()->withoutGlobalScopes()->where('thread_id', $this->thread->id)->value('id'), 'thread_id' => $this->thread->id, 'finished_at' => null, 'turn_state' => 'running']);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'started', 'text' => 'Go on.', 'source' => 'thread', 'author_user_id' => $this->jane->id]);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->ensureFresh($this->thread);
    $this->world->isSandboxStuck = true;
    expect(fn () => $credentials->startPush($this->thread))->toThrow(PushRightNotTaken::class);

    $this->world->isSandboxStuck = false;
    $credentials->ensureFresh($this->thread);

    expect($this->world->files['box'])->toStartWith('read-');
});

test('the tokens are renewed when somebody who sees the thread can open less than before', function () {
    askGitHubWhoOpensRepositories();
    $app = Repository::query()->where('slug', 'acme/app')->firstOrFail();
    $docs = Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    letOpen($app, RepositoryPermission::Write, $this->jane);
    letOpen($docs, RepositoryPermission::Write, $this->jane);
    $credentials = app(ThreadGitHubCredentials::class);
    $credentials->ensureFresh($this->thread);
    expect($credentials->isCurrent($this->thread))->toBeTrue();

    // Sam sees the thread now and cannot open the other repository.
    letOpen($app, RepositoryPermission::Write, User::factory()->create(['name' => 'Sam Lee']));

    expect($credentials->isCurrent($this->thread))->toBeFalse();
    $credentials->ensureFresh($this->thread);
    expect($credentials->isCurrent($this->thread))->toBeTrue();
});

test('the gh token of Yak opens no pull request while a text from outside directs the thread', function () {
    config(['yak.co_owner_gate.default_mode' => 'enforce']);
    askGitHubWhoOpensRepositories();
    $ghToken = function (): string {
        app(ThreadGitHubCredentials::class)->refresh($this->thread);

        return (string) collect(Http::recorded())->map(fn (array $pair): mixed => $pair[0]->data()['permissions']['pull_requests'] ?? null)->filter()->last();
    };
    expect($ghToken())->toBe('write');

    YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'source' => 'sentry', 'author_user_id' => null, 'started_by_user_id' => null]);

    expect(app(PushHold::class)->applies($this->thread))->toBeTrue()
        ->and($ghToken())->toBe('read');
});
