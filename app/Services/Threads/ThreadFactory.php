<?php

namespace App\Services\Threads;

use App\DataTransferObjects\ResolvedAccount;
use App\Enums\AutomationRunState;
use App\Enums\RepositoryRole;
use App\Enums\ThreadSessionKind;
use App\Mcp\ThreadReadAccess;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\Events\ThreadEventSource;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\SessionStore\SessionSync;
use App\Support\AttachmentReferences;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ThreadFactory
{
    public function __construct(
        private readonly ClaudeAccountResolver $resolver,
        private readonly SessionSync $sessionSync,
        private readonly ThreadOrigin $origin,
        private readonly ThreadCloser $closer,
    ) {}

    /**
     * The thread a task belongs to: a root task starts one, a follow-up
     * joins the thread of its conversation's root. A closed thread stays closed
     * until a person opens it again, so a task whose thread is closed continues in a new thread
     * with a fresh account resolution and no session to resume.
     */
    public function forTask(YakTask $task): Thread
    {
        if ($task->thread_id !== null) {
            $thread = Thread::query()->findOrFail($task->thread_id);

            if ($thread->isOpen()) {
                return $thread;
            }
        }

        $threadId = $this->openThreadIdOf($task->rootTask());

        if ($task->thread_id !== $threadId) {
            $task->withoutTimestamps(fn () => $task->forceFill(['thread_id' => $threadId])->save());
        }

        return Thread::query()->findOrFail($threadId);
    }

    /**
     * The thread of a request whose repository is not known yet: `repo` is
     * the unknown marker, there is no repository row and no sandbox, and
     * `attachRepository` completes it once the repository is chosen.
     */
    public function forRequestWithoutRepository(YakTask $root): Thread
    {
        return DB::transaction(function () use ($root): Thread {
            $thread = $this->create(Thread::UNKNOWN_REPOSITORY, $root, null, null);
            $root->withoutTimestamps(fn () => $root->forceFill(['thread_id' => $thread->id])->save());

            return $thread;
        });
    }

    /**
     * Gives a thread without a repository its primary repository. A thread
     * that has not run yet also resolves its Claude account again, because
     * the account choice depends on the repository.
     */
    public function attachRepository(Thread $thread, string $repo): void
    {
        DB::transaction(function () use ($thread, $repo): void {
            $locked = Thread::query()->lockForUpdate()->findOrFail($thread->id);

            if ($locked->hasRepository()) {
                return;
            }

            $locked->repo = $repo;

            if (! $locked->runs()->exists()) {
                $starter = $locked->created_by_user_id === null ? null : User::query()->find($locked->created_by_user_id);
                $root = YakTask::query()->withoutGlobalScopes()->where('thread_id', $locked->id)->oldest('id')->first();
                $resolved = $this->resolve($root, $starter, $repo);
                $locked->forceFill(['claude_account_id' => $resolved->account?->id, 'model' => $resolved->model, 'effort' => $resolved->effort]);
            }

            $locked->save();
            $this->addPrimaryRepository($locked, $locked->branch);
            $thread->setRawAttributes($locked->getAttributes(), true);
            ThreadShowChanged::publish($locked->id);
        });
    }

    /**
     * The thread `/clear` starts: same repository and branch, a fresh account
     * resolution, the same visibility and owner, and no session to resume.
     */
    public function continuing(Thread $previous, YakTask $task): Thread
    {
        return DB::transaction(function () use ($previous, $task): Thread {
            $thread = $this->create($task->repo, $task, $previous->branch, $previous->id);
            $thread->forceFill([
                'visibility' => $previous->effectiveVisibility(),
                'owner_user_id' => $previous->effectiveOwnerUserId(),
                'former_owner_ids' => $previous->rootThread()->former_owner_ids,
            ])->save();
            $this->carryOver($previous, $thread);
            $takesRequest = ! YakTask::query()->withoutGlobalScopes()->where('thread_id', $previous->id)->where('id', '<', $task->id)->exists();
            $task->forceFill(['thread_id' => $thread->id])->save();

            if ($takesRequest) {
                $this->linkRequest($previous->id, $thread->id);
            }

            return $thread;
        });
    }

    /**
     * Moves a request to another repository without losing its page: the
     * thread closes, a thread in the new repository continues it with the
     * same origin, and the conversation's tasks follow. Past runs stay on
     * the closed thread. The unknown marker moves the request into a thread
     * that waits for its repository.
     */
    public function moved(Thread $from, YakTask $task, string $repo): Thread
    {
        $thread = DB::transaction(function () use ($from, $task, $repo): Thread {
            $lockedFrom = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($from->id);
            $root = $task->rootTask();
            $thread = $this->create($repo, $root, null, $lockedFrom->id);
            $thread->forceFill([
                'visibility' => $lockedFrom->effectiveVisibility(),
                'owner_user_id' => $lockedFrom->effectiveOwnerUserId(),
                'former_owner_ids' => $lockedFrom->rootThread()->former_owner_ids,
            ])->save();

            $this->carryOver($lockedFrom, $thread);

            YakTask::query()->withoutGlobalScopes()->where('thread_id', $lockedFrom->id)->whereIn('id', $root->conversation()->pluck('id'))->lockForUpdate()->get()
                ->each(fn (YakTask $member) => $member->withoutTimestamps(fn () => $member->forceFill(['thread_id' => $thread->id])->save()));

            $lockedFrom->forceFill(['close_reason' => 'moved'])->save();
            $this->linkRequest($lockedFrom->id, $thread->id);

            return $thread;
        });

        try {
            $this->closer->close($from, 'moved');
        } catch (\Throwable $exception) {
            report($exception);
        }

        $task->setAttribute('thread_id', $thread->id);
        $task->syncOriginalAttribute('thread_id');

        return $thread;
    }

    /**
     * What a thread keeps when its conversation goes on in a new one: the people it is shared with, the connections it
     * read or that a person turned on, its automation, and whose branch it works on. A run that has not ended moves along, because its message waits in the conversation.
     */
    private function carryOver(Thread $from, Thread $to): void
    {
        ThreadShare::query()->where('thread_id', $from->root_thread_id ?? $from->id)->pluck('user_id')
            ->each(fn (int $userId) => ThreadShare::query()->create(['thread_id' => $to->id, 'user_id' => $userId]));

        app(ConnectionSensitivity::class)->copyUses($from, $to);

        // The conversation stays in its project. That opens no closed project, because this is not new work.
        $to->forceFill(['project_id' => $from->rootThread()->project_id])->save();

        // The files go on in the new thread, so the Ideas page does not list the old one too.
        if ($from->is_idea) {
            $from->forceFill(['is_idea' => false])->save();
        }

        // Another repository does not have that branch.
        if ($from->builds_on_existing_branch && $from->repo === $to->repo) {
            $to->forceFill(['builds_on_existing_branch' => true, 'started_from_pull_request' => $from->started_from_pull_request])->save();
        }

        // Who may turn connections on depends on the repository, so another one starts with them off.
        if ($from->connections_turned_on_by_user_id !== null && $from->repo === $to->repo) {
            $to->forceFill(['connections_turned_on_by_user_id' => $from->connections_turned_on_by_user_id])->save();
        }

        if ($from->started_by_run_id !== null) {
            $to->forceFill(['started_by_run_id' => $from->started_by_run_id, 'automation_key' => $from->automation_key])->save();
        }

        if ($from->automation_run_id !== null) {
            $to->forceFill(['automation_run_id' => $from->automation_run_id, 'title' => $from->title, 'title_source' => $from->title_source])->save();
            AutomationRun::query()->where('thread_id', $from->id)->whereIn('state', [AutomationRunState::Waiting, AutomationRunState::Running])->update(['thread_id' => $to->id]);
        }
    }

    /**
     * The root's open thread, created when the root has none or its thread
     * is closed. The root row is locked while it is read, so two tasks of one
     * conversation cannot each create a thread.
     */
    private function openThreadIdOf(YakTask $root): int
    {
        return DB::transaction(function () use ($root): int {
            $locked = YakTask::query()->lockForUpdate()->findOrFail($root->id);
            $current = $locked->thread_id === null ? null : Thread::query()->find($locked->thread_id);

            if ($current?->isOpen() === true) {
                return $current->id;
            }

            $continuesLegacy = $current?->is_legacy === true;
            $seedsFromRoot = $locked->thread_id === null || $continuesLegacy;
            $thread = $this->create($locked->repo, $locked, $seedsFromRoot ? $locked->branch_name : null, $current?->id);

            if ($current !== null) {
                $thread->forceFill([
                    'visibility' => $current->effectiveVisibility(),
                    'owner_user_id' => $current->effectiveOwnerUserId(),
                    'former_owner_ids' => $current->rootThread()->former_owner_ids,
                ])->save();
                $this->carryOver($current, $thread);
            }

            if ($current !== null && $continuesLegacy) {
                YakTask::query()->withoutGlobalScopes()->where('thread_id', $current->id)->whereIn('id', $locked->conversation()->pluck('id'))
                    ->toBase()->update(['thread_id' => $thread->id]);
            }

            if ($seedsFromRoot && $locked->session_id !== null) {
                // A missing transcript means the session is gone (a review's sandbox is destroyed),
                // so the main session is only recorded when it can be resumed; otherwise the thread starts fresh.
                if ($this->sessionSync->seedFromLegacyTranscript($thread, $locked->session_id)) {
                    $thread->sessions()->create(['session_id' => $locked->session_id, 'kind' => ThreadSessionKind::Main]);
                }
            }

            $locked->withoutTimestamps(fn () => $locked->forceFill(['thread_id' => $thread->id])->save());

            if ($current !== null) {
                $this->linkRequest($current->id, $thread->id);
            }

            return $thread->id;
        });
    }

    /**
     * Says where the request of a thread went when the task that holds it left. The first link stays: it took the
     * oldest request along.
     */
    private function linkRequest(int $fromId, int $toId): void
    {
        Thread::query()->withoutGlobalScopes()->whereKey($fromId)->whereNull('moved_to_thread_id')
            ->toBase()->update(['moved_to_thread_id' => $toId]);
    }

    private function resolve(?YakTask $root, ?User $starter, string $repo): ResolvedAccount
    {
        return $starter === null && in_array($root?->source, RunawayGuard::SELF_STARTED_SOURCES, true)
            ? $this->resolver->forObservation($repo)
            : $this->resolver->forNewThread($starter, $repo, null, null);
    }

    private function create(string $repo, YakTask $root, ?string $branch, ?int $continuedFromThreadId): Thread
    {
        $starter = $root->started_by_user_id === null ? null : User::query()->find($root->started_by_user_id);
        $resolved = $this->resolve($root, $starter, $repo);
        $headline = AttachmentReferences::stripFromText($root->headline());
        // A thread that goes on from another keeps its title, so the conversation reads as the same one.
        $earlier = $continuedFromThreadId === null ? null : Thread::query()->withoutGlobalScopes()->find($continuedFromThreadId);
        $earlierTitle = $earlier?->title;
        $title = filled($earlierTitle) ? (string) $earlierTitle : Str::limit($headline !== '' ? $headline : $repo, 120, '');
        // The earlier thread's agent may have pushed to the branch this one goes on with, so this one keeps the earlier
        // settings baseline from GitHub, and a change the earlier runner saw, instead of reading the branch again.
        $settings = $earlier !== null && $earlier->repo === $repo && $earlier->settings_baseline_commit !== null
            ? ['settings_baseline' => $earlier->settings_baseline, 'settings_baseline_content' => $earlier->settings_baseline_content, 'settings_baseline_commit' => $earlier->settings_baseline_commit, 'settings_changed_at' => $earlier->settings_changed_at]
            : [];

        $thread = Thread::query()->create([
            'name' => Str::limit(Str::slug($title), 40, '') . '-' . Str::lower(Str::random(6)),
            'title' => $title,
            'repo' => $repo,
            'created_by_user_id' => $root->started_by_user_id,
            'continued_from_thread_id' => $continuedFromThreadId,
            'claude_account_id' => $resolved->account?->id,
            'model' => $resolved->model,
            'effort' => $resolved->effort,
            'branch' => $branch,
            // An idea that moves to a repository becomes a change of that repository.
            'is_idea' => $earlier !== null && $earlier->is_idea && $earlier->repo === $repo,
            // Its title and its request go on here.
            'holds_text_of_another_thread' => $earlier !== null && ThreadReadAccess::passesOnPrivateText($earlier),
            ...$settings,
            ...$this->origin->forRequest($root),
        ]);

        if ($thread->hasRepository()) {
            $this->addPrimaryRepository($thread, $branch);
        }

        app(ThreadEventSource::class)->opened($thread);

        return $thread;
    }

    private function addPrimaryRepository(Thread $thread, ?string $branch): void
    {
        $thread->repositories()->create(['repo' => $thread->repo, 'role' => RepositoryRole::Primary, 'sandbox_path' => (string) config('yak.sandbox.workspace_path', '/workspace'), 'branch' => $branch]);
    }
}
