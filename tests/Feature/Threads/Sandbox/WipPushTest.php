<?php

use App\Enums\RepositoryRole;
use App\Enums\RunnerState;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\WipPreserver;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeout;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\Support\ExtrasGit;
use Tests\Support\LocalGitSandboxManager;

beforeEach(function () {
    config()->set('yak.git_user_email', 'yak@trailer.test');
    $this->directory = sys_get_temp_dir() . '/yak-wip-' . uniqid();
    mkdir($this->directory, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->directory);
    app()->instance(SandboxManager::class, $this->git);
});

afterEach(fn () => File::deleteDirectory($this->directory));

function pushingThread(LocalGitSandboxManager $git, array $attributes = []): Thread
{
    return Thread::factory()->create([
        'sandbox_container' => 'yak-thread-1',
        'sandbox_state' => ThreadSandboxState::Running,
        'runner_state' => RunnerState::None,
        'branch' => $git->branch,
        ...$attributes,
    ]);
}

test('uncommitted and untracked changes are committed as Yak, pushed and recorded, without ignored files', function () {
    $thread = pushingThread($this->git);
    file_put_contents("{$this->git->workspace}/README.md", "in progress\n");
    file_put_contents("{$this->git->workspace}/new.txt", 'new');
    file_put_contents("{$this->git->workspace}/ignored.log", 'noise');

    $result = app(WipPreserver::class)->preserve($thread);

    expect($result->committed)->toBeTrue()
        ->and($result->pushed)->toBeTrue()
        ->and($this->git->git(['log', '-1', '--format=%s|%an', $this->git->branch]))->toBe('WIP: Yak sandbox snapshot [skip ci]|' . config('yak.git_user_name'))
        ->and($this->git->git(['log', '-1', '--format=%B', $this->git->branch]))->not->toContain('Co-authored-by')
        ->and($this->git->git(['show', "{$this->git->branch}:README.md"]))->toBe('in progress')
        ->and($this->git->git(['ls-tree', '--name-only', $this->git->branch]))->toContain('new.txt')->not->toContain('ignored.log')
        ->and($thread->fresh()->wip_commit_sha)->toBe($result->sha)->toBe($this->git->git(['rev-parse', $this->git->branch]));
});

test('the commit of a person is theirs, with Yak as the committer and in the trailer', function (array $attributes, string $method, string $expected) {
    $person = User::factory()->withGitHub(4711)->create(['name' => 'Jane Cooper', 'github_login' => 'jane']);
    $thread = pushingThread($this->git, ['created_by_user_id' => $person->id, ...$attributes]);
    file_put_contents("{$this->git->workspace}/work.txt", 'x');

    app(WipPreserver::class)->{$method}($thread);

    expect($this->git->git(['log', '-1', '--format=%s|%an <%ae>|%ce', $this->git->branch]))->toBe($expected)
        ->and($this->git->git(['log', '-1', '--format=%B', $this->git->branch]))->toContain('Co-authored-by: Yak <yak@trailer.test>');
})->with([
    'their GitHub account' => [[], 'preserve', 'WIP: Yak sandbox snapshot [skip ci]|Jane Cooper <4711+jane@users.noreply.github.com>|yak@trailer.test'],
    'the author a teleport recorded' => [['git_author_name' => 'Ada Lovelace', 'git_author_email' => 'ada@example.com'], 'preserveForTeleport', 'WIP: teleport to local machine [skip ci]|Ada Lovelace <ada@example.com>|yak@trailer.test'],
]);

test('a clean tree pushes nothing until it has a commit that GitHub lacks', function () {
    $thread = pushingThread($this->git);

    $result = app(WipPreserver::class)->preserve($thread);

    expect($result->committed)->toBeFalse()
        ->and($result->pushed)->toBeFalse()
        ->and($result->sha)->toBeNull()
        ->and($this->git->git(['branch', '--list', $this->git->branch]))->toBe('');

    file_put_contents("{$this->git->workspace}/local.txt", 'x');
    $this->git->git(['add', '-A'], $this->git->workspace);
    $this->git->git(['-c', 'user.name=Dev', '-c', 'user.email=dev@example.com', 'commit', '-m', 'Local commit'], $this->git->workspace);
    $result = app(WipPreserver::class)->preserve($thread);

    expect($result->committed)->toBeFalse()
        ->and($result->pushed)->toBeTrue()
        ->and($this->git->git(['log', '-1', '--format=%s', $this->git->branch]))->toBe('Local commit');
});

test('a checkout left on the default branch is neither committed nor pushed', function () {
    $thread = pushingThread($this->git);
    $this->git->git(['checkout', 'main'], $this->git->workspace);
    file_put_contents("{$this->git->workspace}/half-checked-out.txt", 'x');

    expect(fn () => app(WipPreserver::class)->preserve($thread))
        ->toThrow(SandboxCommandFailed::class, "The sandbox is on the default branch 'main', not yak/thread-branch. Refusing to push.");
    expect($this->git->git(['branch', '--list', $this->git->branch]))->toBe('')
        ->and($this->git->git(['log', '-1', '--format=%s', 'main'], $this->git->workspace))->toBe('Initial commit');
});

test('work is rebased onto a remote branch that moved', function () {
    $thread = pushingThread($this->git);
    $this->git->pushFromElsewhere('remote.txt', 'remote');
    file_put_contents("{$this->git->workspace}/work.txt", 'local');

    expect(app(WipPreserver::class)->preserve($thread)->pushed)->toBeTrue()
        ->and($this->git->git(['ls-tree', '--name-only', $this->git->branch]))->toContain('remote.txt')->toContain('work.txt');
});

test('work that conflicts with the remote branch goes to a rescue branch', function () {
    $thread = pushingThread($this->git);
    $this->git->pushFromElsewhere('work.txt', 'remote');
    $remoteHead = $this->git->git(['rev-parse', $this->git->branch]);
    file_put_contents("{$this->git->workspace}/work.txt", 'local');
    $rescue = "{$this->git->branch}-yak-wip";

    expect(app(WipPreserver::class)->preserve($thread)->pushed)->toBeTrue()
        ->and($this->git->git(['rev-parse', $this->git->branch]))->toBe($remoteHead)
        ->and($this->git->git(['show', "{$rescue}:work.txt"]))->toBe('local')
        ->and($this->git->git(['status', '--porcelain'], $this->git->workspace))->toBe('')
        ->and($thread->fresh()->wip_commit_sha)->toBe($this->git->git(['rev-parse', $rescue]))
        ->and($thread->fresh()->wip_rescue)->toMatchArray(['branch' => $this->git->branch, 'rescue_branch' => $rescue, 'remote_commit' => $this->git->git(['rev-parse', '--short', $this->git->branch])]);
});

test('a rejected push throws without the remote address and still pushes the other repositories', function () {
    Repository::factory()->create(['slug' => 'acme/lib', 'github_full_name' => 'acme/lib']);
    $thread = pushingThread($this->git);
    $bare = ExtrasGit::seedBare($this->directory, 'lib');
    $path = "{$this->git->workspace}/home/yak/extras/lib";
    Process::run(['git', 'clone', $bare, $path])->throw();
    Process::path($path)->run(['git', 'checkout', '-b', $this->git->branch])->throw();
    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'branch' => $this->git->branch, 'sandbox_path' => $path]);
    file_put_contents("{$this->git->workspace}/work.txt", 'primary');
    file_put_contents("{$path}/extra.txt", 'extra');
    $this->git->rejectPushes();

    $message = '';

    try {
        app(WipPreserver::class)->preserveAll($thread);
    } catch (SandboxCommandFailed $exception) {
        $message = $exception->getMessage();
    }

    expect($message)->toContain('WIP push failed')->not->toContain($this->git->bare)
        ->and($thread->fresh()->wip_commit_sha)->toBeNull()
        ->and(trim(Process::path($bare)->run(['git', 'show', "{$this->git->branch}:extra.txt"])->output()))->toBe('extra')
        ->and(trim(Process::path($bare)->run(['git', 'log', '-1', '--format=%s', $this->git->branch])->output()))->toBe('WIP: Yak sandbox snapshot [skip ci]');
});

test('a push error hides every address that the server sends back', function () {
    $thread = pushingThread($this->git);
    file_put_contents("{$this->git->workspace}/work.txt", 'x');
    file_put_contents("{$this->git->bare}/hooks/pre-receive", "#!/bin/sh\necho see https://user:hunter2@mirror.test/r\nexit 1\n");
    chmod("{$this->git->bare}/hooks/pre-receive", 0755);

    expect(fn () => app(WipPreserver::class)->preserve($thread))->toThrow(function (SandboxCommandFailed $exception) {
        expect($exception->getMessage())->toContain('WIP push failed')->not->toContain('mirror.test');
    });
});

test('a commit that fails is an error and nothing is pushed', function () {
    $thread = pushingThread($this->git);
    file_put_contents("{$this->git->workspace}/work.txt", 'x');
    file_put_contents("{$this->git->workspace}/.git/hooks/pre-commit", "#!/bin/sh\nexit 1\n");
    chmod("{$this->git->workspace}/.git/hooks/pre-commit", 0755);

    expect(fn () => app(WipPreserver::class)->preserve($thread))->toThrow(SandboxCommandFailed::class, 'WIP commit failed');
    expect($this->git->git(['branch', '--list', $this->git->branch]))->toBe('');
});

function unreadableExtra(LocalGitSandboxManager $git, Thread $thread, ?string $branch): string
{
    Repository::factory()->create(['slug' => 'acme/lib', 'github_full_name' => 'acme/lib']);
    $bare = ExtrasGit::seedBare(dirname($git->bare), 'lib');
    $path = "{$git->workspace}/home/yak/extras/lib";
    Process::run(['git', 'clone', $bare, $path])->throw();
    file_put_contents("{$git->workspace}/.git/info/exclude", "/home/\n");
    $branch === null || Process::path($path)->run(['git', 'checkout', '-b', $branch])->throw();
    ThreadRepository::factory()->changes()->create(['thread_id' => $thread->id, 'repo' => 'acme/lib', 'branch' => $branch, 'sandbox_path' => $path]);

    return $path;
}

test('a checkout that git cannot read is never taken for a clean one', function (string $words, ?string $branch) {
    $thread = pushingThread($this->git, ['branch' => $branch]);
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');
    $this->git->failCommand($words);

    expect(fn () => app(WipPreserver::class)->preserveAll($thread))->toThrow(SandboxCommandFailed::class);
    expect(WipPreserver::lastFailure($thread))->toContain('index file corrupt');
})->with([
    'changed files' => ['git status', 'yak/thread-branch'],
    'local commits' => ['git rev-list', 'yak/thread-branch'],
    'local commits without a branch' => ['git rev-list', null],
    'the current branch' => ['git rev-parse --abbrev-ref', 'yak/thread-branch'],
]);

test('commits of a thread without a branch are not dropped when git cannot compare them with the default branch', function () {
    $thread = pushingThread($this->git, ['branch' => null]);
    ThreadRepository::factory()->role(RepositoryRole::Primary)->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'branch' => null, 'sandbox_path' => $this->git->workspace]);
    file_put_contents("{$this->git->workspace}/work.txt", 'precious');
    $this->git->git(['add', '-A'], $this->git->workspace);
    $this->git->git(['-c', 'user.name=Dev', '-c', 'user.email=dev@example.com', 'commit', '-m', 'Local commit'], $this->git->workspace);
    $this->git->failCommand('origin/main..HEAD');

    expect(fn () => app(WipPreserver::class)->preserveAll($thread))->toThrow(SandboxCommandFailed::class);
});

test('an extra repository that git cannot read is never taken for a clean one', function (string $subcommand, ?string $branch) {
    $thread = pushingThread($this->git);
    $path = unreadableExtra($this->git, $thread, $branch);
    file_put_contents("{$path}/extra.txt", 'precious');
    $this->git->failCommand("-C {$path} {$subcommand}");

    expect(fn () => app(WipPreserver::class)->preserveAll($thread))->toThrow(SandboxCommandFailed::class);
})->with([
    'changed files' => ['status', 'yak/thread-branch'],
    'local commits' => ['rev-list', 'yak/thread-branch'],
    'local commits without a branch' => ['rev-list', null],
    'the staged files' => ['diff --cached --name-only', 'yak/thread-branch'],
]);

test('an extra repository that is not in the sandbox has nothing to save', function (?string $branch) {
    $thread = pushingThread($this->git);
    File::deleteDirectory(unreadableExtra($this->git, $thread, $branch));

    expect(app(WipPreserver::class)->preserveAll($thread))->toBeFalse();
})->with(['yak/thread-branch', null]);

test('the first files of a repository without commits are saved', function () {
    $thread = pushingThread($this->git);
    File::deleteDirectory("{$this->git->workspace}/.git");
    $this->git->git(['init', '-b', $this->git->branch], $this->git->workspace);
    $this->git->git(['remote', 'add', 'origin', $this->git->bare], $this->git->workspace);
    file_put_contents("{$this->git->workspace}/first.txt", 'first');

    app(WipPreserver::class)->preserveAll($thread);

    expect($this->git->git(['show', "{$this->git->branch}:first.txt"]))->toBe('first');
});

test('files that no push would save are a failure in strict mode, and are left out as before without it', function (Closure $make) {
    $thread = $make($this->git);

    expect(app(WipPreserver::class)->preserveAll($thread))->toBeFalse();
    expect(fn () => app(WipPreserver::class)->preserveAll($thread, isStrict: true))->toThrow(SandboxCommandFailed::class, WipPreserver::WITHOUT_BRANCH);
})->with([
    'a thread without a branch' => function (LocalGitSandboxManager $git): Thread {
        file_put_contents("{$git->workspace}/work.txt", 'precious');

        return pushingThread($git, ['branch' => null]);
    },
    'an extra repository without a branch' => function (LocalGitSandboxManager $git): Thread {
        $thread = pushingThread($git);
        file_put_contents(unreadableExtra($git, $thread, null) . '/extra.txt', 'precious');

        return $thread;
    },
    'files of a thread without a repository' => function (LocalGitSandboxManager $git): Thread {
        file_put_contents("{$git->workspace}/notes.txt", 'precious');

        return pushingThread($git, ['repo' => Repository::WORKSPACE_SLUG, 'branch' => null]);
    },
    'commits of a thread without a repository' => function (LocalGitSandboxManager $git): Thread {
        file_put_contents("{$git->workspace}/notes.txt", 'precious');
        $git->git(['add', '-A'], $git->workspace);
        $git->git(['-c', 'user.name=Dev', '-c', 'user.email=dev@example.com', 'commit', '-m', 'Notes'], $git->workspace);

        return pushingThread($git, ['repo' => Repository::WORKSPACE_SLUG, 'branch' => null]);
    },
]);

test('strict mode finds nothing in a checkout with only files that git ignores', function (array $attributes) {
    $thread = pushingThread($this->git, ['branch' => null, ...$attributes]);
    file_put_contents("{$this->git->workspace}/ignored.log", 'noise');

    expect(app(WipPreserver::class)->preserveAll($thread, isStrict: true))->toBeFalse();
})->with([
    'a repository' => [[]],
    'no repository' => [['repo' => Repository::WORKSPACE_SLUG]],
]);

test('the kept reason of a failure never has the text of an unexpected error', function () {
    $thread = pushingThread($this->git);
    $timeout = new ProcessTimedOutException(new SymfonyTimeout(new SymfonyProcess(['incus', 'exec', 'yak-thread-1', '--env', 'SECRET=hidden']), SymfonyTimeout::TYPE_GENERAL), Process::result());
    app()->instance(SandboxManager::class, new class($timeout) extends FakeSandboxManager
    {
        public function __construct(private readonly Throwable $failure) {}

        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            throw $this->failure;
        }
    });

    expect(fn () => app(WipPreserver::class)->preserveAll($thread))->toThrow(ProcessTimedOutException::class)
        ->and(WipPreserver::lastFailure($thread))->toBe('an unexpected error stopped it');
});

test('the failed work counts as pushed only when every repository that failed got a new commit', function () {
    $thread = pushingThread($this->git);
    $primary = ThreadRepository::factory()->role(RepositoryRole::Primary)->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'branch' => $this->git->branch, 'sandbox_path' => $this->git->workspace]);
    unreadableExtra($this->git, $thread, $this->git->branch);
    $extra = ThreadRepository::query()->where('repo', 'acme/lib')->sole();
    $this->git->failCommand('status --porcelain');

    expect(fn () => app(WipPreserver::class)->preserveAll($thread))->toThrow(SandboxCommandFailed::class);
    $primary->recordPush($thread, 'aaa1111');
    expect(WipPreserver::isPushedSinceFailure($thread))->toBeFalse();
    $extra->recordPush($thread, 'bbb1111');
    expect(WipPreserver::isPushedSinceFailure($thread))->toBeTrue();
});

test('failed work of a subagent worktree never counts as pushed', function () {
    $thread = pushingThread($this->git, ['moved_worktrees' => []]);
    $primary = ThreadRepository::factory()->role(RepositoryRole::Primary)->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'branch' => $this->git->branch, 'sandbox_path' => $this->git->workspace]);
    $this->git->failCommand('status --porcelain');
    $this->git->failCommand('worktree list');

    expect(fn () => app(WipPreserver::class)->preserveAll($thread))->toThrow(SandboxCommandFailed::class);
    $primary->recordPush($thread, 'aaa1111');

    expect(WipPreserver::isPushedSinceFailure($thread))->toBeFalse();
});
