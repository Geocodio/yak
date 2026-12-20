<?php

namespace App\Services\Threads\Holds;

use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An allowance belongs to the Claude session it was given in: a runner that starts without a resume id ends them all.
 */
class EndedAllowances
{
    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    public function endFor(Thread $thread): int
    {
        $count = ThreadAllowance::query()->where('thread_id', $thread->id)->active()->update(['ended_at' => now()]);

        if ($count > 0) {
            DB::afterCommit(function () use ($thread, $count): void {
                try {
                    $this->publisher->append($thread->id, 'allowances.ended', ['count' => $count]);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
        }

        return $count;
    }
}
