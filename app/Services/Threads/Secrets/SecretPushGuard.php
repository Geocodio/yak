<?php

namespace App\Services\Threads\Secrets;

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
     */
    public function refusal(Thread $thread, Closure $git): ?ProcessResult
    {
        if ($this->secrets->seenValues($thread) === []) {
            return null;
        }

        $this->sandboxSecrets->ensure($thread);
        // An alias that starts with ! is a shell command, which git runs at the top of the checkout.
        $check = $git(['-c', 'alias.yak-check-commits=!bash ' . SandboxSecrets::DIRECTORY . '/check-commits', 'yak-check-commits']);

        return $check->successful() ? null : $check;
    }
}
