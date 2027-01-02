<?php

namespace App\Jobs\Deployments;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Does nothing: a template is deleted with its snapshots before the next one is made, so no old snapshot is left over.
 */
// shortcut: the previous release can still have this job queued, remove the class in the next release.
class GarbageCollectTemplateSnapshotsJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void {}
}
