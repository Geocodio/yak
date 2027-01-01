<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\PullRequestCandidate;
use App\Services\ExistingFixPrFinder;

it('finds the pull request that already fixes a failing test', function (array $files, string $title, string $body, string $testClass, bool $isTruncated, ?string $reason) {
    $candidate = new PullRequestCandidate(number: 1, title: $title, body: $body, url: 'https://github.com/acme/widgets/pull/1', changedFiles: $files, isMerged: false);

    $match = (new ExistingFixPrFinder(Mockery::mock(AppService::class)))->match(collect([$candidate]), $testClass, $isTruncated);

    expect($match?->reason)->toBe($reason)
        ->and($match?->pullRequest)->toBe($reason === null ? null : $candidate);
})->with([
    'changes the test class file' => [['tests/Api/Integration/Common/WeeklyReportsAPITest.php'], 'Some change', '', 'Tests\Api\Integration\Common\WeeklyReportsAPITest', false, 'changes tests/Api/Integration/Common/WeeklyReportsAPITest.php'],
    'same file name in another namespace' => [['tests/Billing/UserTest.php'], 'Some change', '', 'Tests\Accounts\UserTest', false, null],
    'truncated class falls back to the file name' => [['tests/Billing/UserTest.php'], 'Some change', '', 'Tests\Accounts\UserTest', true, 'changes a file named UserTest.php'],
    'title names the class' => [['src/Helper.php'], 'Fix WeeklyReportsAPITest after the rename', '', 'Tests\Api\WeeklyReportsAPITest', false, 'title names WeeklyReportsAPITest'],
    'description names the class' => [['src/Helper.php'], 'Some change', 'This also repairs WeeklyReportsAPITest.', 'Tests\Api\WeeklyReportsAPITest', false, 'description names WeeklyReportsAPITest'],
    'nothing matches' => [['src/Helper.php'], 'Unrelated work', '', 'Tests\Api\WeeklyReportsAPITest', false, null],
    'a class without a namespace has no path' => [['tests/UserTest.php'], 'Some change', '', 'UserTest', false, null],
    'an empty class name matches nothing' => [['tests/UserTest.php'], 'Some change', '', '', true, null],
]);
