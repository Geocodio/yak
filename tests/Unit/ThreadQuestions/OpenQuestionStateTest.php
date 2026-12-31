<?php

use App\Enums\TaskStatus;
use App\Models\YakTask;

it('keeps a question of an ended turn open only while the task waits for it or is about to park it', function (TaskStatus $status, bool $isParkPending, bool $isOpen) {
    $task = new YakTask;
    $task->status = $status;
    $task->clarification_rounds = [['questions' => [['id' => 'q1', 'header' => 'Width', 'question' => 'Which width?', 'options' => [['label' => 'Desktop'], ['label' => 'Laptop']]]], 'answers' => null, 'park_pending' => $isParkPending]];

    expect($task->hasOpenQuestion())->toBe($isOpen);
})->with([
    'waiting for the answer' => [TaskStatus::AwaitingClarification, false, true],
    'told to stop waiting, not parked yet' => [TaskStatus::Running, true, true],
    'failed' => [TaskStatus::Failed, false, false],
]);
