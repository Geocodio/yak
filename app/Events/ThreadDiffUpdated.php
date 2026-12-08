<?php

namespace App\Events;

use App\Models\Thread;
use App\Models\ThreadDiff;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A thread's stored diff was replaced by a fresh capture.
 */
class ThreadDiffUpdated
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly Thread $thread, public readonly ThreadDiff $diff) {}
}
