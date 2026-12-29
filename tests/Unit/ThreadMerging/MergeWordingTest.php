<?php

use App\Http\Controllers\Threads\PullRequests\ArmedMergeController;
use App\Models\ArmedMerge;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\RepositoryMergeSettings;

it('preselects the last method of the person when the repository allows it, else the first allowed', function (?array $allowed, ?string $last, ?string $expected) {
    $settings = $allowed === null ? null : ['squash' => in_array('squash', $allowed, true), 'merge' => in_array('merge', $allowed, true), 'rebase' => in_array('rebase', $allowed, true), 'deletesBranchOnMerge' => false];
    $person = new User;
    $person->last_merge_method = $last;

    expect(RepositoryMergeSettings::defaultMethod($settings, $person))->toBe($expected);
})->with([
    'the last one' => [['squash', 'merge'], 'merge', 'merge'],
    'the last one is off' => [['squash', 'merge'], 'rebase', 'squash'],
    'no last one' => [['merge', 'rebase'], null, 'merge'],
    'nothing allowed' => [[], 'merge', null],
    'settings unknown' => [null, 'merge', null],
]);

it('words what Yak is asked to do about what stopped the merge', function (string $reason, array $detail, string $ask) {
    $armed = new ArmedMerge(['reason' => $reason, 'detail' => $detail, 'tells_only' => false]);
    $row = new ThreadRepository(['pull_request_number' => 598]);

    expect(ArmedMergeController::addressText($armed, $row))->toBe("{$ask} Yak merges the commit you push next as me once its checks pass. If nothing needs to change, say so and push nothing: the merge then goes ahead on the current commit.");

    $armed->tells_only = true;

    expect(ArmedMergeController::addressText($armed, $row))->toBe("{$ask} Do not merge it: I asked to be told when it is ready.");
})->with([
    'a comment without text' => ['comment', ['author' => 'sam', 'excerpt' => ''], 'Address the comment sam left on #598 after I asked to merge it.'],
    'a review' => ['review', ['author' => 'ana', 'excerpt' => 'No', 'url' => 'https://github.com/r'], 'Address the review ana left on #598 after I asked to merge it: "No" (https://github.com/r).'],
    'commits' => ['commit', [], 'New commits came in on #598 after I asked to merge it. Look at them and address anything that needs it.'],
    'checks' => ['check_failed', ['checks' => ['tests', 'lint']], 'Fix the failing checks on #598: tests, lint.'],
    'changes requested' => ['changes_requested', [], 'Address the changes requested on #598.'],
    'conflicts' => ['conflicts', [], 'Resolve the conflicts of #598 with its base branch.'],
    'behind' => ['behind', [], 'Bring #598 up to date with its base branch.'],
    'another block' => ['blocked', [], 'Make #598 ready to merge.'],
]);
