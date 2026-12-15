<?php

namespace App\Observers;

use App\Models\Thread;
use App\Services\Push\Desktop\NeedsYouNudges;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Tells the needs-you nudges that something the number reads has changed. A failure is reported and never breaks the save.
 */
class NeedsYouNudgeObserver implements ShouldHandleEventsAfterCommit
{
    /** Saved on every step of a running turn; none of them feeds the number. */
    private const array QUIET_THREAD_ATTRIBUTES = ['current_step', 'last_activity_at', 'updated_at'];

    public function __construct(private readonly NeedsYouNudges $nudges) {}

    public function saved(Model $model): void
    {
        $changed = array_keys($model->getChanges());

        if ($changed === [] ? ! $model->wasRecentlyCreated : ($model instanceof Thread && array_diff($changed, self::QUIET_THREAD_ATTRIBUTES) === [])) {
            return;
        }

        $this->notify();
    }

    public function deleted(Model $model): void
    {
        $this->notify();
    }

    private function notify(): void
    {
        try {
            $this->nudges->somethingChanged();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
