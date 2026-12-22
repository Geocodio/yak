<?php

namespace App\Services;

use App\Ai\Agents\YakRequestIntent;
use Illuminate\Support\Facades\Log;

/**
 * Whether a `/yak` message from someone who does not own the pull request asks for
 * a code change. The default is no: only a clean `change` answer from the
 * classifier says yes, so a failure, a timeout or an unclear answer leaves the
 * pull request alone and Yak only replies.
 */
class YakChangeDecision
{
    /** One word of answer; the jobs that ask have to outlive a call that hangs. */
    private const int TIMEOUT_SECONDS = 20;

    public function asksForChange(string $text): bool
    {
        try {
            $response = (new YakRequestIntent)->prompt("Message:\n\n{$text}", timeout: self::TIMEOUT_SECONDS);

            return strtolower(trim((string) $response)) === 'change';
        } catch (\Throwable $e) {
            Log::warning('YakChangeDecision failed, answering only', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
