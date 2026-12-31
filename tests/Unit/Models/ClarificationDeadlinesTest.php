<?php

use App\Models\YakTask;

it('reminds about a question after three days, weekends included, and never expires it', function (string $asked, string $reminded) {
    freezeTestClock(new DateTimeImmutable($asked));

    $deadlines = YakTask::clarificationDeadlines();

    expect($deadlines['clarification_reminder_at']->toDateTimeString())->toBe($reminded)
        ->and($deadlines['clarification_expires_at'])->toBeNull();
})->with([
    'a Friday' => ['2026-10-02 14:30:00', '2026-10-05 14:30:00'],
    'a Saturday' => ['2026-10-03 10:00:00', '2026-10-06 10:00:00'],
]);
