<?php

use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\AfterTurn\FinishResearchFollowUpTurnJob;
use App\Jobs\AfterTurn\FinishResearchTurnJob;
use App\Jobs\SendNotificationJob;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(function () {
    Queue::fake();
    $this->shell = fakeAfterTurnCollaborators()['shell'];
});

it('records the answer of a research turn, reports it and never pushes', function (string $finisher, TaskRunKind $kind) {
    [$task, $run] = endedTurn(resultEvent('Backoff is cheapest'), ['mode' => TaskMode::Research], kind: $kind);

    runFinisher($run, $finisher);

    expect($task->refresh()->status)->toBe(TaskStatus::Success)
        ->and($task->result_summary)->toBe('Backoff is cheapest')
        ->and($this->shell->commandsMatching('git push'))->toBe([]);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Result);
})->with([
    'research' => [FinishResearchTurnJob::class, TaskRunKind::Research],
    'follow-up' => [FinishResearchFollowUpTurnJob::class, TaskRunKind::FollowUp],
]);

it('fails the task on an error turn of research', function () {
    [$task, $run] = endedTurn(resultEvent('No luck', ['is_error' => true, 'subtype' => 'error_during_execution']), ['mode' => TaskMode::Research], kind: TaskRunKind::Research, state: TurnState::Failed);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::Failed);
});

it('parks a research task when the agent asks', function () {
    $block = "```clarification\n" . json_encode(['questions' => [sampleQuestion('scope')->toArray()]]) . "\n```";
    [$task, $run] = endedTurn(resultEvent("One thing.\n\n{$block}"), ['mode' => TaskMode::Research], kind: TaskRunKind::Research);

    runFinisher($run, FinishResearchTurnJob::class);

    expect($task->refresh()->status)->toBe(TaskStatus::AwaitingClarification);
});
