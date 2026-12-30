<?php

namespace App\Jobs\Reviews;

use App\Models\ReviewCopy;
use App\Services\Reviews\App\ReviewCopyShells;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Makes the sandbox of a running copy ready for its person's terminal, also while the app in it still starts. */
class PrepareCopyShellJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** The sandbox can still boot, and its services with it. */
    public int $backoff = 3;

    /** The setup (900 s), the permissions (600 s) and two quick steps. */
    public int $timeout = 1590;

    public int $uniqueFor = 1590;

    public function __construct(public readonly int $copyId)
    {
        // The first setup takes minutes. The workers of `default` also take webhooks and notifications.
        $this->onQueue('yak-one-shots');
    }

    public function uniqueId(): string
    {
        return (string) $this->copyId;
    }

    public function handle(ReviewCopyShells $shells): void
    {
        $copy = ReviewCopy::findAnyones($this->copyId);

        if ($copy !== null) {
            $shells->prepare($copy);
        }
    }
}
