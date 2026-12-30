<?php

use App\Models\User;
use App\Services\Threads\PullRequests\RepositoryMergeSettings;

it('preselects the last method of the person, else the first one the repository allows', function (?array $allowed, ?string $last, ?string $expected) {
    $settings = $allowed === null ? null : ['squash' => false, 'merge' => false, 'rebase' => false, 'deletesBranchOnMerge' => true, ...array_fill_keys($allowed, true)];
    $user = new User;
    $user->setRawAttributes(['last_merge_method' => $last]);

    expect(RepositoryMergeSettings::defaultMethod($settings, $user))->toBe($expected);
})->with([
    'settings unknown' => [null, 'merge', null],
    'the last one' => [['squash', 'rebase'], 'rebase', 'rebase'],
    'the last one is off' => [['merge', 'rebase'], 'squash', 'merge'],
    'squash first' => [['squash', 'merge'], null, 'squash'],
    'only rebase' => [['rebase'], null, 'rebase'],
    'nothing allowed' => [[], null, null],
]);
