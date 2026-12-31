<?php

use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager as ThreadFakeSandboxManager;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Process;

const PUBLISHED_SHA = '0123456789abcdef0123456789abcdef01234567';

/**
 * A thread sandbox that answers git by the words of the command, so a test names only what differs from
 * "one commit ahead, nothing loose, every push works". An answer is a string, a ProcessResult, a Throwable,
 * or a list of those used one after the other.
 *
 * @param  array<string, mixed>  $answers
 */
function scriptedGitSandbox(array $answers = []): ThreadFakeSandboxManager
{
    $sandboxes = new class($answers + ['--abbrev-ref' => '', 'rev-list' => '1', 'rev-parse' => PUBLISHED_SHA]) extends ThreadFakeSandboxManager
    {
        /** @param  array<string, mixed>  $answers */
        public function __construct(public array $answers) {}

        public function exec(Thread $thread, array $command, #[SensitiveParameter] ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            parent::exec($thread, $command, $stdin, $env, $timeout);
            $line = implode(' ', $command);

            foreach ($this->answers as $words => $answer) {
                if (! str_contains($line, $words)) {
                    continue;
                }

                if (is_array($answer)) {
                    $answer = array_shift($this->answers[$words]) ?? '';
                }

                if ($answer instanceof Throwable) {
                    throw $answer;
                }

                return $answer instanceof ProcessResult ? Process::result($answer->output(), $answer->errorOutput(), $answer->exitCode()) : Process::result($answer);
            }

            return Process::result('');
        }
    };
    app()->instance(SandboxManager::class, $sandboxes);

    return $sandboxes;
}

/** @return list<string> the commands the thread sandbox ran */
function scriptedGitCommands(string $words = ''): array
{
    return collect(app(SandboxManager::class)->calls)
        ->where('operation', 'exec')
        ->map(fn (array $call): string => implode(' ', $call['arguments']['command']))
        ->filter(fn (string $command): bool => str_contains($command, $words))
        ->values()->all();
}
