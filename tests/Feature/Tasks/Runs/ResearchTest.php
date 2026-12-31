<?php

use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\AfterTurn\FinishResearchFollowUpTurnJob;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\SendNotificationJob;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    Storage::fake('local');
    Storage::fake('artifacts');
});

/** A sandbox in which the agent wrote a research report. */
function tasksG4ReportShell(): FakeSandboxManager
{
    return new class extends FakeSandboxManager
    {
        public function fileExists(string $containerName, string $path): bool
        {
            return str_ends_with($path, '/research.html');
        }

        public function pullFile(string $containerName, string $remotePath, string $localPath): void
        {
            if (! is_dir(dirname($localPath))) {
                mkdir(dirname($localPath), 0755, true);
            }
            file_put_contents($localPath, '<html>research</html>');
        }
    };
}

test('research answers from the fresh default branch, with no branch, push or report', function () {
    $shell = new FakeSandboxManager;

    $task = researchTurn('The middleware is idempotent.', ['source' => 'manual'], ['default_branch' => 'develop'], $shell);

    $position = fn (string $part) => collect($shell->commands)->search(fn (string $command): bool => str_contains($command, $part));
    expect($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toBe('The middleware is idempotent.')
        ->and($task->completed_at)->not->toBeNull()
        ->and($task->branch_name)->toBeNull()
        ->and(Artifact::count())->toBe(0)
        ->and($shell->commandsMatching('git push'))->toBe([])
        ->and($shell->commandsMatching('git checkout -b'))->toBe([])
        ->and($position('git fetch origin develop'))->not->toBeFalse()
        ->and($position('git reset --hard origin/develop'))->toBeGreaterThan($position('git fetch origin develop'));
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Result);
});

test('a research report is stored and linked in the answer', function () {
    $task = researchTurn('Analysis shows three bottlenecks', ['source' => 'slack'], [], tasksG4ReportShell());

    $artifact = Artifact::where('yak_task_id', $task->id)->sole();
    expect($artifact->type)->toBe('research')
        ->and($artifact->filename)->toBe('research.html')
        ->and($artifact->disk_path)->toBe("{$task->id}/research.html")
        ->and($artifact->size_bytes)->toBe(strlen('<html>research</html>'));
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => str_contains($job->message, 'Analysis shows three bottlenecks')
        && str_contains($job->message, "/artifacts/{$task->public_id}/viewer/research.html"));
});

test('research that asks parks the task and collects no report', function () {
    $block = "```clarification\n" . json_encode(['questions' => [sampleQuestion('scope')->toArray()]]) . "\n```";

    $task = researchTurn("One thing.\n\n{$block}", ['source' => 'manual'], [], tasksG4ReportShell());

    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and(Artifact::count())->toBe(0);
});

/**
 * A pending research follow-up of a task that has a report.
 *
 * @return array{task: YakTask, shell: FakeSandboxManager, sent: array<int, array<string, string|null>>}
 */
function tasksG4FollowUp(?FakeSandboxManager $shell = null): array
{
    $context = pendingRunYak(['mode' => TaskMode::Research, 'source' => 'dashboard', 'description' => 'Which is cheapest?'], $shell);
    $head = YakTask::factory()->success()->create(['mode' => TaskMode::Research, 'repo' => 'test-repo', 'thread_id' => $context['thread']->id, 'pr_url' => null, 'result_summary' => 'Three retry strategies fit the client.']);
    Storage::disk('artifacts')->put("{$head->id}/research.html", '<html>first report</html>');
    Artifact::create(['yak_task_id' => $head->id, 'type' => 'research', 'role' => null, 'filename' => 'research.html', 'disk_path' => "{$head->id}/research.html", 'size_bytes' => 10]);
    $context['task']->update(['parent_task_id' => $head->id]);

    return $context;
}

/** Writes the follow-up turn and ends it with the given answer. */
function tasksG4FinishFollowUp(YakTask $task, string $answer, bool $isError = false): YakTask
{
    (new ResearchFollowUpJob($task->refresh()))->handle();

    $run = TaskRun::query()->where('yak_task_id', $task->id)->sole();
    $run->forceFill([
        'turn_state' => $isError ? TurnState::Failed : TurnState::Completed,
        'last_result_event' => resultEvent($answer, $isError ? ['is_error' => true, 'subtype' => 'error_during_execution'] : []),
        'assistant_turns' => 1,
    ])->save();
    runFinisher($run, FinishResearchFollowUpTurnJob::class);

    return $task->fresh();
}

test('a research follow-up resumes the thread with the previous answer and report', function () {
    $context = tasksG4FollowUp();

    $task = tasksG4FinishFollowUp($context['task'], 'Backoff is cheapest.');

    expect($context['sent'][1]['text'])->toContain('Which is cheapest?')
        ->toContain('Three retry strategies fit the client.')
        ->toContain('.yak-artifacts/previous-research.html')
        ->and($context['shell']->commandsMatching('.yak-artifacts'))->not->toBe([])
        ->and($task->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toBe('Backoff is cheapest.')
        ->and($task->started_at)->not->toBeNull()
        ->and($task->completed_at)->not->toBeNull()
        ->and(Artifact::where('yak_task_id', $task->id)->count())->toBe(0);
});

test('a revised report of a follow-up becomes the latest report of the conversation', function () {
    $context = tasksG4FollowUp(tasksG4ReportShell());

    $task = tasksG4FinishFollowUp($context['task'], 'Revised.');

    $artifact = Artifact::where('yak_task_id', $task->id)->sole();
    expect($artifact->type)->toBe('research')
        ->and($artifact->disk_path)->toBe("{$task->id}/research.html")
        ->and($task->latestResearchArtifact()->id)->toBe($artifact->id);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => str_contains($job->message, "/artifacts/{$task->public_id}/viewer/research.html"));
});

test('a research follow-up fails on an agent error and parks on a question', function (string $answer, bool $isError, TaskStatus $status) {
    $context = tasksG4FollowUp();

    $task = tasksG4FinishFollowUp($context['task'], $answer, $isError);

    expect($task->status)->toBe($status)
        ->and(Artifact::where('yak_task_id', $task->id)->count())->toBe(0);
})->with([
    'agent error' => ['boom', true, TaskStatus::Failed],
    'question' => [fn (): string => "Need a call\n\n```clarification\n" . json_encode(['questions' => [sampleQuestion('scope')->toArray()]]) . "\n```", false, TaskStatus::AwaitingClarification],
]);

test('a research follow-up resumed with answers sends the answers', function () {
    $context = tasksG4FollowUp();
    $task = $context['task'];
    $task->update(['clarification_rounds' => YakTask::factory()->withClarificationQuestions()->make()->clarification_rounds]);
    $task->recordClarificationAnswers(['scope' => ['choices' => ['Small'], 'other' => null]], null, 'Dana');

    (new ResearchFollowUpJob($task->fresh()))->handle();

    expect($context['sent'][1]['text'])->toContain("Q: Which scope?\nA: Small");
});
