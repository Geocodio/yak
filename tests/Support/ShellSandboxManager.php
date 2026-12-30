<?php

namespace Tests\Support;

use App\Models\Thread;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * Fake sandbox that runs the commands of ThreadShell for real, so files go to and come from a local folder.
 * Every other command is only recorded.
 */
class ShellSandboxManager extends FakeSandboxManager
{
    /** A login shell reads the profiles of the machine that runs the tests, which can cost more than the command. */
    public bool $usesLoginShell = true;

    private ?string $failingText = null;

    /** A shell command that contains this text runs and then reports a failure. */
    public function failWhen(string $text): void
    {
        $this->failingText = $text;
    }

    public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        $recorded = parent::exec($thread, $command, $stdin, $env, $timeout);

        if (array_slice($command, 0, 2) !== ['bash', '-lc']) {
            return $recorded;
        }

        $result = ($stdin === null ? Process::env($env) : Process::env($env)->input($stdin))->run($this->usesLoginShell ? $command : array_replace($command, [1 => '-c']));

        if ($this->failingText !== null && str_contains($command[2], $this->failingText)) {
            return Process::result(errorOutput: 'disk full', exitCode: 1);
        }

        return $result;
    }
}
