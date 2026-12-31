<?php

use App\Enums\GitHubVisibility;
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
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\UnpushedCommits;
use App\Services\Threads\WipPreserver;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Tests\Support\LocalGitSandboxManager;

require_once __DIR__ . '/helpers.php';

beforeEach(fn () => Queue::fake());

/**
 * A private main thread that its owner has not agreed to publish, and a sub-thread with a running sandbox and a branch.
 *
 * @return array{root: Thread, child: Thread}
 */
function tasksG7HeldFamily(string $branch = 'yak/thread-branch', string $path = '/workspace'): array
{
    Repository::factory()->create(['slug' => 'acme/app', 'default_branch' => 'main', 'ci_system' => 'none']);
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    $root = Thread::factory()->private(User::factory()->create(['name' => 'Jane Cooper']))->create(['repo' => 'acme/app']);
    $child = Thread::factory()->child($root)->create([
        'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => $branch, 'name' => 'docs',
        'sandbox_container' => 'yak-thread-docs', 'sandbox_state' => ThreadSandboxState::Running,
    ]);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary, 'branch' => $branch, 'sandbox_path' => $path]);

    return ['root' => $root, 'child' => $child];
}

it('holds a private family back until its owner agreed, and a teleport of the owner lets only that thread go', function () {
    ['root' => $root, 'child' => $child] = tasksG7HeldFamily();
    expect(ThreadPublishGuard::holdsBack($root))->toBeTrue()->and(ThreadPublishGuard::holdsBack($child))->toBeTrue();

    Teleport::factory()->create(['thread_id' => $root->id, 'user_id' => $root->effectiveOwnerUserId()]);

    expect(ThreadPublishGuard::holdsBack($root->fresh()))->toBeFalse()->and(ThreadPublishGuard::holdsBack($child->fresh()))->toBeTrue();

    ThreadPublishGuard::acknowledge($root);

    expect(ThreadPublishGuard::holdsBack($child->fresh()))->toBeFalse();
});

it('publishes nothing for a repository that is public, unless the thread works within the limits of one', function (string $repository, ?string $pushed, bool $goesOut) {
    // The thread started while the repository was not public yet, so it works without the limits.
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    Repository::factory()->create(['slug' => $repository, 'github_visibility' => GitHubVisibility::Public]);
    $wasPublished = false;

    $isAllowed = ThreadPublishGuard::publish($thread, function () use (&$wasPublished): void {
        $wasPublished = true;
    }, $pushed);

    expect([$isAllowed, $wasPublished])->toBe([$goesOut, $goesOut]);
})->with([
    'the repository of the thread became public' => ['acme/app', null, false],
    'an extra repository is public' => ['acme/site', 'acme/site', false],
    'a public repository that is not pushed' => ['acme/site', null, true],
]);

it('lets nothing go out for a teleport of somebody else, or one that went nowhere', function (bool $isOwner, TeleportState $state) {
    ['root' => $root] = tasksG7HeldFamily();
    Teleport::factory()->inState($state)->create(['thread_id' => $root->id, 'user_id' => $isOwner ? $root->effectiveOwnerUserId() : User::factory()->create()->id]);

    expect(ThreadPublishGuard::holdsBack($root->fresh()))->toBeTrue();
})->with([
    'a co-worker' => [false, TeleportState::Completed],
    'cancelled' => [true, TeleportState::Cancelled],
    'failed' => [true, TeleportState::Failed],
    'expired' => [true, TeleportState::Expired],
]);

/**
 * Every path that works on the files in the sandbox and can push them.
 *
 * @return array<string, Closure>
 */
function tasksG7PushPaths(Thread $thread, LocalGitSandboxManager $git): array
{
    $joined = fn (): ThreadRepository => ThreadRepository::query()->firstOrCreate(['thread_id' => $thread->id, 'repo' => 'acme/docs'], ['role' => RepositoryRole::Changes, 'branch' => 'yak/joined', 'sandbox_path' => $git->workspace, 'setup_status' => 'ready']);

    return [
        'work in progress' => fn () => app(WipPreserver::class)->preserveAll($thread),
        'end of a turn' => fn () => app(UnpushedCommits::class)->push($thread),
        'a push of the branch' => fn () => app(EnsurePushedBranch::class)->pushIfBehind($thread, $git->workspace, $git->branch),
        'a repository that joined' => function () use ($thread, $joined): void {
            $joined();
            app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);
        },
        'work in progress of a repository that joined' => fn () => app(RepositoryWip::class)->preserve($thread, $joined()),
        'stop' => fn () => app(ThreadSandbox::class)->stop($thread, true),
        'removal' => fn () => app(ThreadSandbox::class)->destroy($thread),
        'close by a person' => fn () => app(ThreadCloser::class)->close($thread, 'manual'),
    ];
}

it('pushes nothing for a held family, whichever path works on the files in the sandbox', function (string $member) {
    Sleep::fake();
    $git = tasksG7Git();
    $thread = tasksG7HeldFamily($git->branch, $git->workspace)[$member];

    if ($member === 'root') {
        $thread->update(['branch' => $git->branch, 'sandbox_container' => 'yak-thread-root', 'sandbox_state' => ThreadSandboxState::Running]);
        ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary, 'branch' => $git->branch, 'sandbox_path' => $git->workspace]);
    }

    tasksG7Commit($git, 'work.txt');
    $commit = $git->git(['rev-parse', 'HEAD'], $git->workspace);
    $thread->refresh();

    foreach (tasksG7PushPaths($thread, $git) as $path => $work) {
        // An earlier path stops the sandbox and records the hold, which would let a later one return early.
        if ($git->state($thread) === ThreadSandboxState::Stopped) {
            $git->start($thread);
        }

        $thread->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'unpushed_commits_error' => null])->save();
        $work();

        expect([$path => tasksG7Branches($git)])->toBe([$path => ['main']]);
    }

    expect($git->git(['cat-file', '-t', $commit], $git->workspace))->toBe('commit')
        ->and(array_column($git->calls, 'operation'))->not->toContain('destroy')
        ->and($thread->fresh()->unpushed_commits_error)->toBe(ThreadPublishGuard::HELD_MESSAGE);

    tasksG7RemoveGit($git);
})->with(['root', 'child']);

it('pushes no key that Claude could see, whichever path works on the files in the sandbox, and pushes when it saw none', function (string $path, bool $isVisible) {
    Sleep::fake();
    $git = tasksG7Git();
    $thread = tasksG7HeldFamily($git->branch, $git->workspace)['child'];
    ThreadPublishGuard::acknowledge($thread->rootThread());
    ThreadSecret::factory()->when($isVisible, fn ($secrets) => $secrets->visible())->create(['root_thread_id' => $thread->root_thread_id]);
    tasksG7Commit($git, 'work.txt');

    // The test machine has no key files, and a check that cannot run stops the push like a key that it finds.
    rescue(tasksG7PushPaths($thread->refresh(), $git)[$path], report: false);

    $isVisible
        ? expect(tasksG7Branches($git))->toBe(['main'])
        : expect(tasksG7Branches($git))->not->toBe(['main']);

    tasksG7RemoveGit($git);
})->with([
    'work in progress', 'end of a turn', 'a push of the branch', 'a repository that joined',
    'work in progress of a repository that joined', 'stop', 'removal', 'close by a person',
])->with(['a key that Claude sees' => [true], 'a hidden key' => [false]]);

it('ends a turn without a push when a commit holds a key that Claude could see', function (string $job, TaskRunKind $kind) {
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

it('commits what a held thread left loose in an extra repository, except after a turn that was stopped halfway', function (bool $commitsLooseFiles) {
    $git = tasksG7Git();
    ['child' => $thread] = tasksG7HeldFamily($git->branch, $git->workspace);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => 'yak/joined', 'sandbox_path' => $git->workspace, 'setup_status' => 'ready']);
    $head = $git->git(['rev-parse', 'HEAD'], $git->workspace);
    file_put_contents("{$git->workspace}/stub.txt", 'test setup');

    app(UnpushedCommits::class)->pushAfterTurn($thread, $commitsLooseFiles);

    expect($git->git(['rev-parse', 'HEAD'], $git->workspace) !== $head)->toBe($commitsLooseFiles)
        ->and(tasksG7Branches($git))->toBe(['main']);

    tasksG7RemoveGit($git);
})->with(['completed' => [true], 'stopped' => [false]]);

it('ends a turn of a held thread without a push, without CI and without a pull request', function (string $job, TaskRunKind $kind, bool $isChild) {
    $shell = fakeAfterTurnCollaborators()['shell'];
    [$task, $run, $thread] = endedTurn(repositoryAttributes: ['ci_system' => 'none'], kind: $kind);
    $owner = User::factory()->create();
    $isChild
        ? $thread->update(['parent_thread_id' => ($root = Thread::factory()->private($owner)->create())->id, 'root_thread_id' => $root->id, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => 'yak/test-1'])
        : $thread->update(['visibility' => 'private', 'owner_user_id' => $owner->id, 'branch' => 'yak/test-1']);

    runFinisher($run, $job);

    expect($shell->commandsMatching('git push'))->toBe([])
        ->and($task->fresh()->status)->toBe(TaskStatus::Success);
    Queue::assertNotPushed(ProcessCIResultJob::class);
    Queue::assertNotPushed(CreatePullRequestJob::class);
})->with([
    'first turn of a sub-thread' => [FinishRunYakTurnJob::class, TaskRunKind::Initial, true],
    'first turn of a main thread' => [FinishRunYakTurnJob::class, TaskRunKind::Initial, false],
    'retry of a main thread' => [FinishRetryTurnJob::class, TaskRunKind::Retry, false],
    'follow-up of a sub-thread' => [FinishFollowUpTurnJob::class, TaskRunKind::FollowUp, true],
]);

it('opens no pull request from a job for a held thread', function () {
    Http::fake();
    ['child' => $child] = tasksG7HeldFamily();
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/app', 'branch_name' => $child->branch, 'status' => TaskStatus::Running]);
    $row = ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/docs', 'role' => RepositoryRole::Changes, 'branch' => 'yak/joined']);

    app()->call([new CreatePullRequestJob($task), 'handle']);
    app()->call([new OpenRepositoryPullRequestJob($row->id), 'handle']);

    Http::assertNothingSent();
    expect($task->fresh()->pr_url)->toBeNull()->and($row->fresh()->pull_request_url)->toBeNull();
});

it('keeps publishing a private thread that already had a pull request before the update', function () {
    [$opened, $openedByTask, $unpublished] = Thread::factory()->private()->count(3)->create()->all();
    $team = Thread::factory()->create();
    ThreadRepository::factory()->create(['thread_id' => $opened->id, 'pull_request_url' => 'https://github.com/acme/app/pull/1', 'pull_request_number' => 1]);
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

it('tells a thread that is held back not to push a branch by itself', function () {
    $rule = 'do not push any branch or tag at all';
    $private = Thread::factory()->private()->create();
    $promptOf = fn (Thread $thread): string => YakPromptBuilder::systemPrompt(YakTask::factory()->create(['thread_id' => $thread->id]), thread: $thread->fresh());

    expect($promptOf($private))->toContain($rule)->and($promptOf(Thread::factory()->create()))->not->toContain($rule);

    $private->update(['publish_acknowledged_at' => now()]);
    expect($promptOf($private))->not->toContain($rule);
});
