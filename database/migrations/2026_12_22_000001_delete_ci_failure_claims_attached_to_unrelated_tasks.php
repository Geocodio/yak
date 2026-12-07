<?php

use App\Models\CiFailureClaim;
use Illuminate\Database\Migrations\Migration;

/**
 * A task's own claims are written in the same transaction that creates it.
 * A claim written later was attached to a task that was fixing a different
 * failure, so it hides that failure from any fix.
 */
return new class extends Migration
{
    public function up(): void
    {
        CiFailureClaim::query()
            ->with('task')
            ->whereNotNull('yak_task_id')
            ->get()
            ->filter(fn (CiFailureClaim $claim): bool => $claim->task?->created_at !== null
                && $claim->created_at?->gt($claim->task->created_at->copy()->addMinute()))
            ->each(fn (CiFailureClaim $claim): ?bool => $claim->delete());
    }
};
