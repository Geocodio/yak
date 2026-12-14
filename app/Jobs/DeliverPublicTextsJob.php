<?php

namespace App\Jobs;

use App\Services\Stacks\PublicTextChecks;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Delivers the texts of one public sub-thread that a person sent and that did not arrive. It can wake a sandbox, so
 * each sub-thread has its own job. The minute sweep queues it again while a text is missing.
 */
final class DeliverPublicTextsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public readonly int $childThreadId)
    {
        $this->onQueue('yak-claude');
    }

    public function uniqueId(): string
    {
        return (string) $this->childThreadId;
    }

    public function handle(PublicTextChecks $checks): void
    {
        $checks->deliverPending($this->childThreadId);
    }
}
