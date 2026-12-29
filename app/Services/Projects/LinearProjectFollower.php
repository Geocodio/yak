<?php

namespace App\Services\Projects;

use App\Channels\Linear\LinearIssueClient;
use App\DataTransferObjects\LinearProjectSnapshot;
use App\Enums\ProjectMoveState;
use App\Enums\ThreadStatus;
use App\Models\Project;
use App\Models\ProjectMove;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Threads\ThreadPageRevision;
use RuntimeException;

/**
 * Moves threads along with their Linear tickets. Two rules keep it right: Yak asks Linear where the ticket is now,
 * because an event can be late, and it compares that with where it last saw the ticket, so a thread that a person moved
 * by hand stays where they put it. Only the ticket that was added last counts.
 */
class LinearProjectFollower
{
    public function __construct(
        private readonly LinearIssueClient $client,
        private readonly ProjectMoves $moves,
        private readonly ProjectLifecycle $lifecycle,
    ) {}

    /**
     * @throws RuntimeException when Linear does not answer
     */
    public function look(ThreadLinearIssue $row): void
    {
        $found = $this->client->projectOfIssueOrFail($row->linear_issue_id);

        if ($found === null) {
            return;
        }

        $row->refresh();
        $linear = $found['project'];
        $hasMoved = $row->is_project_unread || ($row->linear_project_seen_at !== null && $row->linear_project_id !== $linear?->id);
        $root = $row->threadOrFail();

        if ($hasMoved && $root->isOpen() && $this->isNewest($row)) {
            $this->moveThread($root, $row, $linear, $row->is_project_unread ? $row->linkedBy : $this->personOf($found['movedByEmail']));
        }

        $this->remember($row, $linear);
    }

    /**
     * Compares every ticket of the open threads, and every linked project, with Linear.
     *
     * @throws RuntimeException when Linear does not answer
     */
    public function catchUp(): void
    {
        $rows = ThreadLinearIssue::query()->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->where('status', ThreadStatus::Open)->select('id'))->orderBy('id')->get();

        foreach ($rows->chunk(100) as $chunk) {
            $projects = $this->client->projectsOfIssuesOrFail(array_values($chunk->pluck('linear_issue_id')->unique()->all()));

            foreach ($chunk as $row) {
                if (! array_key_exists($row->linear_issue_id, $projects)) {
                    continue;
                }

                $linear = $projects[$row->linear_issue_id];
                $isFirstLook = $row->linear_project_seen_at === null && ! $row->is_project_unread;

                if (! $isFirstLook && ($row->is_project_unread || $row->linear_project_id !== $linear?->id)) {
                    $this->look($row);
                } elseif ($isFirstLook || $row->linear_project_name !== $linear?->name || $row->is_linear_project_offered !== ($linear?->isUsable() === true)) {
                    $this->remember($row, $linear);
                }
            }
        }

        foreach (Project::query()->whereNotNull('linear_project_id')->get()->chunk(100) as $chunk) {
            $linked = $chunk->keyBy('linear_project_id');

            foreach ($this->client->projectsOrFail(array_values($chunk->map(fn (Project $project): string => (string) $project->linear_project_id)->all())) as $linear) {
                $project = $linked->get($linear->id);

                if ($project !== null) {
                    $this->lifecycle->followLinear($project, $linear);
                }
            }
        }
    }

    private function moveThread(Thread $root, ThreadLinearIssue $row, ?LinearProjectSnapshot $linear, ?User $mover): void
    {
        // The question to the owner was about a place where the ticket is no longer.
        ProjectMove::query()->where('thread_id', $root->id)->where('state', ProjectMoveState::Asking)->update(['state' => ProjectMoveState::Overtaken]);

        $target = $linear === null ? null : Project::query()->where('linear_project_id', $linear->id)->first();

        // A project that is over, or that not everyone in Linear can see, never becomes a project of Yak by itself.
        if ($target !== null || $linear?->isUsable() === true) {
            $this->moves->follow($root, $target, $target === null ? $linear : null, $mover, $row->identifier, $row->is_project_unread);

            return;
        }

        // The ticket has left for a place that Yak does not follow, so its thread leaves too. One that a person put in another project stays there.
        if (! $row->is_project_unread && $row->linear_project_id !== null && $root->currentProject()?->linear_project_id === $row->linear_project_id) {
            $this->moves->follow($root, null, null, $mover, $row->identifier);
        }
    }

    private function remember(ThreadLinearIssue $row, ?LinearProjectSnapshot $linear): void
    {
        // A project of a private team keeps its name to itself.
        $row->update([
            'linear_project_id' => $linear?->id,
            'linear_project_name' => $linear?->isPublic === true ? $linear->name : null,
            'is_linear_project_offered' => $linear?->isUsable() === true,
            'linear_project_seen_at' => now(),
            'is_project_unread' => false,
        ]);

        if ($row->wasChanged(['linear_project_id', 'linear_project_name', 'is_linear_project_offered'])) {
            rescue(fn () => ThreadPageRevision::bump($row->thread_id));
        }
    }

    private function isNewest(ThreadLinearIssue $row): bool
    {
        return ! ThreadLinearIssue::query()->where('thread_id', $row->thread_id)->where('id', '>', $row->id)->exists();
    }

    private function personOf(?string $email): ?User
    {
        return $email === null ? null : User::query()->whereRaw('lower(linear_email) = ?', [mb_strtolower($email)])->first() ?? User::findByEmail($email);
    }
}
