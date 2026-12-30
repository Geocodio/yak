<?php

use App\Services\Threads\ExistingWork\ExistingWorkResolver;

it('refuses a branch name that a sandbox shell would act on', function (string $branch) {
    expect(ExistingWorkResolver::isSafeBranch($branch))->toBeFalse();
})->with(['semicolon' => 'fix;id', 'variable' => 'fix$HOME', 'backtick' => 'fix`id`']);

it('accepts an ordinary branch name', function () {
    expect(ExistingWorkResolver::isSafeBranch('fix/sign-up'))->toBeTrue();
});
