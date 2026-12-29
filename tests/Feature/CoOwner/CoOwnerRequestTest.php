<?php

use App\Channels\Linear\SessionPlanStage;
use App\Enums\CoOwnerRequestStatus;
use App\Http\Resources\TaskDetailData;
use App\Models\CoOwnerRequest;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Request;

it('reads back the request it holds as arrays, a status and times', function (): void {
    $user = User::factory()->create();
    $request = CoOwnerRequest::factory()->create(['asked_user_ids' => [$user->id]])->fresh();
    User::factory()->create();

    expect($request->matched_areas[0]['risk'])->toBe('high')
        ->and($request->changed_files)->toHaveCount(2)
        ->and($request->status)->toBe(CoOwnerRequestStatus::Pending)
        ->and($request->held_at)->toBeInstanceOf(DateTimeImmutable::class)
        ->and($request->askedUsers()->pluck('id')->all())->toBe([$user->id]);
});

it('opens the newest pending request of a task, not an answered one', function (): void {
    $task = YakTask::factory()->awaitingCoOwner()->create();
    $held = fn (CoOwnerRequestStatus $status): CoOwnerRequest => CoOwnerRequest::factory()->for($task, 'task')->create(['status' => $status]);
    $held(CoOwnerRequestStatus::Pending);
    $newest = $held(CoOwnerRequestStatus::Pending);
    $held(CoOwnerRequestStatus::Approved);

    expect($task->openCoOwnerRequest()?->id)->toBe($newest->id)
        ->and($task->coOwnerRequests)->toHaveCount(3);
});

it('judges the branch of the repository row, or else the branch of the task', function (): void {
    $task = YakTask::factory()->awaitingCoOwner()->create(['branch_name' => 'yak/task']);
    $row = ThreadRepository::factory()->create(['branch' => 'yak/row']);

    expect(CoOwnerRequest::factory()->for($task, 'task')->create()->judgedBranch())->toBe('yak/task')
        ->and(CoOwnerRequest::factory()->for($task, 'task')->create(['thread_repository_id' => $row->id])->judgedBranch())->toBe('yak/row');
});

it('shows a held task as waiting, without a way to cancel it', function (): void {
    $task = YakTask::factory()->awaitingCoOwner()->create();

    $props = TaskDetailData::build($task, Request::create('/'));

    expect($props['task']['status'])->toBe('awaiting_co_owner')
        ->and(json_encode($props))->toContain('"canCancel":false')
        ->and(SessionPlanStage::forTask($task))->toBe(SessionPlanStage::AwaitingCi);
    $this->actingAs(User::factory()->create())->get(route('tasks.show', $task))
        ->assertStatus(301)->assertRedirect(route('threads.show', $task->thread()->first()));
});
