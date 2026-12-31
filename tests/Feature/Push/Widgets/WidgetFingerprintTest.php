<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryPermission;
use App\Enums\TurnState;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\Widgets\WidgetFingerprint;

beforeEach(function () {
    $this->user = User::factory()->create(['name' => 'Test person']);
});

function runIn(Thread $thread, ?User $startedBy = null): TaskRun
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'started_by_user_id' => $startedBy?->id]);

    return TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
}

it('changes when a thread or sub-thread starts or stops running, not when its title changes', function () {
    $thread = Thread::factory()->create(['created_by_user_id' => $this->user->id, 'title' => 'Retry failed uploads']);
    $child = Thread::factory()->child($thread)->create(['created_by_user_id' => $this->user->id]);
    $idle = WidgetFingerprint::for($this->user);

    $thread->update(['title' => 'Tidy the README']);
    expect(WidgetFingerprint::for($this->user))->toBe($idle);

    $run = runIn($thread);
    expect(WidgetFingerprint::for($this->user))->not->toBe($idle);
    $run->update(['turn_state' => TurnState::Interrupted]);
    expect(WidgetFingerprint::for($this->user))->toBe($idle);

    runIn($child);
    expect(WidgetFingerprint::for($this->user))->not->toBe($idle);
});

it('changes when the needs-you count changes through a task', function () {
    $before = WidgetFingerprint::for($this->user);

    $task = YakTask::factory()->awaitingCoOwner()->create();
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'status' => CoOwnerRequestStatus::Pending, 'asked_user_ids' => [$this->user->id]]);

    expect(WidgetFingerprint::for($this->user))->not->toBe($before);
});

it('changes when another thread needs the person while the count stays the same', function () {
    $asking = needyTask($this->user, 'First question');
    $before = WidgetFingerprint::for($this->user);

    $asking->delete();
    needyTask($this->user, 'Second question');

    expect(WidgetFingerprint::for($this->user))->not->toBe($before);
});

it('does not change for a private thread the person cannot see, also one they once asked in', function () {
    $before = WidgetFingerprint::for($this->user);

    runIn(privateThreadOf(User::factory()->create()), startedBy: $this->user);

    expect(WidgetFingerprint::for($this->user))->toBe($before);
});

it('does not change for a thread in a repository the person cannot open', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/widgets']);
    letOpen($repository, RepositoryPermission::Read, User::factory()->create());
    $before = WidgetFingerprint::for($this->user);

    runIn(Thread::factory()->create(['created_by_user_id' => $this->user->id, 'owner_user_id' => $this->user->id]), startedBy: $this->user);
    expect(WidgetFingerprint::for($this->user))->toBe($before);

    letOpen($repository, RepositoryPermission::Read, $this->user);
    expect(WidgetFingerprint::for($this->user))->not->toBe($before);
});
