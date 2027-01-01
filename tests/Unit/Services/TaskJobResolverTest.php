<?php

use App\Enums\TaskMode;
use App\Jobs\Reviews\PickReviewCasesJob;
use App\Jobs\Reviews\RecordReviewVideoJob;
use App\Jobs\RunYakJob;
use App\Jobs\RunYakReviewJob;
use App\Models\YakTask;
use App\Services\TaskJobResolver;

it('resolves the job of a task by its mode', function (TaskMode $mode, string $job) {
    expect(TaskJobResolver::jobClass(new YakTask(['mode' => $mode])))->toBe($job);
})->with([
    [TaskMode::Fix, RunYakJob::class],
    [TaskMode::Research, RunYakJob::class],
    [TaskMode::Setup, RunYakJob::class],
    [TaskMode::Review, RunYakReviewJob::class],
    [TaskMode::ReviewCases, PickReviewCasesJob::class],
    [TaskMode::ReviewVideo, RecordReviewVideoJob::class],
]);
