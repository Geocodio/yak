<?php

namespace App\Services\Threads\Secrets;

use App\Contracts\SandboxShell;
use App\Models\Thread;
use Closure;
use Illuminate\Contracts\Process\ProcessResult;

/**
 * Stops Yak from pushing a commit that holds a key Claude could see. The check runs in the sandbox, next to the commits.
 */
class SecretPushGuard
{
    public function __construct(private readonly ThreadSecrets $secrets, private readonly SandboxSecrets $sandboxSecrets) {}

    /**
     * Null when the push may go on, else the failed check: it says why on its error output, like a failed push. A check
     * that could not run stops the push too.
     *
     * @param  Closure(list<string>): ProcessResult  $git  runs git in the checkout being pushed
     * @param  string|null  $commit  what is pushed, when it is not HEAD
     */
    public function refusal(Thread $thread, Closure $git, ?string $commit = null): ?ProcessResult
    {
        if ($this->secrets->seenValues($thread) === []) {
            return null;
        }

        $this->sandboxSecrets->ensure($thread);
        // An alias that starts with ! is a shell command, which git runs at the top of the checkout.
        $check = $git(['-c', 'alias.yak-check-commits=!bash ' . SandboxSecrets::DIRECTORY . '/check-commits', 'yak-check-commits', ...($commit === null ? [] : [$commit])]);

        return $check->successful() ? null : $check;
    }

    /**
     * {@see refusal()} for the jobs after a turn, which work with a shell. A run without a thread never has a key.
     */
    public function refusalInShell(?Thread $thread, SandboxShell $shell, string $container, string $path, ?string $commit = null): ?ProcessResult
    {
        return $thread === null ? null : $this->refusal($thread, fn (array $arguments): ProcessResult => $shell->run($container, "cd {$path} && git " . implode(' ', array_map(escapeshellarg(...), $arguments)), timeout: 120), $commit);
    }
}
