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
    public function asksForChange(string $text): bool
    {
        try {
            $response = (new YakRequestIntent)->prompt("Message:\n\n{$text}");

            return strtolower(trim((string) $response)) === 'change';
        } catch (\Throwable $e) {
            Log::warning('YakChangeDecision failed, answering only', ['error' => $e->getMessage()]);

            return false;
        }
    }
}
