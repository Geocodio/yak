<?php

namespace App\Services\Automations\Events;

use App\Enums\AutomationEventKind;
use App\Models\AutomationRun;
use App\Models\BranchDeployment;
use App\Models\Thread;
use App\Services\Automations\AutomationEvents;

/**
 * Events about Yak's own work: threads, previews and results of automations. The origin of a thread event is the
 * automation whose run started the root thread, so an automation never wakes itself with its own work.
 */
class ThreadEventSource
{
    public function __construct(
        private readonly AutomationEvents $events,
        private readonly EventOrigin $origin,
    ) {}

    public function opened(Thread $thread): void
    {
        $this->thread(AutomationEventKind::ThreadOpened, $thread, "opened:{$thread->id}");
    }

    public function closed(Thread $thread, string $reason): void
    {
        $this->thread(AutomationEventKind::ThreadClosed, $thread, "closed:{$thread->id}", ['reason' => $reason]);
    }

    /**
     * A thread has no failed state, so a failed turn is the failure. The turn id keeps one turn one event.
     */
    public function failed(Thread $thread, int $turnId): void
    {
        $this->thread(AutomationEventKind::ThreadFailed, $thread, "failed:{$turnId}");
    }

    /**
     * @param  string|null  $commitSha  the commit that failed; defaults to the deployment's current commit
     */
    public function previewFailed(BranchDeployment $deployment, ?string $commitSha = null): void
    {
        $commitSha ??= $deployment->current_commit_sha;
        $repository = $deployment->repository;
        [$originId, $depth, $chain] = $this->origin->forPullRequestNumber($repository->slug, $deployment->pr_number);

        $this->events->record(AutomationEventKind::PreviewFailed, $repository->slug, [
            'branch' => $deployment->branch_name,
            'number' => $deployment->pr_number,
            'sha' => $commitSha,
        ], "preview:{$deployment->id}:{$commitSha}", $originId, $depth, originChain: $chain);
    }

    /**
     * A run came to a result. Its own automation never wakes on it, and the run's depth carries on.
     */
    public function result(AutomationRun $run, ?Thread $thread, string $headline): void
    {
        $this->events->record(AutomationEventKind::AutomationResult, $run->repository ?? $thread?->repo, [
            'automation' => $run->automation->name,
            'automation_id' => $run->automation_id,
            'run_id' => $run->id,
            'headline' => $headline,
            'thread_id' => $thread?->id,
        ], "run:{$run->id}", $run->automation_id, $run->trigger_depth, $this->privateTo($run, $thread), $this->origin->forRun($run)[2]);
    }

    /**
     * Who alone may wake on a result: the person of a private thread, which a team automation can run in when its check
     * reads sensitive data, or of a private automation. Null when the team may.
     */
    private function privateTo(AutomationRun $run, ?Thread $thread): ?int
    {
        if ($thread?->isPrivate()) {
            return $thread->effectiveOwnerUserId() ?? 0;
        }

        return $run->automation->is_private ? ($run->automation->created_by_user_id ?? 0) : null;
    }

    /**
     * @param  array<string, mixed>  $more
     */
    private function thread(AutomationEventKind $kind, Thread $thread, string $dedupeKey, array $more = []): void
    {
        [$originId, $depth, $chain] = $this->origin->forThread($thread);

        $this->events->record($kind, $thread->repo, [
            'thread_id' => $thread->id,
            'title' => (string) $thread->title,
            'source' => $thread->source->value,
            ...$more,
        ], $dedupeKey, $originId, $depth, $thread->isPrivate() ? ($thread->effectiveOwnerUserId() ?? 0) : null, $chain);
    }
}
