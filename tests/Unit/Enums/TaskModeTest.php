<?php

use App\Enums\TaskMode;

it('has the fix, research, setup and review modes, and groups the review and threadless work', function () {
    expect(TaskMode::Review->value)->toBe('review')
        ->and(array_column(TaskMode::cases(), 'value'))->toContain('fix', 'research', 'setup', 'review')
        ->and(TaskMode::reviewWork())->toBe([TaskMode::Review, TaskMode::ReviewCases, TaskMode::ReviewVideo])
        ->and(TaskMode::withoutThread())->toBe([TaskMode::Setup, TaskMode::Review, TaskMode::ReviewCases, TaskMode::ReviewVideo]);
});
