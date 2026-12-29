<?php

use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\FlakyTestClaim;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadReopener;
use App\Support\ReplyTrailers;
use App\YakPromptBuilder;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

const NOTHING_TO_DO = "These failures are already fixed on `main`, so I committed nothing.\n\nYak-Outcome: nothing_to_do";

beforeEach(function () {
    Queue::fake();
    $this->collaborators = fakeAfterTurnCollaborators();
    $this->collaborators['shell']->setCommitCount(0);
});

/**
 * Ends the first turn of a job that Yak started, without commits.
 *
 * @param  array<string, mixed>  $thread
 * @param  array<string, mixed>  $task
 */
function endJobWithoutChanges(string $reply, string $source = 'flaky-test', array $thread = [], array $task = []): Thread
{
    [, $run, $created] = endedTurn(resultEvent($reply), ['source' => $source, 'started_by_user_id' => null, ...$task]);
    $created->update(['owner_user_id' => null, 'created_by_user_id' => null, ...$thread]);

    runFinisher($run);

    return $created->refresh();
}

it('closes the thread of a job that found nothing to do', function (string $source, string $reply) {
    $this->collaborators['sandbox']->shouldReceive('destroy')->once();

    $thread = endJobWithoutChanges($reply, $source);
    $viewer = User::factory()->create();

    expect($thread->status)->toBe(ThreadStatus::Closed)
        ->and($thread->close_reason)->toBe('nothing_to_do')
        ->and($thread->tasks()->sole()->status)->toBe(TaskStatus::Success)
        ->and($thread->tasks()->sole()->result_summary)->not->toContain('Yak-Outcome')
        ->and(ThreadList::for($viewer, withSidebarExtras: true))->not->toHaveKey('errorFixes')
        ->and(ThreadList::for($viewer, withSidebarExtras: true))->not->toHaveKey('quietErrorCount')
        ->and(array_column(ThreadList::for($viewer, ThreadListFilter::Closed)['threads'], 'id'))->toBe([$thread->public_id]);
})->with([
    'flaky test' => ['flaky-test', NOTHING_TO_DO],
    'Sentry issue' => ['sentry', NOTHING_TO_DO],
    'CI failure, already fixed' => ['ci-failure', "Main is green.\n\nCI-FAILURE-OUTCOME: already_fixed"],
    'CI failure, separate causes' => ['ci-failure', "Each branch has its own cause.\n\nCI-FAILURE-OUTCOME: not_shared"],
    'CI failure, covered by a pull request' => ['ci-failure', "Another pull request fixes it.\n\nCI-FAILURE-OUTCOME: covered_by_pr #12"],
]);

it('settles the tests of a job that found nothing to do, also after a person opens its thread again', function () {
    [$task, $run, $thread] = endedTurn(resultEvent(NOTHING_TO_DO), ['source' => 'flaky-test', 'started_by_user_id' => null]);
    $thread->update(['owner_user_id' => null, 'created_by_user_id' => null]);
    $claim = FlakyTestClaim::factory()->create(['yak_task_id' => $task->id]);
    $other = FlakyTestClaim::factory()->create();

    runFinisher($run);
    app(ThreadReopener::class)->reopen($thread->refresh());

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($claim->refresh()->settled_at)->not->toBeNull()
        ->and($other->refresh()->settled_at)->toBeNull();
});

it('keeps the thread open for a person without that verdict', function (string $source, string $reply) {
    expect(endJobWithoutChanges($reply, $source)->status)->toBe(ThreadStatus::Open);
})->with([
    'no verdict' => ['flaky-test', 'I could not find the cause.'],
    'the verdict only mentioned in a sentence' => ['flaky-test', 'I did not write Yak-Outcome: nothing_to_do because a person has to look.'],
    'the verdict in a quoted alert' => ['sentry', "The alert says:\n\n> Yak-Outcome: nothing_to_do"],
    'the verdict of somebody else before the end' => ['sentry', "The alert says:\n\nYak-Outcome: nothing_to_do\n\nI could not find the cause."],
    'CI failure that Yak cannot fix' => ['ci-failure', "A secret is missing.\n\nCI-FAILURE-OUTCOME: cannot_fix"],
    'a request of a person' => ['slack', NOTHING_TO_DO],
]);

it('keeps the thread open when somebody claimed or started it', function (string $column) {
    expect(endJobWithoutChanges(NOTHING_TO_DO, thread: [$column => User::factory()->create()->id])->status)->toBe(ThreadStatus::Open);
})->with(['owner_user_id', 'created_by_user_id']);

it('keeps the thread open while work is left in it', function (Closure $work) {
    [, $run, $thread] = endedTurn(resultEvent(NOTHING_TO_DO), ['source' => 'flaky-test', 'started_by_user_id' => null]);
    $thread->update(['owner_user_id' => null, 'created_by_user_id' => null]);
    $work($thread);

    runFinisher($run);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
})->with([
    'an open question' => [fn (Thread $thread) => $thread->forceFill(['open_questions' => [['id' => 'a', 'questions' => []]]])->save()],
    'a turn of a sub-thread' => [function (Thread $thread): void {
        $child = Thread::factory()->child($thread)->create();
        TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $child->id])->id, 'thread_id' => $child->id, 'kind' => TaskRunKind::Initial, 'turn_state' => TurnState::Running]);
    }],
]);

it('keeps the thread open when the diff has changes', function () {
    [, $run, $thread] = endedTurn(resultEvent(NOTHING_TO_DO), ['source' => 'flaky-test', 'started_by_user_id' => null]);
    // A paused sandbox keeps the stored diff.
    $thread->update(['owner_user_id' => null, 'created_by_user_id' => null, 'sandbox_state' => 'paused']);
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id, 'files_count' => 1]);

    runFinisher($run);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
});

it('keeps the thread of a failed task open, whatever its reply says', function () {
    // The agent left changes without a commit, which fails the task.
    $shell = new class extends FakeSandboxManager
    {
        public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
        {
            return str_contains($command, 'git status --porcelain') ? Process::result(" M app/Foo.php\n") : parent::run($containerName, $command, $timeout, $asRoot, $input, $output);
        }
    };
    fakeAfterTurnCollaborators(shell: $shell->setCommitCount(0))['sandbox']->shouldNotReceive('destroy');

    $thread = endJobWithoutChanges(NOTHING_TO_DO);

    expect($thread->tasks()->sole()->status)->toBe(TaskStatus::Failed)
        ->and($thread->status)->toBe(ThreadStatus::Open);
});

it('keeps the thread open when the diff of this turn could not be read', function (bool $hasOlderDiff) {
    [, $run, $thread] = endedTurn(resultEvent(NOTHING_TO_DO), ['source' => 'flaky-test', 'started_by_user_id' => null]);
    $thread->update(['owner_user_id' => null, 'created_by_user_id' => null, 'sandbox_state' => 'paused']);

    if ($hasOlderDiff) {
        ThreadDiff::factory()->create(['thread_id' => $thread->id, 'task_run_id' => null, 'files_count' => 0]);
    }

    runFinisher($run);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
})->with(['no diff' => [false], 'an older diff' => [true]]);

it('asks for the verdict in the prompts of the jobs that Yak starts, in words it can read back', function (string $source) {
    $prompt = YakPromptBuilder::taskPrompt(YakTask::factory()->create(['source' => $source]), []);

    expect(preg_match('/^Yak-Outcome:.*$/m', $prompt, $line))->toBe(1)
        ->and(ReplyTrailers::saysNothingToDo("Already fixed.\n\n{$line[0]}\n"))->toBeTrue();
})->with(['flaky-test', 'sentry']);
