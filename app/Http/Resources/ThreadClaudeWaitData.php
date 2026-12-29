<?php

namespace App\Http\Resources;

use App\Models\Thread;
use App\Services\ClaudeAccounts\ClaudeApiError;
use App\Services\Threads\ThreadTurns;

/**
 * The wait of a running turn while Claude's API does not answer. The array shape is the source of truth for the
 * TypeScript type `ThreadClaudeWait`.
 */
final class ThreadClaudeWaitData
{
    /**
     * @return array{summary: string, retryAt: string}|null
     */
    public static function for(Thread $thread): ?array
    {
        $wait = ThreadTurns::runningTurn($thread)?->claude_wait;
        $error = ClaudeApiError::tryFrom($wait['cause'] ?? '');

        return $error === null || $wait === null || $wait['retryAt'] === null ? null : [
            'summary' => "{$error->problem()}. {$error->whoseFault()}",
            'retryAt' => $wait['retryAt'],
        ];
    }
}
