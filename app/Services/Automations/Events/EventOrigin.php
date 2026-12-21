<?php

namespace App\Services\Automations\Events;

use App\Models\AutomationRun;
use App\Models\Thread;
use App\Models\ThreadRepository;

/**
 * Finds out which automation's work caused an event, so that an automation never wakes itself and a chain of
 * automations has a depth. The origin is the run that started the root thread of the subject, or else the run it belongs to.
 */
class EventOrigin
{
    /**
     * @return array{0: int|null, 1: int, 2: list<int>} the automation, how deep in a chain its run was, and every automation the chain came through; `[null, 0, []]` for a person's work
     */
    public function forThread(?Thread $thread): array
    {
        if ($thread === null) {
            return [null, 0, []];
        }

        $root = $thread->rootThread();
        $runId = $thread->started_by_run_id ?? $thread->automation_run_id ?? $root->started_by_run_id ?? $root->automation_run_id;

        return $this->forRun($runId === null ? null : AutomationRun::query()->find($runId));
    }

    /**
     * @return array{0: int|null, 1: int, 2: list<int>}
     */
    public function forPullRequest(?string $pullRequestUrl): array
    {
        if ($pullRequestUrl === null || $pullRequestUrl === '') {
            return [null, 0, []];
        }

        $row = ThreadRepository::query()->where('pull_request_url', $pullRequestUrl)->latest('thread_id')->first();

        return $this->forThread($row === null ? null : Thread::query()->withoutGlobalScopes()->find($row->thread_id));
    }

    /**
     * @return array{0: int|null, 1: int, 2: list<int>}
     */
    public function forPullRequestNumber(string $repo, ?int $number): array
    {
        $row = $number === null ? null : ThreadRepository::query()->where('repo', $repo)->where('pull_request_number', $number)->latest('thread_id')->first();

        return $this->forThread($row === null ? null : Thread::query()->withoutGlobalScopes()->find($row->thread_id));
    }

    /**
     * @return array{0: int|null, 1: int, 2: list<int>}
     */
    public function forRun(?AutomationRun $run): array
    {
        return $run === null ? [null, 0, []] : [$run->automation_id, $run->trigger_depth, [...($run->origin_chain ?? []), $run->automation_id]];
    }
}
