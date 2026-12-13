<?php

namespace App\Services\Stacks;

use App\Models\Thread;
use App\Services\Plans\JointTest;

/**
 * Asks what a main thread and its sub-threads can do next: whether the test of all parts starts, and whether all of it
 * is ready. Everything that can change an answer asks here: the end of a turn, a push, a CI result, a pull request, a
 * walkthrough that is done, a part that is dropped, and the minute sweep. Asking again changes nothing.
 */
class StackProgress
{
    public function __construct(private readonly JointTest $jointTest, private readonly StackReadyNotifier $ready) {}

    public function check(?int $threadId): void
    {
        $root = $threadId === null ? null : Thread::query()->withoutGlobalScopes()->find($threadId)?->rootThread();

        if ($root === null || ! $root->isOpen()) {
            return;
        }

        rescue(function () use ($root): void {
            $plan = $root->plan()->first();
            $plan === null || $this->jointTest->checkStart($plan);
        });
        rescue(fn () => $this->ready->check($root));
    }
}
