<?php

namespace App\Observers;

use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Push\Widgets\WidgetReloads;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Tells the widget reloads that something the widgets or the Mac menu bar read has changed. A failure is reported and never breaks the save.
 */
class WidgetReloadObserver implements ShouldHandleEventsAfterCommit
{
    /** Saved on every step of a running turn; none of them is in the fingerprint. */
    private const array QUIET_THREAD_ATTRIBUTES = ['current_step', 'last_activity_at', 'updated_at'];

    /** The only run attributes that change what a person is waited on for or what is running. */
    private const array TASK_RUN_ATTRIBUTES = ['turn_state', 'outcome', 'kind', 'driver_user_id', 'finished_at', 'runner_failure', 'thread_id'];

    public function __construct(private readonly WidgetReloads $reloads) {}

    public function saved(Model $model): void
    {
        $changed = array_keys($model->getChanges());

        // An insert records no changes. A save that wrote nothing is skipped, and so is a save of only attributes that no widget or needs-you row reads.
        if ($changed === [] ? ! $model->wasRecentlyCreated : $this->isQuiet($model, $changed)) {
            return;
        }

        $this->notify();
    }

    /**
     * @param  list<string>  $changed
     */
    private function isQuiet(Model $model, array $changed): bool
    {
        return match (true) {
            $model instanceof Thread => array_diff($changed, self::QUIET_THREAD_ATTRIBUTES) === [],
            // Heartbeats, usage counters and runner notes are saved all through a turn.
            $model instanceof TaskRun => array_intersect($changed, self::TASK_RUN_ATTRIBUTES) === [],
            default => false,
        };
    }

    public function deleted(Model $model): void
    {
        $this->notify();
    }

    private function notify(): void
    {
        try {
            $this->reloads->somethingChanged();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
