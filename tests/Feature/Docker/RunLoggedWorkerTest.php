<?php

use Illuminate\Support\Facades\File;

/**
 * Whether a process exists and has not exited; a zombie waits only to be reaped.
 */
function runLoggedProcessIsAlive(int $pid): bool
{
    $status = @file_get_contents("/proc/{$pid}/status");

    return $status !== false && preg_match('/^State:\s+Z/m', $status) !== 1;
}

function runLoggedWaitUntil(Closure $condition, string $what): void
{
    $deadline = microtime(true) + 10;

    while (! $condition()) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException("Timed out waiting until {$what}");
        }

        usleep(20_000);
    }
}

it('gives a worker the stop signal alone and kills its whole group on the kill signal', function () {
    $directory = sys_get_temp_dir() . '/run-logged-' . bin2hex(random_bytes(6));
    mkdir($directory);

    // The "worker" notes the TERM it gets and keeps waiting, like queue:work finishing a job;
    // its child stands in for a render or an `incus exec` the job waits for.
    $worker = 'echo $$ > ' . $directory . '/worker.pid; '
        . 'trap "echo worker got TERM >> ' . $directory . '/signals" TERM; '
        . 'sleep 300 & echo $! > ' . $directory . '/child.pid; '
        . 'while true; do wait; done';

    // Started the way cbox-init starts a process: in a process group of its own.
    $wrapper = pcntl_fork();

    if ($wrapper === 0) {
        posix_setpgid(0, 0);
        pcntl_exec('/bin/bash', [base_path('docker/run-logged.sh'), '--worker', 'worker.log', '-', 'bash', '-c', $worker], ['RUN_LOGGED_DIRECTORY' => $directory, 'PATH' => getenv('PATH')]);
        exit(1);
    }

    try {
        runLoggedWaitUntil(fn (): bool => is_file("{$directory}/child.pid") && trim((string) file_get_contents("{$directory}/child.pid")) !== '', 'the worker started its child');
        $workerPid = (int) file_get_contents("{$directory}/worker.pid");
        $childPid = (int) file_get_contents("{$directory}/child.pid");

        expect(posix_getpgid($workerPid))->not->toBe($wrapper);

        posix_kill(-$wrapper, SIGTERM);
        runLoggedWaitUntil(fn (): bool => str_contains((string) @file_get_contents("{$directory}/signals"), 'worker got TERM'), 'the worker got TERM');

        expect(runLoggedProcessIsAlive($workerPid))->toBeTrue()
            ->and(runLoggedProcessIsAlive($childPid))->toBeTrue()
            ->and(runLoggedProcessIsAlive($wrapper))->toBeTrue();

        posix_kill(-$wrapper, SIGUSR1);
        pcntl_waitpid($wrapper, $status);
        runLoggedWaitUntil(fn (): bool => ! runLoggedProcessIsAlive($workerPid) && ! runLoggedProcessIsAlive($childPid), 'the worker and its child are gone');

        expect(pcntl_wifexited($status))->toBeTrue();
    } finally {
        @posix_kill(-$wrapper, SIGKILL);
        foreach (['worker.pid', 'child.pid'] as $file) {
            $pid = (int) @file_get_contents("{$directory}/{$file}");
            if ($pid > 0) {
                @posix_kill(-$pid, SIGKILL);
                @posix_kill($pid, SIGKILL);
            }
        }
        File::deleteDirectory($directory);
    }
})->skip(
    fn (): bool => PHP_OS_FAMILY !== 'Linux' || posix_geteuid() === 0 || trim((string) shell_exec('command -v setsid')) === '',
    'needs Linux with setsid, as a user that is not root',
);
