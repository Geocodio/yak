<?php

use Symfony\Component\Finder\Finder;

it('sends every git push of Yak through the private publish gate and the check for shared keys', function () {
    $places = [];

    foreach (Finder::create()->files()->in(dirname(__DIR__, 3) . '/app')->name('*.php')->contains('push') as $file) {
        $code = implode('', array_map(
            fn (array|string $token): string => is_string($token) ? $token : (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]),
            token_get_all($file->getContents()),
        ));
        $count = preg_match_all("/git push\b|'push'\s*,\s*'origin'/", $code);

        if ($count > 0) {
            $places[str_replace('\\', '/', $file->getRelativePathname())] = ['pushes' => $count, 'gates' => substr_count($code, 'ThreadPublishGuard::publish('), 'keyChecks' => substr_count($code, 'SecretPushGuard::class)->refusal')];
        }
    }

    ksort($places);

    // A new push belongs inside ThreadPublishGuard::publish(), after SecretPushGuard, and then in this list.
    expect($places)->toBe([
        'Jobs/Concerns/FinishesAgentRuns.php' => ['pushes' => 1, 'gates' => 1, 'keyChecks' => 1],
        'Jobs/Concerns/ResumesAgentOnExistingBranch.php' => ['pushes' => 2, 'gates' => 2, 'keyChecks' => 2],
        'Services/Teleport/EnsurePushedBranch.php' => ['pushes' => 1, 'gates' => 1, 'keyChecks' => 1],
        'Services/Teleport/TeleportWorktrees.php' => ['pushes' => 2, 'gates' => 1, 'keyChecks' => 1],
        'Services/Threads/PullRequests/ThreadRepositoryPullRequests.php' => ['pushes' => 1, 'gates' => 1, 'keyChecks' => 1],
        'Services/Threads/WipPush.php' => ['pushes' => 3, 'gates' => 1, 'keyChecks' => 1],
    ]);
});
