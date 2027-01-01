<?php

use App\Enums\DeploymentStatus;
use ArtisanBuild\FatEnums\StateMachine\InvalidStateTransition;

it('has seven statuses', function () {
    expect(DeploymentStatus::cases())->toHaveCount(7);
});

it('allows exactly these transitions out of each status', function (DeploymentStatus $from, array $targets) {
    $allowed = array_values(array_filter(DeploymentStatus::cases(), fn (DeploymentStatus $to): bool => $from->canTransitionTo($to)));

    expect(array_column($allowed, 'value'))->toEqualCanonicalizing($targets);
})->with([
    'pending' => [DeploymentStatus::Pending, ['starting']],
    'starting' => [DeploymentStatus::Starting, ['running', 'hibernated', 'failed']],
    'running' => [DeploymentStatus::Running, ['hibernated', 'destroying', 'failed']],
    'hibernated' => [DeploymentStatus::Hibernated, ['starting', 'destroying']],
    'destroying' => [DeploymentStatus::Destroying, ['destroyed']],
    'destroyed, the end' => [DeploymentStatus::Destroyed, []],
    'failed, to recover' => [DeploymentStatus::Failed, ['starting', 'destroying']],
]);

it('returns the target of a valid transition and throws for any other', function () {
    expect(DeploymentStatus::Pending->transitionTo(DeploymentStatus::Starting))->toBe(DeploymentStatus::Starting)
        ->and(fn () => DeploymentStatus::Pending->transitionTo(DeploymentStatus::Running))->toThrow(InvalidStateTransition::class);
});
