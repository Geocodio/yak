<?php

namespace App\Jobs\Threads;

use App\DataTransferObjects\PendingExistingWork;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Stacks\BriefFiles;
use App\Services\Threads\ExistingWork\ResolveExistingWork;
use App\Services\Threads\SeparateThreadCard;
use App\Services\Threads\ThreadStarter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Copies the files that Claude named into the separate thread it started, then starts the first turn there. A file that
 * was written in this turn is still in the sandbox of the thread that asked. A file never holds the thread back: what
 * cannot come along is named on the card and in the request.
 */
class StartSeparateThreadJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /**
     * @param  list<string>  $files
     */
    public function __construct(
        public readonly int $threadId,
        public readonly int $fromThreadId,
        public readonly array $files,
        public readonly ?int $pullRequest = null,
        public readonly ?string $branch = null,
    ) {
        $this->onQueue('yak-interactive');
    }

    public function handle(BriefFiles $briefFiles): void
    {
        [$thread, $from, $task] = $this->models();

        // A copy that comes after yak:reap-lost-pending started the thread changes nothing.
        if ($thread === null || $from === null || $task === null || SeparateThreadCard::waitingStart($from->id, $thread->id) === null) {
            return;
        }

        $copied = $briefFiles->copy($this->files, $from, $task);
        $this->start($thread, $from, $task, count($copied['attachmentIds']), $copied['missing']);
    }

    /**
     * Gives the thread the limits of the sensitive connections that the first thread read. The turn there went on after it
     * asked for this thread, so a file can hold what it read since. False, without the files, when a reader may not use one.
     */
    private function carriesLimits(Thread $thread, Thread $from, YakTask $task): bool
    {
        $sensitivity = app(ConnectionSensitivity::class);

        if ($sensitivity->mayCarryInto($thread, $from) && $sensitivity->carryInto($thread, $from, User::query()->find($task->started_by_user_id), $from->runs()->max('id'))) {
            return true;
        }

        $task->attachments()->withoutGlobalScopes()->whereNull('thread_turn_message_id')->whereNull('thread_note_id')->get()->each(fn (TaskAttachment $attachment) => $attachment->delete());

        return false;
    }

    public function failed(Throwable $exception): void
    {
        report($exception);
        $this->startWithoutCopying();
    }

    /**
     * The start of a separate thread whose job was lost, or null when the task does not wait for one.
     */
    public static function lost(YakTask $task): ?self
    {
        $fromThreadId = $task->startedFromThreadId();
        $start = $fromThreadId === null ? null : SeparateThreadCard::waitingStart($fromThreadId, (int) $task->thread_id);

        return $start === null ? null : new self((int) $task->thread_id, (int) $fromThreadId, $start['names'], $start['pullRequest'], $start['branch']);
    }

    /**
     * Starts the thread with the files it has already, and names the others on the card and in the request.
     */
    public function startWithoutCopying(): void
    {
        [$thread, $from, $task] = $this->models();

        if ($thread !== null && $from !== null && $task !== null) {
            $copied = $task->attachments()->withoutGlobalScopes()->whereNull('thread_turn_message_id')->whereNull('thread_note_id')->pluck('original_name')->all();
            $missing = array_map(fn (string $name): string => "{$name} (could not be copied)", array_values(array_diff($this->files, $copied)));
            $this->start($thread, $from, $task, count($copied), $missing);
        }
    }

    /**
     * @param  list<string>  $missing
     */
    private function start(Thread $thread, Thread $from, YakTask $task, int $files, array $missing): void
    {
        // A person can close the thread while the files are copied.
        $thread->refresh();

        if ($files > 0 && ! $this->carriesLimits($thread, $from, $task)) {
            $files = 0;
            $missing = array_map(fn (string $name): string => "{$name} (this thread read a sensitive connection)", $this->files);
        }

        if ($thread->isOpen() && ! $thread->runs()->exists()) {
            if ($missing !== []) {
                $task->update(['description' => $task->description . "\n\nThese files could not come along: " . implode(', ', $missing) . '. Ask for the ones you need.']);
            }

            if ($this->pullRequest === null && $this->branch === null) {
                app(ThreadStarter::class)->launch($thread, $task);
            } else {
                // The check with GitHub has its own run, which the page shows with a Retry only while the task has no stamp.
                $task->update(['dispatched_at' => null]);
                ResolveExistingWork::start($thread, new PendingExistingWork($this->pullRequest, $this->branch), User::query()->find($task->started_by_user_id));
            }
        }

        if (! $thread->isOpen()) {
            // Nothing waits any more, so yak:reap-lost-pending must not run the request of a closed thread in a new one.
            $task->update(['dispatched_at' => null]);
        }

        app(SeparateThreadCard::class)->publish($from, $thread, 'started', $files, $missing);
    }

    /**
     * @return array{0: ?Thread, 1: ?Thread, 2: ?YakTask}
     */
    private function models(): array
    {
        return [
            Thread::query()->withoutGlobalScopes()->find($this->threadId),
            Thread::query()->withoutGlobalScopes()->find($this->fromThreadId),
            YakTask::query()->withoutGlobalScopes()->where('thread_id', $this->threadId)->oldest('id')->first(),
        ];
    }
}
