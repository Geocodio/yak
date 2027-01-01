<?php

use Symfony\Component\Finder\Finder;

// A source scan, because arch() also counts imports and type hints as use.
test('the claiming agent jobs are only dispatched through AgentJobDispatcher', function () {
    $pattern = '/\b(RunYakJob|ResearchYakJob|ResearchFollowUpJob|RunYakReviewJob|SetupYakJob)::dispatch(Sync|If|Unless|AfterResponse)?\s*\(/';
    $offenders = [];

    foreach ((new Finder)->in(dirname(__DIR__, 4) . '/app')->name('*.php')->notPath('Services/AgentJobDispatcher.php')->files() as $file) {
        if (preg_match($pattern, $file->getContents(), $matches)) {
            $offenders[] = $file->getRelativePathname() . ' (' . $matches[0] . ')';
        }
    }

    expect($offenders)->toBe([]);
});
