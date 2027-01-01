<?php

use App\Models\BranchDeployment;
use App\Support\ReleaseBranch;

it('takes the idle minutes from the override, else from the kind of deployment', function (bool $isLongLived, ?int $override, int $minutes) {
    config()->set('yak.deployments.idle_minutes', 15);
    config()->set('yak.deployments.long_lived_idle_minutes', 4320);

    $deployment = new BranchDeployment(['long_lived' => $isLongLived, 'idle_timeout_minutes' => $override]);

    expect($deployment->effectiveIdleMinutes())->toBe($minutes);
})->with([
    'standard' => [false, null, 15],
    'long lived' => [true, null, 4320],
    'override' => [true, 720, 720],
]);

it('exposes a longLived factory state', function () {
    $deployment = BranchDeployment::factory()->longLived(720)->create();

    expect($deployment->long_lived)->toBeTrue()
        ->and($deployment->idle_timeout_minutes)->toBe(720);
});

it('matches only branch names that start with the release prefix', function () {
    config()->set('yak.deployments.release_branch_prefix', 'release/');

    $matched = array_filter(['release/1.0', 'hotfix/release/1.0', 'feature/release/x', 'feat/login', 'main'], ReleaseBranch::matches(...));

    expect(array_values($matched))->toBe(['release/1.0']);

    config()->set('yak.deployments.release_branch_prefix', '');

    expect(ReleaseBranch::matches('release/1.0'))->toBeFalse();
});
