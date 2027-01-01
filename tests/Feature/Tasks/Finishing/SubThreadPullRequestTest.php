<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\ConflictFixState;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\RemoteAudience;
use App\Services\Stacks\ChildSandboxProvisioner;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\RepositoryAccess;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/helpers.php';

/**
 * A finished turn of an implement sub-thread.
 *
 * @param  array<string, mixed>  $repository
 * @return array{0: YakTask, 1: TaskRun, 2: Thread}
 */
function tasksG7SubThreadTurn(array $repository = []): array
{
    [$task, $run, $child] = endedTurn(taskAttributes: ['source' => 'stack', 'branch_name' => 'yak/main-fix/docs'], repositoryAttributes: $repository);
    $parent = Thread::factory()->create(['repo' => 'acme/app']);
    $child->update(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => 'yak/main-fix/docs']);

    return [$task, $run, $child->refresh()];
}

it('gives an implement sub-thread in another repository its own pull request', function () {
    Queue::fake();
    $parent = Thread::factory()->create(['repo' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    // Every repository is one the person may use.
    app()->instance(RepositoryAccess::class, new class extends RepositoryAccess
    {
        public function __construct() {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(true, null);
        }
    });
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/app']);
    $spawner = app(ChildSpawner::class);

    $other = $spawner->spawn($parent, 'docs', 'Update the docs', ThreadKind::Implement, null, repo: 'acme/docs');
    $same = $spawner->spawn($parent, 'api', 'Change the api', ThreadKind::Implement, null);
    $research = $spawner->spawn($parent, 'look', 'Look around', ThreadKind::Research, null);

    expect($other->opens_pull_request)->toBeTrue()
        ->and($other->tasks()->first()->branch_name)->toBe($other->branch)
        ->and($same->opens_pull_request)->toBeFalse()
        ->and($same->tasks()->first()->branch_name)->toBeNull()
        ->and($research->opens_pull_request)->toBeFalse();
});

it('starts the branch of a sub-thread with a pull request from the newest default branch', function () {
    $parent = Thread::factory()->create(['repo' => 'acme/app']);
    $child = Thread::factory()->child($parent)->create(['repo' => 'acme/docs', 'kind' => ThreadKind::Implement, 'branch' => 'yak/main-fix/docs', 'opens_pull_request' => true, 'sandbox_state' => ThreadSandboxState::Running]);
    Repository::factory()->create(['slug' => 'acme/docs', 'default_branch' => 'main']);
    $sandbox = app(SandboxManager::class);

    (new ReflectionMethod(ChildSandboxProvisioner::class, 'checkoutBranch'))->invoke(app(ChildSandboxProvisioner::class), $child);

    expect(collect($sandbox->calls)->where('operation', 'exec')->map(fn (array $call): string => implode(' ', $call['arguments']['command']))->values()->all())
        ->toBe(['git fetch origin main', 'git checkout --force -B yak/main-fix/docs origin/main']);
});

it('pushes a sub-thread before its sandbox goes, and counts a repository without CI as green', function () {
    Queue::fake();
    $collaborators = fakeAfterTurnCollaborators();
    [, $run] = tasksG7SubThreadTurn(['ci_system' => 'none']);
    $pushesWhenRemoved = null;
    $resultsWhenRemoved = null;
    $collaborators['sandbox']->shouldReceive('destroy')->once()->andReturnUsing(function () use (&$pushesWhenRemoved, &$resultsWhenRemoved, $collaborators): void {
        $resultsWhenRemoved = Queue::pushed(ProcessCIResultJob::class)->count();
        $pushesWhenRemoved = count($collaborators['shell']->commandsMatching('git push origin yak/main-fix/docs'));
    });

    runFinisher($run, FinishRunYakTurnJob::class);

    expect([$pushesWhenRemoved, $resultsWhenRemoved])->toBe([1, 1]);
    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed === true);
});

it('checks that a conflict fix holds the base branch before the sandbox goes', function () {
    Queue::fake();
    $collaborators = fakeAfterTurnCollaborators();
    [, $run, $child] = tasksG7SubThreadTurn(['ci_system' => 'none']);
    $row = ThreadRepository::query()->updateOrCreate(['thread_id' => $child->id, 'repo' => $child->repo], [
        ...ThreadRepository::factory()->withPullRequest(214)->raw(['thread_id' => $child->id, 'repo' => $child->repo]),
        'branch' => 'yak/main-fix/docs', 'last_pushed_sha' => 'bbbbbbb2',
        'conflict_fix_state' => ConflictFixState::Fixing, 'conflict_fix_run_id' => $run->id, 'conflict_fix_head_sha' => 'aaaaaaa1',
    ]);
    $sandboxes = app(SandboxManager::class);
    $collaborators['sandbox']->shouldReceive('destroy')->once()->andReturnUsing(fn () => $sandboxes->destroy($child));

    runFinisher($run, FinishRunYakTurnJob::class);

    // A fix that counts as unresolved would keep the pushed commit here, and Yak would not try that commit again.
    expect($row->refresh())->conflict_fix_state->toBeNull()->conflict_fix_head_sha->toBe('aaaaaaa1');
});

it('removes the sandbox also when the finisher fails', function () {
    Queue::fake();
    $collaborators = fakeAfterTurnCollaborators();
    [$task, $run] = tasksG7SubThreadTurn();
    $collaborators['shell']->failCommand('git push origin');
    $collaborators['sandbox']->shouldReceive('destroy')->once();

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed);
});

it('keeps the sandbox while a turn waits on the sub-thread', function () {
    Queue::fake();
    $collaborators = fakeAfterTurnCollaborators();
    [$task, $run] = tasksG7SubThreadTurn();
    PendingSteeringMessage::query()->create(['root_task_id' => $task->id, 'text' => 'One more thing', 'source' => 'web', 'mode' => 'queue', 'author_user_id' => User::factory()->create()->id, 'author_name' => 'Jane Cooper', 'uuid' => (string) Str::uuid()]);
    $collaborators['sandbox']->shouldReceive('destroy')->never();

    runFinisher($run, FinishRunYakTurnJob::class);
});

it('pushes a sub-thread of a private main thread only once the main thread is confirmed', function (bool $isConfirmed) {
    Queue::fake();
    $shell = fakeAfterTurnCollaborators()['shell'];
    [, $run, $child] = tasksG7SubThreadTurn(['ci_system' => 'none']);
    $child->rootThread()->update(['visibility' => 'private', 'publish_acknowledged_at' => $isConfirmed ? now() : null]);

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($shell->commandsMatching('git push origin yak/main-fix/docs'))->toHaveCount($isConfirmed ? 1 : 0);
    Queue::assertPushed(ProcessCIResultJob::class, $isConfirmed ? 1 : 0);
})->with(['not confirmed' => [false], 'confirmed' => [true]]);

it('holds the pull request of a sub-thread at the co-owner gate', function () {
    configureFakeGitHubApp();
    Bus::fake([SendCoOwnerMessagesJob::class]);
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n", 'risk-profile.yml' => concernsYaml()]);
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/o/r/compare/*' => Http::response(['files' => [['filename' => 'AGENTS.md', 'status' => 'modified', 'additions' => 4, 'deletions' => 1]]]),
        'api.github.com/repos/o/r/*' => Http::response([]),
    ]);
    [$task, , $child] = tasksG7SubThreadTurn(['github_full_name' => 'o/r', 'default_branch' => 'main']);
    $task->update(['status' => TaskStatus::AwaitingCi, 'started_by_user_id' => null]);

    CreatePullRequestJob::dispatchSync($task->fresh());

    expect($task->fresh()->pr_url)->toBeNull()->and($task->fresh()->status)->toBe(TaskStatus::AwaitingCoOwner);
});
