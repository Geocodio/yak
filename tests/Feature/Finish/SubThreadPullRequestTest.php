<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\ConflictFixState;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Jobs\AfterTurn\FinishRunYakTurnJob;
use App\Jobs\ProcessCIResultJob;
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
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->collaborators = fakeAfterTurnCollaborators();
    $this->shell = $this->collaborators['shell'];
});

/**
 * A finished turn of an implement sub-thread in its own repository.
 *
 * @return array{0: YakTask, 1: TaskRun, 2: Thread}
 */
function endedSubThreadTurn(array $thread = [], array $repository = []): array
{
    [$task, $run, $child] = endedTurn(taskAttributes: ['source' => 'stack', 'branch_name' => 'yak/main-fix/docs'], repositoryAttributes: $repository);
    $parent = Thread::factory()->create(['repo' => 'acme/app']);
    $child->update(['parent_thread_id' => $parent->id, 'root_thread_id' => $parent->id, 'kind' => ThreadKind::Implement, 'opens_pull_request' => true, 'branch' => 'yak/main-fix/docs', ...$thread]);

    return [$task, $run, $child->refresh()];
}

it('an implement sub-thread in another repository opens its own pull request', function () {
    $parent = Thread::factory()->create(['repo' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    app()->instance(RepositoryAccess::class, new class(true, null) extends RepositoryAccess
    {
        public function __construct(private bool $allowed, private ?string $reason) {}

        public function lookup(string $slug, RemoteAudience $audience): array
        {
            return ['result' => $this->check($slug), 'state' => 'ready'];
        }

        public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
        {
            return new RepositoryAccessResult(true, null);
        }
    });
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/app', 'role' => 'primary']);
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

it('a sub-thread that opens a pull request starts its branch from the newest default branch', function () {
    $parent = Thread::factory()->create(['repo' => 'acme/app']);
    $child = Thread::factory()->child($parent)->create(['repo' => 'acme/docs', 'kind' => ThreadKind::Implement, 'branch' => 'yak/main-fix/docs', 'opens_pull_request' => true, 'sandbox_state' => ThreadSandboxState::Running]);
    Repository::factory()->create(['slug' => 'acme/docs', 'default_branch' => 'main']);
    $sandbox = app(SandboxManager::class);

    (new ReflectionMethod(ChildSandboxProvisioner::class, 'checkoutBranch'))->invoke(app(ChildSandboxProvisioner::class), $child);

    $commands = collect($sandbox->calls)->where('operation', 'exec')->map(fn (array $call): string => implode(' ', $call['arguments']['command']))->values();
    expect($commands->all())->toBe(['git fetch origin main', 'git checkout --force -B yak/main-fix/docs origin/main']);
});

it('a sub-thread in another repository opens its pull request before its sandbox goes', function () {
    [$task, $run, $child] = endedSubThreadTurn(repository: ['ci_system' => 'none']);
    $pushesWhenRemoved = null;
    $this->collaborators['sandbox']->shouldReceive('destroy')->once()->andReturnUsing(function () use (&$pushesWhenRemoved): void {
        $pushesWhenRemoved = count($this->shell->commandsMatching('git push origin yak/main-fix/docs'));
        Queue::assertPushed(ProcessCIResultJob::class);
    });

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($pushesWhenRemoved)->toBe(1);
});

it('checks that a conflict fix holds the base branch before the sandbox goes', function () {
    [, $run, $child] = endedSubThreadTurn(repository: ['ci_system' => 'none']);
    $row = ThreadRepository::query()->updateOrCreate(['thread_id' => $child->id, 'repo' => $child->repo], [
        ...ThreadRepository::factory()->withPullRequest(214)->raw(['thread_id' => $child->id, 'repo' => $child->repo]),
        'branch' => 'yak/main-fix/docs', 'last_pushed_sha' => 'bbbbbbb2',
        'conflict_fix_state' => ConflictFixState::Fixing, 'conflict_fix_run_id' => $run->id, 'conflict_fix_head_sha' => 'aaaaaaa1',
    ]);
    $sandboxes = app(SandboxManager::class);
    $this->collaborators['sandbox']->shouldReceive('destroy')->once()->andReturnUsing(fn () => $sandboxes->destroy($child));

    runFinisher($run, FinishRunYakTurnJob::class);

    // A fix that counts as unresolved would keep the pushed commit here, and Yak would not try that commit again.
    expect($row->refresh())->conflict_fix_state->toBeNull()->conflict_fix_head_sha->toBe('aaaaaaa1');
});

it('the sandbox goes also when the finisher fails', function () {
    [$task, $run, $child] = endedSubThreadTurn();
    $this->shell->failCommand('git push origin');
    $this->collaborators['sandbox']->shouldReceive('destroy')->once();

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($task->refresh()->status->value)->toBe('failed');
});

it('the sandbox stays while a turn waits on the sub-thread', function () {
    [$task, $run, $child] = endedSubThreadTurn();
    PendingSteeringMessage::query()->create(['root_task_id' => $task->id, 'text' => 'One more thing', 'source' => 'web', 'mode' => 'queue', 'author_user_id' => User::factory()->create()->id, 'author_name' => 'Jane Cooper', 'uuid' => (string) Str::uuid()]);
    $this->collaborators['sandbox']->shouldReceive('destroy')->never();

    runFinisher($run, FinishRunYakTurnJob::class);
});

it('a repository without CI counts as green', function () {
    [, $run] = endedSubThreadTurn(repository: ['ci_system' => 'none']);

    runFinisher($run, FinishRunYakTurnJob::class);

    Queue::assertPushed(ProcessCIResultJob::class, fn (ProcessCIResultJob $job): bool => $job->passed === true);
});

it('a sub-thread of a private main thread pushes nothing until its owner confirms the publish', function () {
    [$task, $run, $child] = endedSubThreadTurn(repository: ['ci_system' => 'none']);
    $child->rootThread()->update(['visibility' => 'private']);

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($this->shell->commandsMatching('git push origin yak/main-fix/docs'))->toBe([]);
    Queue::assertNotPushed(ProcessCIResultJob::class);
});

it('a sub-thread of a private main thread pushes once the main thread is confirmed', function () {
    [$task, $run, $child] = endedSubThreadTurn(repository: ['ci_system' => 'none']);
    $child->rootThread()->update(['visibility' => 'private', 'publish_acknowledged_at' => now()]);

    runFinisher($run, FinishRunYakTurnJob::class);

    expect($this->shell->commandsMatching('git push origin yak/main-fix/docs'))->toHaveCount(1);
});

it('confirming the main thread lets every sub-thread of the family publish', function () {
    $root = Thread::factory()->create(['visibility' => 'private']);
    $child = Thread::factory()->child($root)->create();

    expect(ThreadPublishGuard::holdsBack($child))->toBeTrue();

    ThreadPublishGuard::acknowledge($root);

    expect(ThreadPublishGuard::holdsBack($child->refresh()))->toBeFalse();
});
