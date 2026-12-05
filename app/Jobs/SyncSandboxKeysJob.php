<?php

namespace App\Jobs;

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\Ssh\SandboxAuthorizedKeys;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Rewrites a running sandbox's authorized_keys after the people a thread is shared with changed, so a person
 * who lost access loses shell access too. A sandbox that is not running is rewritten when it wakes.
 */
class SyncSandboxKeysJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Thread $thread) {}

    public function handle(SandboxAuthorizedKeys $authorizedKeys): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->thread->id);

        if ($thread === null || ! $thread->isOpen() || $thread->sandbox_state !== ThreadSandboxState::Running) {
            return;
        }

        $authorizedKeys->sync($thread);
    }
}
