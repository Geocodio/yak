<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Takes a picture of the page a note on the running app was pinned on, with the sandbox's own browser.
 */
class CaptureAppNoteScreenshotJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $noteId) {}

    public function handle(): void {}
}
