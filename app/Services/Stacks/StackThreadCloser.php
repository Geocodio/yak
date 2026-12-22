<?php

namespace App\Services\Stacks;

use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Models\Thread;
use App\Services\Threads\ThreadCloser;

/**
 * Closes every open child of a stack root. Children that wait for a place go
 * first, so none starts in the place a closed one frees. Then research children, so their worktrees and placeholders
 * are gone before any container teardown.
 */
class StackThreadCloser
{
    public function closeChildren(Thread $root): int
    {
        $closer = app(ThreadCloser::class);
        $closed = 0;

        $children = Thread::query()->withoutGlobalScopes()
            ->where('parent_thread_id', $root->id)
            ->where('status', ThreadStatus::Open)
            ->get()
            ->sortBy(fn (Thread $child): string => ($child->queued_for_slot_at !== null ? '0' : '1') . ($child->kind === ThreadKind::Research ? '0' : '1') . str_pad((string) $child->id, 12, '0', STR_PAD_LEFT));

        foreach ($children as $child) {
            $closer->close($child, 'parent_closed');
            $closed++;
        }

        return $closed;
    }
}
