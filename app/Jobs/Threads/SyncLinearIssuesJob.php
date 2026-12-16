<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Linear\LinearIssueSync;
use App\Services\Linear\ThreadLinearIssues;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Moves the Linear tickets of a thread family after work ended: a merged family closes its tickets, a cancelled task
 * stops them. Runs in the queue so a webhook or a request never waits on Linear.
 */
class SyncLinearIssuesJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const MERGED = 'merged';

    public const CANCELLED = 'cancelled';

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 300;

    /**
     * @param  'merged'|'cancelled'  $event
     * @param  int  $subjectId  The root thread id of a merged family, or the id of a cancelled task
     */
    public function __construct(public readonly string $event, public readonly int $subjectId)
    {
        $this->onQueue('default');
    }

    public static function familyMerged(Thread $root): void
    {
        self::dispatch(self::MERGED, $root->id);
    }

    public static function taskCancelled(YakTask $task): void
    {
        if (app(ThreadLinearIssues::class)->forTask($task)->isEmpty()) {
            return;
        }

        self::dispatch(self::CANCELLED, $task->id);
    }

    public function uniqueId(): string
    {
        return "{$this->event}:{$this->subjectId}";
    }

    public function handle(LinearIssueSync $sync): void
    {
        if ($this->event === self::MERGED) {
            $root = Thread::query()->withoutGlobalScopes()->find($this->subjectId);
            $root !== null && $sync->familyMerged($root);

            return;
        }

        $task = YakTask::query()->withoutGlobalScopes()->find($this->subjectId);
        $task !== null && $sync->cancelled($task);
    }
}
