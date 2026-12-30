<?php

namespace Tests\Support;

use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

/** Records every command and answers it from a closure, for git outcomes that a real repository cannot give on demand. */
class ScriptedSandboxManager extends FakeSandboxManager
{
    /** @var list<list<string>> */
    public array $commandLists = [];

    private Closure $answer;

    /**
     * Binds a sandbox that answers like a repository with the given changed files. `$override` may answer a command
     * first; returning null leaves it to the default answer.
     *
     * @param  list<array{0: string, 1: string, 2?: string}>  $files  status letter, path, old path for a rename
     * @param  ?Closure(list<string>): ?ProcessResult  $override
     */
    public static function repository(array $files = [], ?Closure $override = null): self
    {
        $names = '';
        $counts = '';

        foreach ($files as $file) {
            $isRename = isset($file[2]);
            $names .= $file[0] . "\0" . ($isRename ? $file[2] . "\0" : '') . $file[1] . "\0";
            $counts .= "2\t1\t" . ($isRename ? "\0{$file[2]}\0" : '') . $file[1] . "\0";
        }

        return self::answering(function (array $command) use ($names, $counts, $override): ProcessResult {
            $line = implode(' ', $command);

            return $override?->__invoke($command) ?? Process::result(match (true) {
                str_contains($line, 'rev-parse') => "headsha\n",
                str_contains($line, 'merge-base') => "basesha\n",
                str_contains($line, '--name-status') => $names,
                str_contains($line, '--numstat') => $counts,
                str_contains($line, 'diff --cached') => 'patch of ' . end($command),
                default => '',
            });
        });
    }

    /** @param Closure(list<string>): ProcessResult $answer */
    public static function answering(Closure $answer): self
    {
        $sandbox = new self;
        $sandbox->answer = $answer;
        app()->instance(SandboxManager::class, $sandbox);

        return $sandbox;
    }

    public function exec(Thread $thread, array $command, #[\SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        $this->commandLists[] = $command;

        return ($this->answer)($command);
    }

    public function ran(string $text): int
    {
        return count(array_filter($this->commandLists, fn (array $command): bool => str_contains(implode(' ', $command), $text)));
    }
}
