<?php

use App\Services\IncusSandboxManager;
use Symfony\Component\Process\Process;

function runGhWrapper(array $arguments, string $realGh = '/bin/echo'): array
{
    $path = tempnam(sys_get_temp_dir(), 'ghwrapper');
    file_put_contents($path, IncusSandboxManager::ghWrapperScript());
    chmod($path, 0755);

    $process = new Process([$path, ...$arguments], null, ['YAK_REAL_GH' => $realGh]);
    $process->run();
    unlink($path);

    return [$process->getExitCode(), trim($process->getOutput()), trim($process->getErrorOutput())];
}

it('passes ordinary commands to the real gh', function (array $arguments) {
    [$exitCode, $output] = runGhWrapper($arguments);

    expect($exitCode)->toBe(0)->and($output)->toBe(implode(' ', $arguments));
})->with([
    'pr view' => [['pr', 'view', '1']],
    'run rerun' => [['run', 'rerun', '123', '--failed']],
    'api read' => [['api', 'repos/o/r/pulls']],
]);

it('refuses merges and deletes', function (array $arguments) {
    [$exitCode, $output, $error] = runGhWrapper($arguments);

    expect($exitCode)->toBe(2)
        ->and($output)->toBe('')
        ->and($error)->toBe('Yak does not merge or delete on GitHub. A person merges from the pull request menu.');
})->with([
    'pr merge' => [['pr', 'merge', '1']],
    'repo delete' => [['repo', 'delete', 'o/r']],
    'merge endpoint' => [['api', '-X', 'PUT', 'repos/o/r/pulls/1/merge']],
    'merges endpoint' => [['api', 'repos/o/r/merges', '-f', 'base=main']],
    'ref delete' => [['api', '--method', 'DELETE', 'repos/o/r/git/refs/heads/x']],
]);

it('hands the token file content to the real gh as GH_TOKEN', function () {
    $token = 'ghu_example';
    $realGh = tempnam(sys_get_temp_dir(), 'realgh');
    file_put_contents($realGh, "#!/bin/sh\nprintf '%s' \"\$GH_TOKEN\"\n");
    chmod($realGh, 0755);

    $script = str_replace('/home/yak/.config/yak/gh-token', $tokenFile = tempnam(sys_get_temp_dir(), 'ghtoken'), IncusSandboxManager::ghWrapperScript());
    file_put_contents($tokenFile, $token);
    $wrapper = tempnam(sys_get_temp_dir(), 'ghwrapper');
    file_put_contents($wrapper, $script);
    chmod($wrapper, 0755);

    $process = new Process([$wrapper, 'pr', 'view'], null, ['YAK_REAL_GH' => $realGh]);
    $process->run();

    expect($process->getOutput())->toBe($token);
    array_map('unlink', [$realGh, $tokenFile, $wrapper]);
});
