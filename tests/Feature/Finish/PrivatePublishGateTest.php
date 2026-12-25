<?php

use App\Enums\RepositoryRole;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\TeleportState;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishRetryTurnJob;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSecret;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Teleport\RepositoryWip;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\UnpushedCommits;
use App\Services\Threads\WipPreserver;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Symfony\Component\Finder\Finder;
use Tests\Support\FakeSessionFileSync;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    Sleep::fake();
    app()->instance(SessionFileSync::class, new FakeSessionFileSync);
    $this->tempDir = sys_get_temp_dir() . '/yak-gate-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);

    $credentials = Mockery::mock(ThreadGitHubCredentials::class);
    $credentials->shouldReceive('ensureFresh', 'expire', 'refresh');
    app()->instance(ThreadGitHubCredentials::class, $credentials);
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

/** How often each file of app/ names a `git push`, comments left out. */
function gitPushPlaces(): array
{
    $places = [];

    foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        $code = implode('', array_map(
            fn (array|string $token): string => is_string($token) ? $token : (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]),
            token_get_all($file->getContents()),
        ));
        $count = preg_match_all("/git push\b|'push'\s*,\s*'origin'/", $code);

        if ($count > 0) {
            $places[str_replace('\\', '/', $file->getRelativePathname())] = ['pushes' => $count, 'gates' => substr_count($code, 'ThreadPublishGuard::publish('), 'keyChecks' => substr_count($code, 'SecretPushGuard::class)->refusal')];
        }
    }

    ksort($places);

    return $places;
}

it('every git push of Yak goes through the private publish gate and the check for shared keys', function () {
    // A new push belongs inside ThreadPublishGuard::publish(), after SecretPushGuard, and then in this list.
    expect(gitPushPlaces())->toBe([
        'Jobs/Concerns/FinishesAgentRuns.php' => ['pushes' => 1, 'gates' => 1, 'keyChecks' => 1],
        'Jobs/Concerns/ResumesAgentOnExistingBranch.php' => ['pushes' => 2, 'gates' => 2, 'keyChecks' => 2],
        'Services/Teleport/EnsurePushedBranch.php' => ['pushes' => 1, 'gates' => 1, 'keyChecks' => 1],
        'Services/Teleport/TeleportWorktrees.php' => ['pushes' => 2, 'gates' => 1, 'keyChecks' => 1],
        'Services/Threads/PullRequests/ThreadRepositoryPullRequests.php' => ['pushes' => 1, 'gates' => 1, 'keyChecks' => 1],
        'Services/Threads/WipPush.php' => ['pushes' => 3, 'gates' => 1, 'keyChecks' => 1],
    ]);
});

/** A commit in the sandbox that GitHub does not have. */
function commitInSandbox(LocalGitSandboxManager $git, string $file = 'work.txt'): string
{
    file_put_contents("{$git->workspace}/{$file}", "{$file}\n");
    $git->git(['add', '-A'], $git->workspace);
    $git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', "Add {$file}"], $git->workspace);

    return $git->git(['rev-parse', 'HEAD'], $git->workspace);
}

/**
 * A private main thread that its owner has not agreed to publish, and a sub-thread with a running sandbox and a branch.
 *
 * @return array{root: Thread, child: Thread}
 */
function heldFamily(LocalGitSandboxManager $git, ThreadSandboxState $state = ThreadSandboxState::Running): array
{
    Repository::query()->where('slug', 'acme/app')->exists() || Repository::factory()->create(['slug' => 'acme/app', 'default_branch' => 'main', 'ci_system' => 'none']);
    Repository::query()->where('slug', 'acme/docs')->exists() || Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $root = Thread::factory()->private(User::factory()->create(['name' => 'Jane Cooper']))->create(['repo' => 'acme/app']);
    $child = Thread::factory()->child($root)->create([
        'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => $git->branch, 'name' => 'docs',
        'sandbox_container' => 'yak-thread-docs', 'sandbox_state' => $state,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary, 'branch' => $git->branch, 'sandbox_path' => $git->workspace]);

    return ['root' => $root, 'child' => $child];
}

/** The branches that the repository on GitHub has. */
function branchesOnGitHub(LocalGitSandboxManager $git): array
{
    return array_values(array_filter(array_map(trim(...), explode("\n", $git->git(['branch', '--format=%(refname:short)'])))));
}

it('holds a private main thread back too, until its owner agreed', function () {
    ['root' => $root, 'child' => $child] = heldFamily($this->git);

    expect(ThreadPublishGuard::holdsBack($root))->toBeTrue()->and(ThreadPublishGuard::holdsBack($child))->toBeTrue();

    ThreadPublishGuard::acknowledge($root);

    expect(ThreadPublishGuard::holdsBack($root))->toBeFalse()->and(ThreadPublishGuard::holdsBack($child->fresh()))->toBeFalse();
});

it('lets a thread go out that a person moves between a computer and Yak, but not its sub-threads', function () {
    ['root' => $root, 'child' => $child] = heldFamily($this->git);
    Teleport::factory()->create(['thread_id' => $root->id, 'user_id' => $root->effectiveOwnerUserId()]);

    expect(ThreadPublishGuard::holdsBack($root->fresh()))->toBeFalse()->and(ThreadPublishGuard::holdsBack($child->fresh()))->toBeTrue();
});

it('a teleport of somebody else, or one that went nowhere, lets nothing go out', function (bool $isOwner, TeleportState $state) {
    ['root' => $root] = heldFamily($this->git);
    Teleport::factory()->inState($state)->create(['thread_id' => $root->id, 'user_id' => $isOwner ? $root->effectiveOwnerUserId() : User::factory()->create(['name' => 'Sam Lee'])->id]);

    expect(ThreadPublishGuard::holdsBack($root->fresh()))->toBeTrue();
})->with([
    'a co-worker' => [false, TeleportState::Completed],
    'cancelled' => [true, TeleportState::Cancelled],
    'failed' => [true, TeleportState::Failed],
    'expired' => [true, TeleportState::Expired],
]);

it('no path that works on files in the sandbox pushes for a held family', function (string $member, Closure $path) {
    $thread = heldFamily($this->git)[$member];

    if ($member === 'root') {
        $thread->update(['branch' => $this->git->branch, 'sandbox_container' => 'yak-thread-root', 'sandbox_state' => ThreadSandboxState::Running]);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary, 'branch' => $this->git->branch, 'sandbox_path' => $this->git->workspace]);
    }

    $commit = commitInSandbox($this->git);

    $path($thread->refresh(), $this->git);

    expect(branchesOnGitHub($this->git))->toBe(['main'])
        ->and($this->git->git(['cat-file', '-t', $commit], $this->git->workspace))->toBe('commit')
        ->and(array_column($this->git->calls, 'operation'))->not->toContain('destroy')
        ->and($thread->fresh()->unpushed_commits_error)->not->toBeNull();
})->with(['root', 'child'])->with('paths that push files of the sandbox');

dataset('paths that push files of the sandbox', [
    'work in progress' => [fn (Thread $thread) => app(WipPreserver::class)->preserveAll($thread)],
    'stop' => [fn (Thread $thread) => app(ThreadSandbox::class)->stop($thread, true)],
    'removal' => [fn (Thread $thread) => app(ThreadSandbox::class)->destroy($thread)],
    'close by a person' => [fn (Thread $thread) => app(ThreadCloser::class)->close($thread, 'manual')],
    'end of a turn' => [fn (Thread $thread) => app(UnpushedCommits::class)->push($thread)],
    'a push of the branch' => [fn (Thread $thread, LocalGitSandboxManager $git) => app(EnsurePushedBranch::class)->pushIfBehind($thread, $git->workspace, $git->branch)],
    'a repository that joined' => [function (Thread $thread, LocalGitSandboxManager $git): void {
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => 'yak/joined', 'sandbox_path' => $git->workspace, 'setup_status' => 'ready']);
        app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);
    }],
    'work in progress of a repository that joined' => [function (Thread $thread, LocalGitSandboxManager $git): void {
        $row = ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => 'yak/joined', 'sandbox_path' => $git->workspace, 'setup_status' => 'ready']);
        app(RepositoryWip::class)->preserve($thread, $row);
    }],
]);

it('no path that works on files in the sandbox pushes a key that Claude could see', function (Closure $path) {
    $thread = heldFamily($this->git)['child'];
    ThreadPublishGuard::acknowledge($thread->rootThread());
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $thread->root_thread_id]);
    commitInSandbox($this->git);

    // The test machine has no key files, and a check that cannot run stops the push like a key that it finds.
    rescue(fn () => $path($thread->refresh(), $this->git), report: false);
    expect(branchesOnGitHub($this->git))->toBe(['main']);
})->with('paths that push files of the sandbox');

it('the same paths push when Claude has seen no key', function (Closure $path) {
    $thread = heldFamily($this->git)['child'];
    ThreadPublishGuard::acknowledge($thread->rootThread());
    ThreadSecret::factory()->create(['root_thread_id' => $thread->root_thread_id]);
    commitInSandbox($this->git);

    rescue(fn () => $path($thread->refresh(), $this->git), report: false);
    expect(branchesOnGitHub($this->git))->not->toBe(['main']);
})->with('paths that push files of the sandbox');

it('a turn does not push a key that Claude could see', function (string $job, TaskRunKind $kind) {
    $shell = fakeAfterTurnCollaborators()['shell'];
    [$task, $run, $thread] = endedTurn(repositoryAttributes: ['ci_system' => 'none'], kind: $kind);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $thread->id]);
    $shell->failCommand('yak-check-commits', 'A commit holds a key that a person shared with this thread', 3);

    rescue(fn () => runFinisher($run, $job), report: false);

    // It names the branch that is pushed: Claude can have left another one checked out.
    expect($shell->commandsMatching("'yak-check-commits' '{$task->branch_name}'"))->not->toBe([])
        ->and($shell->commandsMatching('git push'))->toBe([])
        ->and($task->fresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->fresh()->error_log)->toContain('A commit holds a key');
})->with([
    'first turn' => [FinishRunYakTurnJob::class, TaskRunKind::Initial],
    'retry' => [FinishRetryTurnJob::class, TaskRunKind::Retry],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
]);

it('a turn of a held thread ends without a push, without CI and without a pull request', function (string $job, TaskRunKind $kind, bool $isChild) {
    $shell = fakeAfterTurnCollaborators()['shell'];
    [$task, $run, $thread] = endedTurn(repositoryAttributes: ['ci_system' => 'none'], kind: $kind);
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $isChild
        ? $thread->update(['parent_thread_id' => ($root = Thread::factory()->private($owner)->create())->id, 'root_thread_id' => $root->id, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => 'yak/test-1'])
        : $thread->update(['visibility' => 'private', 'owner_user_id' => $owner->id, 'branch' => 'yak/test-1']);

    runFinisher($run, $job);

    expect($shell->commandsMatching('git push'))->toBe([])
        ->and($task->fresh()->status)->toBe(TaskStatus::Success);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    Queue::assertNotPushed(CreatePullRequestJob::class);
})->with([
    'first turn' => [FinishRunYakTurnJob::class, TaskRunKind::Initial],
    'retry' => [FinishRetryTurnJob::class, TaskRunKind::Retry],
    'follow-up' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp],
])->with(['sub-thread' => true, 'main thread' => false]);

it('no job opens a pull request for a held thread', function () {
    Http::fake();
    ['child' => $child] = heldFamily($this->git);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'branch_name' => $this->git->branch, 'status' => TaskStatus::Running]);
    $row = ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => 'yak/joined', 'setup_status' => 'ready']);

    app()->call([new CreatePullRequestJob($task), 'handle']);
    app()->call([new OpenRepositoryPullRequestJob($row->id), 'handle']);

    Http::assertNothingSent();
    expect($task->fresh()->pr_url)->toBeNull()->and($row->fresh()->pull_request_url)->toBeNull();
});

it('a private thread that already had a pull request keeps publishing after the update', function () {
    [$opened, $openedByTask, $unpublished] = Thread::factory()->private()->count(3)->create()->all();
    $team = Thread::factory()->create();
    ThreadRepository::factory()->create(['thread_id' => $opened->id, 'role' => RepositoryRole::Primary, 'pull_request_url' => 'https://github.com/acme/app/pull/1', 'pull_request_number' => 1]);
    YakTask::factory()->create(['thread_id' => $openedByTask->id, 'pr_url' => 'https://github.com/acme/app/pull/2']);
    $migration = require database_path('migrations/2026_12_31_000017_add_publish_acknowledged_at_to_threads.php');

    $migration->down();
    $migration->up();
    $migration->up();

    expect(ThreadPublishGuard::holdsBack($opened->fresh()))->toBeFalse()
        ->and(ThreadPublishGuard::holdsBack($openedByTask->fresh()))->toBeFalse()
        ->and(ThreadPublishGuard::holdsBack($unpublished->fresh()))->toBeTrue()
        ->and($team->fresh()->publish_acknowledged_at)->toBeNull();
});

it('a thread that is held back is told not to push a branch by itself', function () {
    $rule = 'do not push any branch or tag at all';
    $private = Thread::factory()->private()->create();
    $promptOf = fn (Thread $thread): string => YakPromptBuilder::systemPrompt(YakTask::factory()->create(['thread_id' => $thread->id]), thread: $thread->fresh());

    expect($promptOf($private))->toContain($rule)->and($promptOf(Thread::factory()->create()))->not->toContain($rule);

    $private->update(['publish_acknowledged_at' => now()]);
    expect($promptOf($private))->not->toContain($rule);
});

it('commits what a held thread left loose in an extra repository, except after a turn that was stopped halfway', function (bool $commitsLooseFiles) {
    ['child' => $thread] = heldFamily($this->git);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => 'yak/joined', 'sandbox_path' => $this->git->workspace, 'setup_status' => 'ready']);
    $head = $this->git->git(['rev-parse', 'HEAD'], $this->git->workspace);
    file_put_contents("{$this->git->workspace}/stub.txt", 'test setup');

    app(UnpushedCommits::class)->pushAfterTurn($thread, $commitsLooseFiles);

    expect($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace) !== $head)->toBe($commitsLooseFiles);
})->with([true, false]);
