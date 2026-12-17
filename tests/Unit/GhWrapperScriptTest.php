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
        ->and($error)->toBe('Yak does not merge or delete with gh. When a person asked for a merge, call the merge_pull_request tool; otherwise a person merges from the pull request menu.');
})->with([
    'pr merge' => [['pr', 'merge', '1']],
    'repo delete' => [['repo', 'delete', 'o/r']],
    'merge endpoint' => [['api', '-X', 'PUT', 'repos/o/r/pulls/1/merge']],
    'merges endpoint' => [['api', 'repos/o/r/merges', '-f', 'base=main']],
    'ref delete' => [['api', '--method', 'DELETE', 'repos/o/r/git/refs/heads/x']],
    'joined -XDELETE' => [['api', '-XDELETE', 'repos/o/r/git/refs/heads/x']],
    'lowercase -X delete' => [['api', '-X', 'delete', 'repos/o/r/git/refs/heads/x']],
    'lowercase --method=delete' => [['api', '--method=delete', 'repos/o/r/git/refs/heads/x']],
]);

it('refuses an approving review but passes other reviews', function (array $arguments, int $expected) {
    [$exitCode, , $error] = runGhWrapper($arguments);

    expect($exitCode)->toBe($expected);

    if ($expected === 2) {
        expect($error)->toBe('Yak does not approve pull requests. A person reviews and approves.');
    }
})->with([
    'approve' => [['pr', 'review', '1', '--approve'], 2],
    'short approve' => [['pr', 'review', '1', '-a'], 2],
    'approve with body' => [['pr', 'review', '1', '--approve', '-b', 'ok'], 2],
    'comment' => [['pr', 'review', '1', '--comment', '-b', 'looks off'], 0],
    'request changes' => [['pr', 'review', '1', '-r', '-b', 'no'], 0],
]);

it('hands the token file content to the real gh as GH_TOKEN', function () {
    $files = [];
    try {
        $realGh = $files[] = tempnam(sys_get_temp_dir(), 'realgh');
        file_put_contents($realGh, "#!/bin/sh\nprintf '%s' \"\$GH_TOKEN\"\n");
        chmod($realGh, 0755);

        $tokenFile = $files[] = tempnam(sys_get_temp_dir(), 'ghtoken');
        file_put_contents($tokenFile, 'ghu_example');

        $wrapper = $files[] = tempnam(sys_get_temp_dir(), 'ghwrapper');
        file_put_contents($wrapper, str_replace('/home/yak/.config/yak/gh-token', $tokenFile, IncusSandboxManager::ghWrapperScript()));
        chmod($wrapper, 0755);

        $process = new Process([$wrapper, 'pr', 'view'], null, ['YAK_REAL_GH' => $realGh]);
        $process->run();

        expect($process->getOutput())->toBe('ghu_example');
    } finally {
        array_map('unlink', $files);
    }
});

it('passes arguments with spaces and quotes through unchanged', function () {
    $realGh = tempnam(sys_get_temp_dir(), 'realgh');
    try {
        file_put_contents($realGh, "#!/bin/sh\nfor argument in \"\$@\"; do printf '%s\\n' \"\$argument\"; done\n");
        chmod($realGh, 0755);

        $body = 'it\'s a "test" here';
        [$exitCode, $output] = runGhWrapper(['issue', 'comment', '1', '--body', $body], $realGh);

        expect($exitCode)->toBe(0)->and($output)->toBe("issue\ncomment\n1\n--body\n{$body}");
    } finally {
        unlink($realGh);
    }
});

it('gives a person\'s own shell user their placed token and no refusals, and the agent neither', function () {
    $script = IncusSandboxManager::ghWrapperScript();
    $personBranch = "if id -nG 2>/dev/null | tr ' ' '\\n' | grep -qx yakshell; then\n    token=\"\$(cat \"\$HOME/.config/yak/gh-token\" 2>/dev/null)\"";

    expect($script)->toContain($personBranch)
        ->and(strpos($script, $personBranch))->toBeLessThan(strpos($script, 'refuse() {'))
        ->and($script)->toContain('GH_TOKEN="$(cat /home/yak/.config/yak/gh-token 2>/dev/null)" exec');
});
