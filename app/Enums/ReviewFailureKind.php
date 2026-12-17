<?php

namespace App\Enums;

use App\DataTransferObjects\TaskStop;

/**
 * Why a review, or the deep pass of one, did not finish. Read by the thread's review state; the free-text stop
 * summary stays for people.
 */
enum ReviewFailureKind: string
{
    case UsageLimit = 'usage_limit';
    case Timeout = 'timeout';
    case Sandbox = 'sandbox';
    case Output = 'output';
    case Other = 'other';

    /**
     * Sorts a failure by what is known about it: the stop the agent run ended on first, then the message.
     */
    public static function classify(string $message, ?TaskStop $stop = null): self
    {
        if ($stop !== null && TaskStop::isUsageLimitStop($stop)) {
            return self::UsageLimit;
        }

        if ($stop !== null && TaskStop::isSandboxOutOfMemoryStop($stop->summary)) {
            return self::Sandbox;
        }

        return match (true) {
            str_contains(strtolower($message), 'timed out'), str_contains(strtolower($message), 'timeout') => self::Timeout,
            str_contains(strtolower($message), 'sandbox'), str_contains(strtolower($message), 'container') => self::Sandbox,
            default => self::Other,
        };
    }
}
