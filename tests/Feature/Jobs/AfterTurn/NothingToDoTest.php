<?php

use App\Enums\AutomationDraftState;
use App\Enums\AutomationRunState;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadListFilter;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Models\Artifact;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\FlakyTestClaim;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadStar;
use App\Models\ThreadTurnMessage;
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

const TURNS_NOTHING_TO_DO = "These failures are already fixed on `main`, so I committed nothing.\n\nYak-Outcome: nothing_to_do";

beforeEach(function () {
    Queue::fake();
    $this->collaborators = fakeAfterTurnCollaborators();
    $this->collaborators['shell']->setCommitCount(0);
});

/**
 * The ended first turn of a job that Yak started, on a thread that nobody owns.
 *
 * @return array{0: YakTask, 1: TaskRun, 2: Thread}
 */
function turnsEndedYakJob(string $reply = TURNS_NOTHING_TO_DO, string $source = 'flaky-test'): array
{
    [$task, $run, $thread] = endedTurn(resultEvent($reply), ['source' => $source, 'started_by_user_id' => null]);
    $thread->update(['owner_user_id' => null, 'created_by_user_id' => null]);

    return [$task, $run, $thread];
}

it('closes the thread of a job that found nothing to do', function (string $source, string $reply) {
    $this->collaborators['sandbox']->shouldReceive('destroy')->once();
    [, $run, $thread] = turnsEndedYakJob($reply, $source);

    runFinisher($run);

    $thread->refresh();
    $viewer = User::factory()->create();
    expect($thread->status)->toBe(ThreadStatus::Closed)
        ->and($thread->close_reason)->toBe('nothing_to_do')
        ->and($thread->tasks()->sole()->status)->toBe(TaskStatus::Success)
        ->and($thread->tasks()->sole()->result_summary)->not->toContain('Yak-Outcome')
        ->and(ThreadList::for($viewer, withSidebarExtras: true))->not->toHaveKey('errorFixes')
        ->and(array_column(ThreadList::for($viewer, ThreadListFilter::Closed)['threads'], 'id'))->toBe([$thread->public_id]);
})->with([
    'flaky test' => ['flaky-test', TURNS_NOTHING_TO_DO],
    'Sentry issue' => ['sentry', TURNS_NOTHING_TO_DO],
    'CI failure, already fixed' => ['ci-failure', "Main is green.\n\nCI-FAILURE-OUTCOME: already_fixed"],
    'CI failure, separate causes' => ['ci-failure', "Each branch has its own cause.\n\nCI-FAILURE-OUTCOME: not_shared"],
    'CI failure, covered by a pull request' => ['ci-failure', "Another pull request fixes it.\n\nCI-FAILURE-OUTCOME: covered_by_pr #12"],
]);

it('settles the tests of such a job, also after a person opens its thread again', function () {
    [$task, $run, $thread] = turnsEndedYakJob();
    $claim = FlakyTestClaim::factory()->create(['yak_task_id' => $task->id]);
    $other = FlakyTestClaim::factory()->create();

    runFinisher($run);
    app(ThreadReopener::class)->reopen($thread->refresh());

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($claim->refresh()->settled_at)->not->toBeNull()
        ->and($other->refresh()->settled_at)->toBeNull();
});

it('keeps the thread open without that verdict', function (string $source, string $reply) {
    [, $run, $thread] = turnsEndedYakJob($reply, $source);

    runFinisher($run);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
})->with([
    'no verdict' => ['flaky-test', 'I could not find the cause.'],
    'CI failure that Yak cannot fix' => ['ci-failure', "A secret is missing.\n\nCI-FAILURE-OUTCOME: cannot_fix"],
    'a request of a person' => ['slack', TURNS_NOTHING_TO_DO],
]);

it('keeps the thread open while somebody has it or work is left in it', function (Closure $leave) {
    [, $run, $thread] = turnsEndedYakJob();
    $leave($thread, $run);

    runFinisher($run);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
})->with([
    'an owner' => [fn (Thread $thread) => $thread->update(['owner_user_id' => User::factory()->create()->id])],
    'a person started it' => [fn (Thread $thread) => $thread->update(['created_by_user_id' => User::factory()->create()->id])],
    'an open question' => [fn (Thread $thread) => $thread->forceFill(['open_questions' => [['id' => 'a', 'questions' => []]]])->save()],
    'a turn of a sub-thread' => [function (Thread $thread): void {
        $child = Thread::factory()->child($thread)->create();
        TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $child->id])->id, 'thread_id' => $child->id, 'kind' => TaskRunKind::Initial, 'turn_state' => TurnState::Running]);
    }],
    // A paused sandbox keeps the stored diff.
    'a diff with changes' => [function (Thread $thread, TaskRun $run): void {
        $thread->update(['sandbox_state' => 'paused']);
        ThreadDiff::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $run->id, 'files_count' => 1]);
    }],
    'no diff of this turn' => [fn (Thread $thread) => $thread->update(['sandbox_state' => 'paused'])],
    'only an older diff' => [function (Thread $thread): void {
        $thread->update(['sandbox_state' => 'paused']);
        ThreadDiff::factory()->create(['thread_id' => $thread->id, 'task_run_id' => null, 'files_count' => 0]);
    }],
]);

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
    [$task, $run, $thread] = turnsEndedYakJob();

    runFinisher($run);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($thread->refresh()->status)->toBe(ThreadStatus::Open);
});

it('asks for the verdict in the prompts of the jobs that Yak starts, in words it can read back', function (string $source) {
    $prompt = YakPromptBuilder::taskPrompt(YakTask::factory()->create(['source' => $source]), []);

    expect(preg_match('/^Yak-Outcome:.*$/m', $prompt, $line))->toBe(1)
        ->and(ReplyTrailers::saysNothingToDo("Already fixed.\n\n{$line[0]}\n"))->toBeTrue();
})->with(['flaky-test', 'sentry']);

/**
 * The ended turn of an automation run that wrote a draft.
 *
 * @return array{0: YakTask, 1: TaskRun, 2: Thread, 3: AutomationRun}
 */
function turnsEndedDraftingRun(): array
{
    [$task, $turn, $thread] = endedTurn(resultEvent('Three drafts wait.'), ['source' => 'automation']);
    $turn->update(['source' => 'automation']);
    $run = AutomationRun::factory()->result()->create(['thread_id' => $thread->id]);
    $thread->forceFill(['automation_run_id' => $run->id])->save();
    AutomationDraft::factory()->create(['automation_id' => $run->automation_id, 'automation_run_id' => $run->id]);

    return [$task, $turn, $thread, $run];
}

it('closes the thread of an automation run that only wrote drafts, which keep waiting', function () {
    $this->collaborators['sandbox']->shouldReceive('destroy')->once();
    [, $turn, $thread, $run] = turnsEndedDraftingRun();

    runFinisher($turn);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($thread->close_reason)->toBe('automation_drafted')
        ->and($run->refresh()->state)->toBe(AutomationRunState::Result)
        ->and($run->drafts()->sole()->state)->toBe(AutomationDraftState::Waiting);
});

it('keeps the thread of a drafting run open when there is something else in it', function (Closure $leave) {
    $this->collaborators['sandbox']->shouldNotReceive('destroy');
    [$task, $turn, $thread, $run] = turnsEndedDraftingRun();
    $leave($thread, $turn, $run, $task);

    runFinisher($turn);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
})->with([
    'no draft, only a report' => [fn (Thread $thread, TaskRun $turn, AutomationRun $run) => $run->drafts()->delete()],
    'the report of an earlier run' => [fn (Thread $thread, TaskRun $turn, AutomationRun $run) => AutomationRun::factory()->result()->create(['automation_id' => $run->automation_id, 'thread_id' => $thread->id])],
    'a run that failed' => [fn (Thread $thread, TaskRun $turn, AutomationRun $run) => $run->update(['state' => AutomationRunState::Failed])],
    'a message of a person' => [fn (Thread $thread, TaskRun $turn) => ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'source' => 'thread', 'text' => 'Look again'])],
    'a comment of a teammate' => [fn (Thread $thread) => $thread->forceFill(['first_comment_at' => now()])->save()],
    'a star' => [fn (Thread $thread) => ThreadStar::factory()->create(['thread_id' => $thread->id])],
    'a shared file' => [fn (Thread $thread, TaskRun $turn, AutomationRun $run, YakTask $task) => Artifact::factory()->create(['yak_task_id' => $task->id, 'role' => Artifact::SHARED_ROLE])],
    'changed code' => [function (Thread $thread, TaskRun $turn): void {
        $thread->update(['sandbox_state' => 'paused']);
        ThreadDiff::factory()->create(['thread_id' => $thread->id, 'task_run_id' => $turn->id, 'files_count' => 1]);
    }],
]);
