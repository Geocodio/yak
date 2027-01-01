<?php

use App\Enums\TaskStatus;
use ArtisanBuild\FatEnums\StateMachine\InvalidStateTransition;

it('allows exactly these transitions out of each status', function (TaskStatus $from, array $targets) {
    $allowed = array_values(array_filter(TaskStatus::cases(), fn (TaskStatus $to): bool => $from->canTransitionTo($to)));

    expect(array_column($allowed, 'value'))->toEqualCanonicalizing($targets)
        ->and($from->isFinal())->toBe($targets === []);
})->with([
    'pending' => [TaskStatus::Pending, ['running', 'failed', 'cancelled']],
    'running' => [TaskStatus::Running, ['pending', 'awaiting_ci', 'awaiting_clarification', 'awaiting_co_owner', 'success', 'failed', 'cancelled']],
    'awaiting clarification' => [TaskStatus::AwaitingClarification, ['pending', 'running', 'expired', 'cancelled']],
    'awaiting ci' => [TaskStatus::AwaitingCi, ['awaiting_co_owner', 'success', 'retrying', 'failed', 'cancelled']],
    'retrying' => [TaskStatus::Retrying, ['awaiting_ci', 'awaiting_clarification', 'awaiting_co_owner', 'success', 'failed', 'cancelled']],
    'awaiting co-owner' => [TaskStatus::AwaitingCoOwner, ['awaiting_ci', 'success', 'cancelled', 'expired']],
    'success' => [TaskStatus::Success, []],
    'failed, for a retry' => [TaskStatus::Failed, ['pending', 'retrying']],
    'expired, for a retry' => [TaskStatus::Expired, ['pending']],
    'cancelled' => [TaskStatus::Cancelled, []],
]);

it('returns the target of a valid transition and throws for any other', function () {
    expect(TaskStatus::Pending->transitionTo(TaskStatus::Running))->toBe(TaskStatus::Running)
        ->and(fn () => TaskStatus::Pending->transitionTo(TaskStatus::AwaitingCi))->toThrow(InvalidStateTransition::class)
        ->and(fn () => TaskStatus::Success->transitionTo(TaskStatus::Running))->toThrow(InvalidStateTransition::class);
});

it('starts as pending and counts every unfinished status as active, a held one too', function () {
    expect(TaskStatus::DEFAULT)->toBe(TaskStatus::Pending)
        ->and(TaskStatus::activeValues())->toEqualCanonicalizing(['pending', 'running', 'awaiting_clarification', 'awaiting_ci', 'retrying', 'awaiting_co_owner']);
});
