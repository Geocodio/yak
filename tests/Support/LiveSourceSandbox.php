<?php

use App\Models\Thread;
use App\Services\Threads\FakeSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/**
 * A sandbox that holds source files (`a.txt` unless told otherwise) and answers every listing and read of them, so any number of pages can open them.
 */
class LiveSourceSandbox extends FakeSandboxManager
{
    public const BYTES = "one\ntwo\nthree\nfour\nfive\n";

    /**
     * @param  list<string>  $paths
     */
    public function __construct(public array $paths = ['a.txt']) {}

    public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        $script = $command[2] ?? '';

        if (str_contains($script, 'find ')) {
            return Process::result(implode('', array_map(fn (string $path): string => "f\t3\t{$path}\0", $this->paths)));
        }

        if (str_contains($script, 'stat -c')) {
            return Process::result(strlen(self::BYTES) . "\n" . base64_encode(self::BYTES) . "\n-\n");
        }

        return parent::exec($thread, $command, $stdin, $env, $timeout);
    }
}
