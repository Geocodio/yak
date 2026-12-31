<?php

use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Models\YakTask;

it('stores why a task stopped and clears it when the task leaves Failed', function () {
    $task = YakTask::factory()->failed()->create();

    $task->recordStop(TaskStop::yakSideProblem('boom'));

    expect($task->refresh())
        ->stop_kind->toBe(StopKind::YakStopped)
        ->stop_summary->toBe('Yak ran into a problem on its side and stopped before finishing.')
        ->error_log->toBe('boom');

    $task->update(['title' => 'Renamed']);

    expect($task->refresh()->stop_kind)->toBe(StopKind::YakStopped);

    $task->update(['status' => TaskStatus::Retrying]);

    expect($task->refresh())->stop_kind->toBeNull()->stop_summary->toBeNull();
});
