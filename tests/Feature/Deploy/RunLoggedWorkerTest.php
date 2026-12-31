<?php

use Illuminate\Support\Facades\File;

/**
 * Whether the process exits within the time, waiting on the process itself.
 */
function runLoggedExits(int $pid, string $seconds): bool
{
    $wait = proc_open(['timeout', $seconds, 'tail', "--pid={$pid}", '-f', '/dev/null'], [], $pipes);

    return proc_close($wait) === 0;
}

/**
 * The next line the worker writes to its pipe.
 *
 * @param  resource  $pipe
 */
function runLoggedLine($pipe): string
{
    $read = [$pipe];
    $write = $except = null;

    return stream_select($read, $write, $except, 10) === 1 ? trim((string) fgets($pipe)) : 'nothing within 10 seconds';
}

it('gives a worker the stop signal alone and kills its whole group on the kill signal', function () {
    $directory = sys_get_temp_dir() . '/run-logged-' . bin2hex(random_bytes(6));
    mkdir($directory);

    posix_mkfifo("{$directory}/said", 0600);
    // Open for both directions, so that neither side blocks in open().
    $said = fopen("{$directory}/said", 'r+');

    // The "worker" notes the TERM it gets and keeps waiting, like queue:work finishing a job;
    // its child stands in for a render or an `incus exec` the job waits for.
    $worker = 'trap "echo got TERM > ' . $directory . '/said" TERM; '
        . 'sleep 300 & echo $$ $! > ' . $directory . '/said; '
        . 'while true; do wait; done';

    // Started the way cbox-init starts a process: in a process group of its own.
    $wrapper = pcntl_fork();

    if ($wrapper === 0) {
        posix_setpgid(0, 0);
        pcntl_exec('/bin/bash', [base_path('docker/run-logged.sh'), '--worker', 'worker.log', '-', 'bash', '-c', $worker], ['RUN_LOGGED_DIRECTORY' => $directory, 'PATH' => getenv('PATH')]);
        exit(1);
    }

    $workerPid = $childPid = 0;

    try {
        [$workerPid, $childPid] = array_map('intval', explode(' ', runLoggedLine($said) . ' 0'));

        expect($workerPid)->toBeGreaterThan(0)
            ->and(posix_getpgid($workerPid))->not->toBe($wrapper);

        posix_kill(-$wrapper, SIGTERM);

        expect(runLoggedLine($said))->toBe('got TERM')
            ->and(runLoggedExits($childPid, '0.05'))->toBeFalse()
            ->and(runLoggedExits($workerPid, '0.01'))->toBeFalse()
            // Not tail: the wrapper is the child of this test, so a dead one stays a zombie until it is waited for.
            ->and(pcntl_waitpid($wrapper, $status, WNOHANG))->toBe(0);

        posix_kill(-$wrapper, SIGUSR1);
        pcntl_waitpid($wrapper, $status);

        expect(runLoggedExits($workerPid, '10'))->toBeTrue()
            ->and(runLoggedExits($childPid, '10'))->toBeTrue()
            ->and(pcntl_wifexited($status))->toBeTrue();
    } finally {
        @posix_kill(-$wrapper, SIGKILL);
        foreach (array_filter([$workerPid, $childPid]) as $pid) {
            @posix_kill(-$pid, SIGKILL);
            @posix_kill($pid, SIGKILL);
        }
        File::deleteDirectory($directory);
    }
})->skip(
    fn (): bool => PHP_OS_FAMILY !== 'Linux' || posix_geteuid() === 0 || trim((string) shell_exec('command -v setsid')) === '',
    'needs Linux with setsid, as a user that is not root',
);
