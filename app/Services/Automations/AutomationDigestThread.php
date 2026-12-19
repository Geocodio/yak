<?php

namespace App\Services\Automations;

use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskRunOutcome;
use App\Enums\TaskStatus;
use App\Enums\ThreadKind;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Holds one day's digest as a private Yak thread of one person. The text is rendered by the server and written as one
 * finished answer: no agent turn runs, no sandbox starts and no Claude call is made, so what automations wrote never
 * reaches an agent as instructions. A reply the person chooses to write starts a normal turn, like in any thread.
 */
class AutomationDigestThread
{
    public function __construct(private readonly ThreadEventPublisher $events) {}

    public function create(User $person, string $markdown): Thread
    {
        $title = 'Your automations, ' . now()->format('M j');

        return DB::transaction(function () use ($person, $markdown, $title): Thread {
            $thread = Thread::query()->create([
                'name' => Str::slug($title) . '-' . Str::lower(Str::random(6)),
                'title' => $title,
                'repo' => Repository::workspace()->slug,
                'kind' => ThreadKind::General,
                'source' => ThreadSource::Dashboard,
                'visibility' => ThreadVisibility::Private,
                'owner_user_id' => $person->id,
                'created_by_user_id' => $person->id,
            ]);

            // The workspace holds no repository, so the thread never asks which repository it is for.
            $thread->repositories()->create(['repo' => $thread->repo, 'role' => RepositoryRole::Primary, 'sandbox_path' => (string) config('yak.sandbox.workspace_path', '/workspace')]);

            $task = YakTask::query()->create([
                'source' => 'automation_digest',
                'repo' => $thread->repo,
                'external_id' => 'DIGEST-' . Str::upper(Str::random(8)),
                'description' => $title,
                'mode' => TaskMode::Research,
                'status' => TaskStatus::Success,
                'thread_id' => $thread->id,
                'started_by_user_id' => $person->id,
            ]);

            TaskRun::query()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'kind' => TaskRunKind::Initial, 'attempt_number' => 1, 'outcome' => TaskRunOutcome::Success, 'turn_state' => TurnState::Completed, 'started_at' => now(), 'finished_at' => now()]);

            $this->events->append($thread->id, 'entry', ['role' => 'assistant', 'messageId' => 'digest', 'blocks' => [['type' => 'text', 'text' => $markdown]]]);

            return $thread;
        });
    }
}
