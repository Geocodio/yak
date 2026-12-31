<?php

namespace App\Services\Projects;

use App\DataTransferObjects\LinearProjectSnapshot;
use App\Enums\ProjectMoveCause;
use App\Enums\ProjectMoveState;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Projects\TellProjectMoveJob;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\ProjectFileVersion;
use App\Models\ProjectMove;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadSharing;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The one place that changes the project of a thread. A project is for the whole team, so a private thread that joins
 * one becomes a team thread: that takes its owner, never a teammate alone. Every change runs on the locked main thread
 * and leaves a row that Undo reads.
 */
class ProjectMoves
{
    public function __construct(
        private readonly ThreadAccess $access,
        private readonly ConnectionSensitivity $sensitivity,
        private readonly ThreadActions $actions,
        private readonly ThreadSharing $sharing,
        private readonly ProjectFiles $files,
    ) {}

    /**
     * A person moves the thread in Yak; null takes it out of its project.
     *
     * @param  int|null|false  $seenProjectId  the project that the person saw on the thread; false when nobody looked
     *
     * @throws AuthorizationException when the thread is private and somebody else's
     * @throws ThreadActionRefused when somebody moved the thread a moment ago, or it read a connection that not everybody may use
     */
    public function move(Thread $thread, ?Project $target, User $actor, int|null|false $seenProjectId = false, ProjectMoveCause $cause = ProjectMoveCause::Person, ?string $batch = null, bool $hasCreatedProject = false): ProjectMove
    {
        return $this->onLockedRoot($thread, function (Thread $root) use ($target, $actor, $seenProjectId, $cause, $batch, $hasCreatedProject): ProjectMove {
            $this->assertMayMove($root, $actor);

            if ($seenProjectId !== false && $root->project_id !== $seenProjectId) {
                $name = $root->currentProject()?->name;

                throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, $name === null
                    ? 'Somebody took this thread out of its project a moment ago.'
                    : "Somebody moved this thread to \"{$name}\" a moment ago.");
            }

            return $this->apply($root, $target, $cause, $actor, ['batch' => $batch, 'has_created_project' => $hasCreatedProject]);
        });
    }

    /**
     * A thread that starts in the project. The caller creates it in the same transaction, as a team thread; a closed
     * project opens again for it.
     */
    public function startIn(Thread $newThread, Project $project, User $starter): void
    {
        $locked = Project::query()->lockForUpdate()->findOrFail($project->id);

        if ($locked->isClosed()) {
            ProjectLifecycle::openLocked($locked, 'thread', $starter, $newThread);
            ProjectLifecycle::tellThreads($locked);
        }

        $newThread->forceFill(['project_id' => $locked->id])->save();
    }

    /**
     * The thread follows its issue. `$mover` is the person who moved the issue in Linear, when Yak knows them. A private
     * thread moves only when its owner did that; else its owner gets the question.
     *
     * @param  bool  $isNewIssue  the issue was only just added to the thread, which never moves a private thread by itself
     */
    public function follow(Thread $thread, ?Project $target, ?LinearProjectSnapshot $linear, ?User $mover, string $issueIdentifier, bool $isNewIssue = false): ?ProjectMove
    {
        return $this->onLockedRoot($thread, function (Thread $root) use ($target, $linear, $mover, $issueIdentifier, $isNewIssue): ?ProjectMove {
            $details = ['issue_identifier' => $issueIdentifier];

            if ($target !== null && $root->project_id === $target->id) {
                return null;
            }

            if ($root->visibility === ThreadVisibility::Private && ($target !== null || $linear !== null)) {
                $isOwnMove = ! $isNewIssue && $mover !== null && $this->access->isOwner($mover, $root);

                if (! $isOwnMove || ! $this->isShareable($root)) {
                    return $this->ask($root, $target, $linear, ProjectMoveCause::Linear, $mover, $issueIdentifier);
                }
            }

            if ($target === null && $linear !== null) {
                $target = app(ProjectCreator::class)->forLinear($linear, $mover);
                $details['has_created_project'] = $target->wasRecentlyCreated;
            }

            return $target === null && $root->project_id === null ? null : $this->apply($root, $target, ProjectMoveCause::Linear, $mover, $details);
        });
    }

    /**
     * The threads whose newest issue is in the Linear project of `$project` join it. A private one joins only when its
     * owner makes the link, and the answer to the press says that the team sees it now; the owner of any other private
     * one is asked. A thread that the person cannot open stays where it is. The moves share the batch, so one Undo takes
     * them all back.
     */
    public function joinByLink(Thread $thread, Project $project, User $actor, string $issueIdentifier, string $batch): ?ProjectMove
    {
        return $this->onLockedRoot($thread, function (Thread $root) use ($project, $actor, $issueIdentifier, $batch): ?ProjectMove {
            if ($root->project_id !== null) {
                return null;
            }

            if ($root->visibility === ThreadVisibility::Private && (! $this->access->isOwner($actor, $root) || ! $this->isShareable($root))) {
                return $this->ask($root, $project, null, ProjectMoveCause::Link, $actor, $issueIdentifier, $batch);
            }

            if (! $this->access->canDrive($actor, $root)) {
                return null;
            }

            return $this->apply($root, $project, ProjectMoveCause::Link, $actor, ['issue_identifier' => $issueIdentifier, 'batch' => $batch]);
        });
    }

    /**
     * The owner of a private thread answers whether it may move.
     *
     * @throws AuthorizationException when somebody else answers
     * @throws ThreadActionRefused when the question is answered or gone, or the thread cannot be shared
     */
    public function answer(ProjectMove $move, User $user, bool $isAllowed): ProjectMove
    {
        return $this->onLockedRoot($move->thread()->firstOrFail(), function (Thread $root) use ($move, $user, $isAllowed): ProjectMove {
            $asked = ProjectMove::query()->lockForUpdate()->findOrFail($move->id);

            if (! $this->access->isOwner($user, $root)) {
                throw new AuthorizationException('Only the owner of a private thread can move it to a project.');
            }

            if ($asked->state !== ProjectMoveState::Asking) {
                throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'This question is answered already.');
            }

            if (! $isAllowed) {
                $asked->update(['state' => ProjectMoveState::Declined]);
                $this->reload($root);

                return $asked;
            }

            $target = $asked->toProject;
            $hasCreatedProject = false;

            if ($target === null && $asked->linear_project !== null) {
                $target = app(ProjectCreator::class)->forLinear(LinearProjectSnapshot::fromArray($asked->linear_project), $user);
                $hasCreatedProject = $target->wasRecentlyCreated;
            }

            if ($target === null) {
                throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'That project does not exist any more.');
            }

            return $this->apply($root, $target, $asked->cause, $user, ['issue_identifier' => $asked->issue_identifier, 'batch' => $asked->batch, 'has_created_project' => $hasCreatedProject]);
        });
    }

    /**
     * Puts the thread back where it was, with who could see it then.
     *
     * @throws AuthorizationException when the thread was private and somebody else's
     * @throws ThreadActionRefused when the thread moved again since
     */
    public function undo(ProjectMove $move, User $user): ProjectMove
    {
        return $this->onLockedRoot($move->thread()->firstOrFail(), function (Thread $root) use ($move, $user): ProjectMove {
            $done = ProjectMove::query()->lockForUpdate()->findOrFail($move->id);

            if (! $this->access->canDrive($user, $root) || ($done->was_private && ! $this->access->isOwner($user, $root))) {
                throw new AuthorizationException('Only the owner can make this thread private again.');
            }

            $isLatest = ! ProjectMove::query()->where('thread_id', $root->id)->where('id', '>', $done->id)->where('state', ProjectMoveState::Done)->exists();

            if ($done->state !== ProjectMoveState::Done || ! $isLatest || $root->project_id !== $done->to_project_id) {
                throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'This thread moved again since then, so Yak left it where it is.');
            }

            $target = $done->toProject;
            $from = $done->fromProject;

            // Its owner can have made it private after it left. A project never holds a private thread.
            if ($from !== null && $root->visibility === ThreadVisibility::Private) {
                throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, 'This thread is private now, so Yak left it where it is. Its owner can move it to a project.');
            }

            $root->project_id = $from?->id;

            // A thread of a project is for the team, so it only turns private again when it goes back to no project.
            if ($done->was_private && $from === null) {
                $root->visibility = ThreadVisibility::Private;
                $this->files->withdraw($root, $done);
            }

            $root->save();
            $done->update(['state' => ProjectMoveState::Undone]);

            if ($target !== null) {
                $this->undoProjectChange($done, $target);
            }

            $this->actions->record($root, $from === null ? 'project.left' : 'project.moved', $user, ['text' => $from->name ?? $target?->name, 'isAlwaysShown' => true]);
            $this->reload($root);

            if ($done->was_private) {
                DB::afterCommit(fn () => $this->sharing->syncSandboxKeys($root));
            }

            return $done;
        });
    }

    /**
     * Takes back every move of one press that still can be, the last one first, so the move that made the project finds
     * it empty and takes it away.
     *
     * @return array{undone: int, skipped: int}
     */
    public function undoBatch(string $batch, User $user): array
    {
        $counts = ['undone' => 0, 'skipped' => 0];

        foreach (ProjectMove::query()->where('batch', $batch)->whereIn('state', [ProjectMoveState::Done, ProjectMoveState::Asking])->orderByDesc('id')->get() as $move) {
            if ($move->state === ProjectMoveState::Asking) {
                $move->update(['state' => ProjectMoveState::Overtaken]);
                ThreadPageRevision::bump($move->thread_id);

                continue;
            }

            try {
                $this->undo($move, $user);
                $counts['undone']++;
            } catch (AuthorizationException|ThreadActionRefused) {
                $counts['skipped']++;
            }
        }

        return $counts;
    }

    /**
     * A thread that turned private leaves its project, because a project never holds a private thread. The caller holds
     * the lock on the main thread.
     */
    public function leaveBecausePrivate(Thread $lockedRoot): void
    {
        $project = $lockedRoot->currentProject();

        if ($project === null) {
            return;
        }

        $lockedRoot->forceFill(['project_id' => null])->save();
        $this->actions->recordByYak($lockedRoot, 'project.left-private', $project->name);
        $this->reload($lockedRoot);
    }

    /**
     * @throws AuthorizationException
     */
    private function assertMayMove(Thread $root, User $actor): void
    {
        if ($root->visibility === ThreadVisibility::Private && ! $this->access->isOwner($actor, $root)) {
            throw new AuthorizationException('Only the owner of a private thread can move it to a project.');
        }

        if (! $this->access->canDrive($actor, $root)) {
            throw new AuthorizationException('You cannot move this thread.');
        }
    }

    private function isShareable(Thread $root): bool
    {
        try {
            $this->sensitivity->assertMayShare($root, null);

            return true;
        } catch (ThreadActionRefused) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function apply(Thread $root, ?Project $target, ProjectMoveCause $cause, ?User $actor, array $details): ProjectMove
    {
        $from = $root->currentProject();
        $locked = $target === null ? null : Project::query()->lockForUpdate()->findOrFail($target->id);
        $becomesTeam = $locked !== null && $root->visibility === ThreadVisibility::Private;

        if ($becomesTeam) {
            $this->sensitivity->assertMayShare($root, null);
            $root->visibility = ThreadVisibility::Team;
        }

        $closedBefore = $locked?->isClosed() === true ? ProjectLifecycle::openLocked($locked, $cause === ProjectMoveCause::Person ? 'thread' : 'linear', $actor, $root) : null;
        $root->project_id = $locked?->id;
        $root->save();

        ProjectMove::query()->where('thread_id', $root->id)->where('state', ProjectMoveState::Asking)->update(['state' => ProjectMoveState::Overtaken]);
        $move = ProjectMove::query()->create([
            ...$details,
            'thread_id' => $root->id,
            'from_project_id' => $from?->id,
            'to_project_id' => $locked?->id,
            'cause' => $cause,
            'state' => ProjectMoveState::Done,
            'actor_user_id' => $actor?->id,
            'was_private' => $becomesTeam,
            'closed_before' => $closedBefore,
        ]);

        $this->tell($root, $move, $from, $locked, $actor);

        if ($closedBefore !== null && $locked !== null) {
            ProjectLifecycle::tellThreads($locked);
        }

        if ($becomesTeam) {
            DB::afterCommit(function () use ($root, $actor): void {
                $this->sharing->syncSandboxKeys($root);
                $owner = $actor ?? User::query()->find($root->owner_user_id);

                if ($owner !== null) {
                    $this->sharing->settleAccessRequests($root, $owner);
                }
            });
        }

        return $move;
    }

    private function ask(Thread $root, ?Project $target, ?LinearProjectSnapshot $linear, ProjectMoveCause $cause, ?User $actor, string $issueIdentifier, ?string $batch = null): ProjectMove
    {
        ProjectMove::query()->where('thread_id', $root->id)->where('state', ProjectMoveState::Asking)->update(['state' => ProjectMoveState::Overtaken]);
        $move = ProjectMove::query()->create([
            'thread_id' => $root->id,
            'from_project_id' => $root->project_id,
            'to_project_id' => $target?->id,
            'linear_project' => $target === null ? $linear?->toArray() : null,
            'cause' => $cause,
            'state' => ProjectMoveState::Asking,
            'actor_user_id' => $actor?->id,
            'issue_identifier' => $issueIdentifier,
            'batch' => $batch,
        ]);

        $this->reload($root);
        TellProjectMoveJob::dispatch($move->id)->afterCommit();

        return $move;
    }

    /**
     * The line in the conversation, the pages that show the thread, and the owner who was not in Yak when it moved.
     */
    private function tell(Thread $root, ProjectMove $move, ?Project $from, ?Project $target, ?User $actor): void
    {
        $name = $target->name ?? $from?->name;

        if ($move->cause === ProjectMoveCause::Linear) {
            $this->actions->recordByYak($root, $target === null ? 'project.unfollowed' : 'project.followed', $name, $move->issue_identifier);
        } else {
            $kind = match (true) {
                $target === null => 'project.left',
                $move->cause === ProjectMoveCause::Make => 'project.made',
                default => 'project.moved',
            };
            $this->actions->record($root, $kind, $actor, ['text' => $name, 'isAlwaysShown' => true]);
        }

        $this->reload($root);

        if ($move->was_private && $move->cause === ProjectMoveCause::Linear) {
            TellProjectMoveJob::dispatch($move->id)->afterCommit();
        }
    }

    /**
     * Takes back what the move did to the project itself: a closed one that it opened closes again, and one that it made
     * goes away when nothing else is in it.
     */
    private function undoProjectChange(ProjectMove $move, Project $target): void
    {
        $locked = Project::query()->lockForUpdate()->findOrFail($target->id);

        if ($move->closed_before !== null && ! $locked->isClosed() && ($locked->reopened['threadId'] ?? null) === $move->thread_id) {
            $locked->update([...$move->closed_before, 'reopened' => null]);
            ProjectLifecycle::tellThreads($locked);
        }

        $isUntouched = $move->has_created_project
            && blank($locked->instructions)
            && ! $locked->decisions()->exists()
            && ! Thread::query()->withoutGlobalScopes()->where('project_id', $locked->id)->exists()
            // Also a file of this thread can hold versions of others.
            && ! ProjectFileVersion::query()
                ->whereIn('project_file_id', ProjectFile::query()->where('project_id', $locked->id)->select('id'))
                ->where(fn ($others) => $others->whereNull('thread_id')->orWhere('thread_id', '!=', $move->thread_id))
                ->exists();

        if ($isUntouched) {
            $locked->delete();
            DB::afterCommit(fn () => rescue(fn () => Storage::disk('artifacts')->deleteDirectory("projects/{$locked->id}")));
        }
    }

    private function reload(Thread $root): void
    {
        DB::afterCommit(fn () => rescue(function () use ($root): void {
            foreach (Thread::query()->withoutGlobalScopes()->whereKey($root->id)->orWhere('root_thread_id', $root->id)->pluck('id') as $threadId) {
                ThreadPageRevision::bump((int) $threadId);
            }
        }));
    }

    /**
     * @template Result
     *
     * @param  callable(Thread): Result  $change
     * @return Result
     */
    private function onLockedRoot(Thread $thread, callable $change): mixed
    {
        return DB::transaction(fn (): mixed => $change(Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->root_thread_id ?? $thread->id)), attempts: 3);
    }
}
