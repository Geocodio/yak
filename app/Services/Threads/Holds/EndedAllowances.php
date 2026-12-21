<?php

namespace App\Services\Threads\Holds;

use App\Models\Thread;
use App\Models\ThreadAllowance;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An allowance belongs to the Claude session it was given in: a runner that starts without a resume id ends them all,
 * and the held steps that session left open with them.
 */
class EndedAllowances
{
    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    public function endFor(Thread $thread): int
    {
        app(StepHolds::class)->endFor($thread, endsUnsent: true);

        $ids = ThreadAllowance::query()->where('thread_id', $thread->id)->active()->pluck('public_id', 'id');
        $count = $ids->isEmpty() ? 0 : ThreadAllowance::query()->whereKey($ids->keys()->all())->active()->update(['ended_at' => now()]);

        if ($count > 0) {
            // The ids name the statements this session ended, which the conversation lists under it.
            $publicIds = array_values($ids->all());
            DB::afterCommit(function () use ($thread, $count, $publicIds): void {
                try {
                    $this->publisher->append($thread->id, 'allowances.ended', ['count' => $count, 'ids' => $publicIds]);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
        }

        return $count;
    }
}
