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
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/RepoTokenHelpers.php';

beforeEach(function () {
    $this->world = repoTokenWorld();
    $this->mock(SandboxAuthorizedKeys::class)->shouldReceive('sync');
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->thread = Thread::factory()->create(['repo' => 'acme/app', 'owner_user_id' => $this->jane->id, 'visibility' => ThreadVisibility::Team, 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    expect($this->world->git)->toBe(['box' => 'write-1']);
    Queue::fake([SyncSandboxKeysJob::class]);
});

function heldMakePrivate(Thread $thread, User $owner): void
{
    app(ThreadSharing::class)->apply($thread->refresh(), $owner, ThreadShareMode::OnlyMe);
}

function heldRunKeySync(): void
{
    Queue::pushed(SyncSandboxKeysJob::class)->each(fn (SyncSandboxKeysJob $job) => app()->call([$job, 'handle']));
}

function heldOwnerTeleport(Thread $thread, int $userId): Teleport
{
    return Teleport::factory()->create(['thread_id' => $thread->id, 'user_id' => $userId, 'state' => TeleportState::Preparing, 'expires_at' => now()->addMinutes(30)]);
}

it('changes the token when an SSH connection wakes a sandbox that slept while its thread became private', function (ThreadSandboxState $asleep) {
    $this->thread->update(['sandbox_state' => $asleep]);
    heldMakePrivate($this->thread, $this->jane);
    Queue::assertNotPushed(SyncSandboxKeysJob::class);

    expect(app(SshWake::class)->handle($this->thread->refresh())->state)->toBe('ready')
        ->and($this->world->git['box'])->toStartWith('read-')
        ->and($this->world->revoked)->toContain('write-1');
})->with(['paused' => ThreadSandboxState::Paused, 'stopped' => ThreadSandboxState::Stopped]);

it('hands over no shell while a sandbox keeps a token that pushes, and says so in one sentence', function () {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    heldMakePrivate($this->thread, $this->jane);
    $this->world->isStuck = true;
    config()->set('app.url', 'https://yak.example.test');

    $ssh = app(SshWake::class)->handle($this->thread->refresh());
    $terminal = app(TerminalSessions::class)->open($this->jane, $this->thread->refresh(), 'https://yak.example.test');

    expect($ssh->state)->toBe('push_right_held')->and($ssh->message)->toBe(PushRightNotTaken::SENTENCE)
        ->and($terminal->outcome)->toBe(TerminalSessionResult::REFUSED)->and($terminal->refusal)->toBe('push_right_held');
    $this->actingAs($this->jane)->postJson(route('threads.terminal-sessions.store', $this->thread), [], ['Origin' => 'https://yak.example.test'])->assertStatus(503)->assertJson(['error' => 'push_right_held']);
});

it('fails a teleport of somebody else when the push right cannot be taken away', function (string $job) {
    $this->thread->update(['sandbox_state' => ThreadSandboxState::Paused]);
    heldMakePrivate($this->thread, $this->jane);
    $this->world->isStuck = true;
    $teleport = heldOwnerTeleport($this->thread, User::factory()->create()->id);

    app()->call([new $job($teleport->id), 'handle']);

    expect($teleport->refresh()->state)->toBe(TeleportState::Failed)->and($teleport->failure_message)->toBe(PushRightNotTaken::SENTENCE);
})->with(['up' => PrepareTeleportUpJob::class, 'down' => PrepareTeleportDownJob::class]);

it('leaves no token that pushes while GitHub is away, and the job tries again until the old one ended', function () {
    $this->world->isAway = true;
    heldMakePrivate($this->thread, $this->jane);

    expect(fn () => heldRunKeySync())->toThrow(Exception::class)
        ->and($this->world->git)->toBe([])
        ->and((new SyncSandboxKeysJob($this->thread))->tries)->toBeGreaterThan(1);

    // A turn can go on without a token.
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    expect($this->world->git)->toBe([]);

    $this->world->isAway = false;
    heldRunKeySync();

    expect($this->world->git['box'])->toStartWith('read-')->and($this->world->revoked)->toContain('write-1');
});

it('removes the token that pushes even when the tokens cannot be changed at all', function () {
    heldMakePrivate($this->thread, $this->jane);
    // Another process holds the lock of the sandbox, so nothing is written.
    Cache::lock("thread-git-token:{$this->thread->id}", 600)->get();

    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);

    expect($this->world->git)->toBe([]);
});

it('takes the token back also when the keys cannot be written, and the job still fails', function () {
    heldMakePrivate($this->thread, $this->jane);
    $this->mock(SandboxAuthorizedKeys::class)->shouldReceive('sync')->once()->andThrow(new RuntimeException('The keys could not be written.'));

    expect(fn () => heldRunKeySync())->toThrow(RuntimeException::class, 'The keys could not be written.')
        ->and($this->world->git['box'])->toStartWith('read-')
        ->and($this->world->revoked)->toContain('write-1');
});

it('ends every token of the last hour that pushes, and no older one', function () {
    $this->travel(46)->minutes();
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    $middle = $this->world->git['box'];
    $this->travel(20)->minutes();
    app(ThreadGitHubCredentials::class)->refresh($this->thread);
    $newest = $this->world->git['box'];

    heldMakePrivate($this->thread, $this->jane);
    heldRunKeySync();

    $pushTokens = array_values(array_filter($this->world->revoked, fn (string $token): bool => str_starts_with($token, 'write-')));
    expect($pushTokens)->toEqualCanonicalizing([$middle, $newest]);
});

it('goes back to reading when the teleport of the owner ends without a move', function (Closure $end) {
    heldMakePrivate($this->thread, $this->jane);
    heldRunKeySync();
    $teleport = heldOwnerTeleport($this->thread, $this->jane->id);
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
    $pushes = $this->world->git['box'];
    expect($pushes)->toStartWith('write-');

    Queue::fake([SyncSandboxKeysJob::class]);
    $end->call($this, app(Teleports::class), $teleport);
    heldRunKeySync();

    expect($this->world->git['box'])->toStartWith('read-')->and($this->world->revoked)->toContain($pushes);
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
    heldMakePrivate($this->thread, $this->jane);

    app(ThreadGitHubCredentials::class)->refresh($older);

    expect($this->world->git['box'])->toStartWith('read-');
});

it('gives a Research sub-thread the token of the sandbox it works in', function () {
    $research = Thread::factory()->child($this->thread)->create(['kind' => ThreadKind::Research, 'repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box']);

    app(ThreadGitHubCredentials::class)->ensureFresh($research);
    expect($this->world->git)->toBe(['box' => 'write-1']);

    heldMakePrivate($this->thread, $this->jane);
    ThreadPublishGuard::acknowledge($this->thread->refresh());
    app(ThreadGitHubCredentials::class)->ensureFresh($research);
    expect($this->world->git)->toBe(['box' => 'write-1'])->and($this->world->revoked)->toBe([]);
});

it('does not leave the token of a parent that may push in the copied sandbox of a sub-thread', function () {
    heldMakePrivate($this->thread, $this->jane);
    heldOwnerTeleport($this->thread, $this->jane->id);
    app(ThreadGitHubCredentials::class)->ensureFresh($this->thread->refresh());
    $child = Thread::factory()->child($this->thread)->create(['repo' => 'acme/app', 'kind' => ThreadKind::Implement]);

    app(ChildSandboxProvisioner::class)->provision($child);

    expect($this->world->git['box'])->toBe('write-1')
        ->and($this->world->git["yak-thread-{$child->id}"])->toStartWith('read-')
        ->and($this->world->revoked)->toBe([]);
});

describe('with the co-owner gate', function () {
    beforeEach(function () {
        config(['yak.co_owner_gate.default_mode' => 'enforce']);
        askGitHubWhoOpensRepositories();
        $this->app_ = Repository::query()->where('slug', 'acme/app')->firstOrFail();
        // The request of the thread comes from this person, who can do this on GitHub.
        $this->askedBy = function (User $person, RepositoryPermission $permission): void {
            letOpen($this->app_, $permission, $person);
            YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'source' => 'dashboard', 'started_by_user_id' => $person->id]);
        };
    });

    test('somebody with only read access leaves every push to Yak, also when the push fails', function () {
        ($this->askedBy)($this->jane, RepositoryPermission::Read);

        app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
        expect($this->world->git['box'])->toStartWith('read-')->and($this->world->revoked)->toContain('write-1');

        $during = null;
        ThreadPublishGuard::publish($this->thread, function () use (&$during): void {
            $during = $this->world->git['box'];
        });

        expect($during)->toStartWith('write-')
            ->and($this->world->git['box'])->toStartWith('read-')
            ->and($this->world->revoked)->toContain($during)
            ->and(fn () => ThreadPublishGuard::publish($this->thread, fn () => throw new RuntimeException('rejected')))->toThrow(RuntimeException::class, 'rejected')
            ->and($this->world->git['box'])->toStartWith('read-');
    });

    test('people who can write keep a token that pushes until somebody with less access asks', function () {
        ($this->askedBy)($this->jane, RepositoryPermission::Write);
        app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
        expect($this->world->git['box'])->toStartWith('write-');

        ($this->askedBy)(User::factory()->create(), RepositoryPermission::Read);
        app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);
        expect($this->world->git['box'])->toStartWith('read-');
    });

    test('work that nobody asked for, and a repository without the gate, keep a token that pushes', function () {
        expect(app(PushHold::class)->applies($this->thread))->toBeFalse();

        ($this->askedBy)($this->jane, RepositoryPermission::Read);
        expect(app(PushHold::class)->applies($this->thread))->toBeTrue();
        config(['yak.co_owner_gate.default_mode' => 'off']);
        expect(app(PushHold::class)->applies($this->thread))->toBeFalse();
    });

    test('a context repository that somebody cannot write to counts, because the token covers it too', function () {
        ($this->askedBy)($this->jane, RepositoryPermission::Write);
        $context = Repository::factory()->create(['slug' => 'acme/infrastructure', 'github_full_name' => 'acme/infrastructure']);
        letOpen($context, RepositoryPermission::Read, $this->jane);
        expect(app(PushHold::class)->applies($this->thread))->toBeFalse();

        ThreadRepository::factory()->context()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/infrastructure']);

        expect(app(PushHold::class)->applies($this->thread))->toBeTrue();
    });

    test('a push that ends leaves the token to the push that still runs', function (string $endsFirst) {
        ($this->askedBy)($this->jane, RepositoryPermission::Read);
        $credentials = app(ThreadGitHubCredentials::class);
        $pushes = ['the first' => $credentials->startPush($this->thread), 'the second' => $credentials->startPush($this->thread)];

        $credentials->endPush($this->thread, $pushes[$endsFirst]);
        $between = $this->world->git['box'];

        expect($between)->toStartWith('write-')->and($this->world->revoked)->not->toContain($between);

        $credentials->endPush($this->thread, array_values(array_diff_key($pushes, [$endsFirst => true]))[0]);

        expect($this->world->git['box'])->toStartWith('read-')->and($this->world->revoked)->toContain($between);
    })->with(['the first', 'the second']);

    test('a push whose job died is over after ten minutes, also when others follow it', function () {
        ($this->askedBy)($this->jane, RepositoryPermission::Read);
        app(ThreadGitHubCredentials::class)->startPush($this->thread);

        foreach ([4, 7] as $minutes) {
            $this->travel($minutes)->minutes();
            ThreadPublishGuard::publish($this->thread, fn (): bool => true);
        }

        expect($this->world->git['box'])->toStartWith('read-');
    });

    test('a push that cannot get its token does not count as running', function () {
        ($this->askedBy)($this->jane, RepositoryPermission::Read);
        $run = TaskRun::factory()->create(['yak_task_id' => YakTask::query()->withoutGlobalScopes()->where('thread_id', $this->thread->id)->value('id'), 'thread_id' => $this->thread->id, 'finished_at' => null, 'turn_state' => 'running']);
        ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'started', 'text' => 'Go on.', 'source' => 'thread', 'author_user_id' => $this->jane->id]);
        $credentials = app(ThreadGitHubCredentials::class);
        $credentials->ensureFresh($this->thread);
        $this->world->isStuck = true;
        expect(fn () => $credentials->startPush($this->thread))->toThrow(PushRightNotTaken::class);

        $this->world->isStuck = false;
        $credentials->ensureFresh($this->thread);

        expect($this->world->git['box'])->toStartWith('read-');
    });

    test('the tokens are renewed when somebody who sees the thread can open less than before', function () {
        $docs = Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
        letOpen($this->app_, RepositoryPermission::Write, $this->jane);
        letOpen($docs, RepositoryPermission::Write, $this->jane);
        $credentials = app(ThreadGitHubCredentials::class);
        $credentials->ensureFresh($this->thread);
        expect($credentials->isCurrent($this->thread))->toBeTrue();

        // Sam sees the thread now and cannot open the other repository.
        letOpen($this->app_, RepositoryPermission::Write, User::factory()->create());

        expect($credentials->isCurrent($this->thread))->toBeFalse();
        $credentials->ensureFresh($this->thread);
        expect($credentials->isCurrent($this->thread))->toBeTrue();
    });

    test('a failed renewal leaves no gh token of Yak that may open a pull request', function () {
        ($this->askedBy)($this->jane, RepositoryPermission::Read);
        $this->world->gh['box'] = 'ghs_bot';
        $this->world->isMintDown = true;

        app(ThreadGitHubCredentials::class)->ensureFresh($this->thread);

        expect($this->world->gh)->toBe([]);
    });

    test('the gh token of Yak opens no pull request while a text from outside directs the thread', function () {
        $ghToken = function (): string {
            app(ThreadGitHubCredentials::class)->refresh($this->thread);

            return $this->world->gh['box'];
        };
        expect($ghToken())->toBe('ghs_bot');

        YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'source' => 'sentry', 'author_user_id' => null, 'started_by_user_id' => null]);

        expect(app(PushHold::class)->applies($this->thread))->toBeTrue()
            ->and($ghToken())->toBe('ghs_read');
    });
});
