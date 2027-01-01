<?php

namespace App\Services\Projects;

use App\DataTransferObjects\LinearProjectSnapshot;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\RecordThreadStatesJob;
use App\Models\Project;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Support\Facades\DB;

/**
 * Closes projects and opens them again. Closing touches no thread: the open ones go on. A project closes when a person
 * says so or when its Linear project is over, and new work opens it again.
 */
class ProjectLifecycle
{
    /**
     * @throws ThreadActionRefused when somebody closed it a moment ago
     */
    public function close(Project $project, User $actor): Project
    {
        return $this->change($project, function (Project $locked) use ($actor): void {
            if ($locked->isClosed()) {
                throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, "\"{$locked->name}\" is closed already.");
            }

            $locked->update(['closed_at' => now(), 'close_reason' => 'person', 'closed_by_user_id' => $actor->id, 'reopened' => null]);
        });
    }

    /**
     * @param  bool  $isUndo  takes back a close, which leaves no word about who opened it again
     *
     * @throws ThreadActionRefused when somebody opened it a moment ago
     */
    public function open(Project $project, User $actor, bool $isUndo = false): Project
    {
        return $this->change($project, function (Project $locked) use ($actor, $isUndo): void {
            if (! $locked->isClosed()) {
                throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, "\"{$locked->name}\" is open already.");
            }

            if ($isUndo) {
                $locked->update(['closed_at' => null, 'close_reason' => null, 'closed_by_user_id' => null, 'reopened' => null]);

                return;
            }

            self::openLocked($locked, 'person', $actor, null);
        });
    }

    /**
     * Takes back what opened the project again: it is closed as it was before.
     *
     * @throws ThreadActionRefused when it is closed already, or nothing opened it
     */
    public function undoOpen(Project $project): Project
    {
        return $this->change($project, function (Project $locked): void {
            if ($locked->reopened === null || $locked->isClosed()) {
                throw ThreadActionRefused::because(ThreadActionRefused::PROJECT_CHANGED, "Somebody changed \"{$locked->name}\" a moment ago.");
            }

            $locked->update([...$locked->reopened['before'], 'reopened' => null]);
        });
    }

    /**
     * Brings the project in step with Linear. Only a change of the status there closes or opens it, so a project that
     * new work opened again after Linear completed it stays open.
     */
    public function followLinear(Project $project, LinearProjectSnapshot $linear, ?string $number = null): Project
    {
        return $this->change($project, function (Project $locked) use ($linear, $number): void {
            // A project that only a private team sees keeps its new name to itself, and its address, which holds the name.
            $isRenamed = $linear->isPublic && $linear->name !== $locked->linear_name;
            $hasNewStatus = $linear->statusType !== null && $linear->statusType !== $locked->linear_status_type;
            $locked->fill([
                // A name that somebody changed in Yak is theirs.
                ...$isRenamed && $locked->name === $locked->linear_name ? ['name' => $linear->name] : [],
                'linear_name' => $isRenamed ? $linear->name : $locked->linear_name,
                'linear_url' => $linear->isPublic && $linear->url !== null ? $linear->url : $locked->linear_url,
                'linear_number' => $number ?? $locked->linear_number,
                'linear_status_type' => $linear->statusType ?? $locked->linear_status_type,
            ]);

            if (! $hasNewStatus) {
                $locked->save();

                return;
            }

            if (LinearProjectSnapshot::isOverStatus($linear->statusType)) {
                $reason = $linear->statusType === 'canceled' ? 'linear_canceled' : 'linear_completed';

                // Completed after canceled, or the other way round, changes what the page says. A person's own close stays.
                if (! $locked->isClosed()) {
                    $locked->fill(['closed_at' => now(), 'close_reason' => $reason, 'closed_by_user_id' => null, 'reopened' => null]);
                } elseif ($locked->close_reason !== 'person') {
                    $locked->fill(['close_reason' => $reason]);
                }
            } elseif ($locked->isClosed() && $locked->close_reason !== 'person') {
                self::openLocked($locked, 'linear', null, null);
            }

            $locked->save();
        });
    }

    /**
     * Opens a locked, closed project and remembers who or what did it, and how it was closed before.
     *
     * @param  'person'|'thread'|'linear'  $cause
     * @return array{closed_at: string, close_reason: string|null, closed_by_user_id: int|null}
     */
    public static function openLocked(Project $locked, string $cause, ?User $actor, ?Thread $thread): array
    {
        $before = ['closed_at' => (string) $locked->closed_at?->toDateTimeString(), 'close_reason' => $locked->close_reason, 'closed_by_user_id' => $locked->closed_by_user_id];
        $locked->fill([
            'closed_at' => null,
            'close_reason' => null,
            'closed_by_user_id' => null,
            'reopened' => ['at' => now()->toIso8601String(), 'userId' => $actor?->id, 'threadId' => $thread?->id, 'cause' => $cause, 'before' => $before],
        ])->save();

        return $before;
    }

    /**
     * Reloads the pages and the sidebars that name the project.
     */
    public static function tellThreads(Project $project): void
    {
        DB::afterCommit(fn () => rescue(function () use ($project): void {
            foreach (Thread::query()->withoutGlobalScopes()->where('project_id', $project->id)->where('status', 'open')->pluck('id') as $threadId) {
                ThreadPageRevision::bump((int) $threadId);
                RecordThreadStatesJob::dispatchFor((int) $threadId);
            }
        }));
    }

    /**
     * @param  callable(Project): void  $apply
     */
    private function change(Project $project, callable $apply): Project
    {
        $locked = DB::transaction(function () use ($project, $apply): Project {
            $locked = Project::query()->lockForUpdate()->findOrFail($project->id);
            $apply($locked);

            return $locked;
        });

        if ($locked->wasChanged(['name', 'closed_at', 'close_reason'])) {
            self::tellThreads($locked);
        }

        return $locked;
    }
}
