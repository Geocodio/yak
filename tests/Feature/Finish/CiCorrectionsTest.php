<?php

use App\Models\YakTask;

it('allows two CI corrections on the task path, as the row path does', function () {
    config()->set('yak.max_attempts', 2);

    $taskPath = collect([1, 2, 3])->map(fn (int $attempts): bool => YakTask::factory()->make(['attempts' => $attempts, 'attempts_at_manual_retry' => 0])->hasCiRetryLeft())->all();

    expect($taskPath)->toBe([true, true, false]);

    $afterManualRetry = YakTask::factory()->make(['attempts' => 6, 'attempts_at_manual_retry' => 4]);
    expect($afterManualRetry->hasCiRetryLeft())->toBeTrue();

});
