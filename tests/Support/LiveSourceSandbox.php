<?php

use App\Models\Thread;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * A sandbox that holds one source file, `a.txt`, and answers every listing and read of it, so any number of pages can open it.
 */
class LiveSourceSandbox extends FakeSandboxManager
{
    public const BYTES = "one\ntwo\nthree\nfour\nfive\n";

    public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        $script = $command[2] ?? '';

        if (str_contains($script, 'find ')) {
            return Process::result("f\t3\ta.txt\0");
        }

        if (str_contains($script, 'stat -c')) {
            return Process::result(strlen(self::BYTES) . "\n" . base64_encode(self::BYTES) . "\n-\n");
        }

        return parent::exec($thread, $command, $stdin, $env, $timeout);
    }
}
