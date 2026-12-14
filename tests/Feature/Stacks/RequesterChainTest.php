<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryRole;
use App\Enums\ThreadKind;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * A parent thread owned by one person whose running turn serves another.
 *
 * @return array{0: Thread, 1: YakTask, 2: User, 3: User, 4: TaskRun}
 */
function parentRunningFor(): array
{
    $owner = User::factory()->create(['name' => 'Jane Cooper']);
    $asker = User::factory()->create(['name' => 'Priya Shah']);
    [$parent, $task] = threadWithTask();
    $parent->update(['owner_user_id' => $owner->id, 'repo' => 'acme/app', 'branch' => 'yak/parent']);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => 'acme/app', 'role' => RepositoryRole::Primary]);
    $run = TaskRun::factory()->create(['thread_id' => $parent->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running, 'driver_user_id' => $asker->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Please do it', 'author_user_id' => $asker->id, 'author_name' => $asker->name, 'source' => 'thread']);

    return [$parent, $task, $owner, $asker, $run];
}

it('spawn_thread records the person of the running turn, not the owner', function () {
    Queue::fake();
    [$parent, , $owner, $asker, $run] = parentRunningFor();

    $result = app(YakToolRouter::class)->handle($parent, new YakToolCall('call-1', 'spawn_thread', ['name' => 'helper', 'brief' => 'Do a part', 'kind' => 'general']));

    $child = Thread::query()->where('parent_thread_id', $parent->id)->sole();
    $task = YakTask::query()->where('thread_id', $child->id)->sole();
    expect($result->isError)->toBeFalse()
        ->and($task->started_by_user_id)->toBe($asker->id)
        ->and($child->spawned_by_task_run_id)->toBe($run->id)
        ->and($child->created_by_user_id)->toBe($owner->id)
        ->and(app(ActiveRequester::class)->for($child)?->id)->toBe($asker->id)
        ->and(app(ActiveRequester::class)->for($parent)?->id)->toBe($asker->id);
});

it('the pull request of a sub-thread says who asked', function () {
    $asker = User::factory()->create(['name' => 'Priya Shah', 'github_login' => null]);
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Implement]);
    Repository::factory()->create(['slug' => 'acme/private-repo']);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/private-repo', 'started_by_user_id' => $asker->id]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $child->id, 'started_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $asker->id, 'author_name' => 'Priya Shah', 'source' => 'thread']);

    expect(DescriptionSections::header($task))->toContain('Requested by **Priya Shah**.');
});

it('a sub-thread spawned by a turn without a person has no person, not the owner', function () {
    Queue::fake();
    [$parent, , $owner, , $run] = parentRunningFor();
    // The person who started the thread stays the driver of a turn that Sam Lee asked for in Slack.
    $run->update(['driver_user_id' => $owner->id]);
    ThreadTurnMessage::query()->where('task_run_id', $run->id)->update(['author_user_id' => null, 'author_name' => 'Sam Lee', 'source' => 'slack']);

    app(YakToolRouter::class)->handle($parent, new YakToolCall('call-1', 'spawn_thread', ['name' => 'helper', 'brief' => 'Do a part', 'kind' => 'general']));

    $child = Thread::query()->where('parent_thread_id', $parent->id)->sole();
    expect(YakTask::query()->where('thread_id', $child->id)->sole()->started_by_user_id)->toBeNull()
        ->and(app(ActiveRequester::class)->for($child))->toBeNull()
        ->and($child->created_by_user_id)->toBe($owner->id);
});
