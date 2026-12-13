<?php

namespace App\Jobs\Concerns;

use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Services\TaskLogger;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\YakPersonality;

trait EndsHeldTurns
{
    /**
     * Ends the task of a private thread that its owner has not agreed to publish. Its commits stay in the sandbox, so
     * there is no push, no CI and no pull request to wait for. Publishing later picks the work up from there.
     */
    private function endsHeld(string $summary): bool
    {
        if ($this->task->thread === null || ! ThreadPublishGuard::holdsBack($this->task->thread)) {
            return false;
        }

        $this->task->update([
            'status' => TaskStatus::Success,
            'completed_at' => now(),
            'result_summary' => $summary,
            'model_used' => config('yak.default_model'),
        ]);

        TaskLogger::info($this->task, 'Commits stay in the sandbox until the owner publishes them');
        SendNotificationJob::dispatch($this->task, NotificationType::Result, YakPersonality::generate(NotificationType::Result, $summary));

        return true;
    }
}
