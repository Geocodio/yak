<?php

namespace App\DataTransferObjects;

use App\Models\YakTask;

/**
 * A fix that Yak works on, or finished, in another thread for a check that fails on several branches.
 */
readonly class KnownCiFix
{
    /**
     * @param  'working'|'open'|'merged'  $state  open and merged are about the fix's pull request
     * @param  bool  $isAwaited  the branch waits for this fix and is updated once it merges
     */
    public function __construct(
        public int $taskId,
        public string $state,
        public ?int $pullRequestNumber,
        public ?string $pullRequestUrl,
        public bool $isAwaited = false,
    ) {}

    /**
     * @param  'working'|'open'|'merged'  $state
     */
    public static function of(YakTask $task, string $state, bool $isAwaited): self
    {
        return new self($task->id, $state, $task->pullRequestNumber(), $task->pr_url, $isAwaited);
    }

    /** The fix in a sentence: its pull request, or the thread while there is none. */
    public function name(): string
    {
        return $this->pullRequestNumber === null ? 'another Yak thread' : "#{$this->pullRequestNumber}";
    }
}
