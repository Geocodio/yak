<?php

namespace App\Jobs\Threads;

use App\Models\Thread;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Holds\SettingsStopInspector;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Reads from GitHub where the settings change that stopped a sandbox's threads comes from, so the stop card can name the
 * commit or pull request. Until it has, the card reads as a change the agent made.
 */
class InspectSettingsStopJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 60;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(public readonly int $ownerThreadId)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return (string) $this->ownerThreadId;
    }

    public function handle(SettingsStopInspector $inspector): void
    {
        $owner = Thread::query()->withoutVisibilityScope()->find($this->ownerThreadId);

        if ($owner === null || $owner->settings_stop === null) {
            return;
        }

        $inspector->inspect($owner);

        foreach (Thread::query()->withoutVisibilityScope()->where('id', $owner->id)->orWhere('parent_thread_id', $owner->id)->get() as $thread) {
            RemoteAudience::forThread($thread)->notify();
        }
    }
}
