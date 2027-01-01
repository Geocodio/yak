<?php

use App\Enums\RepositoryPermission;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Macs\MacAccess;

// Outside tests/Feature/Macs, where every new thread is given a known history.
test('a thread from the normal creation path is refused a Mac, because its history is not recorded', function () {
    askGitHubWhoOpensRepositories();
    $jane = User::factory()->withGitHub(101, 'jane')->create();
    letOpen(Repository::factory()->create(['slug' => 'acme/widgets', 'mac_builds_enabled' => true]), RepositoryPermission::Write, $jane);
    $task = YakTask::factory()->create(['repo' => 'acme/widgets', 'source' => 'dashboard', 'started_by_user_id' => $jane->id]);
    $thread = Thread::query()->findOrFail($task->fresh()->thread_id);
    $thread->forceFill(['created_by_user_id' => $jane->id])->save();
    $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $turn->id, 'author_user_id' => $jane->id, 'source' => 'thread']);

    expect(app(MacAccess::class)->refusal($thread->fresh()))
        ->toBe('Yak does not know the whole history of this thread, so it cannot use a Mac. Start a new thread for it.');
});
