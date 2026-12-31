<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\PullRequestCandidate;
use App\Services\ExistingFixPrFinder;

it('matches a pull request to a test class by path, title or description', function (string $class, bool $isTruncated, string $file, ?string $reason): void {
    $finder = new ExistingFixPrFinder(Mockery::mock(AppService::class));
    $candidate = PullRequestCandidate::fromApi(['number' => 1, 'title' => 'Tweak', 'body' => '', 'html_url' => 'u'], [$file]);

    expect($finder->match(collect([$candidate]), $class, $isTruncated)?->reason)->toBe($reason);
})->with([
    'path in any casing' => ['Tests\Api\Common\ReportTest', false, 'tests/api/common/ReportTest.php', 'changes tests/api/common/ReportTest.php'],
    'same name in another folder' => ['Tests\Api\Common\ReportTest', false, 'tests/Billing/Other.php', null],
    'cut short name matches the file name' => ['Tests\Api\ReportTest', true, 'tests/Other/reporttest.php', 'changes a file named ReportTest.php'],
    'a whole name does not match the file name alone' => ['Tests\Api\UserTest', false, 'tests/Other/UserTest.php', null],
    'a class without a namespace has no path' => ['ReportTest', false, 'tests/ReportTest.php', null],
    'no class' => ['', true, 'tests/.php', null],
]);
