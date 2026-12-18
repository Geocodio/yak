<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Models\Thread;
use App\Services\Threads\ThreadReviewFlow;
use Laravel\Mcp\Request;

/**
 * A tool of the address turn: it works on the review feedback of the pull requests the calling thread holds. It exists
 * only while thread reviews are on, and only inside a thread.
 */
abstract class ReviewTool extends YakTool
{
    public function hiddenIn(Thread $thread): bool
    {
        return ! ThreadReviewFlow::enabled() || $thread->hasPublicRepoLimits();
    }

    public function shouldRegister(Request $request): bool
    {
        return ThreadReviewFlow::enabled() && app()->bound(ToolCaller::class) && app(ToolCaller::class)->thread !== null;
    }

    protected function optionalNumber(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }
}
