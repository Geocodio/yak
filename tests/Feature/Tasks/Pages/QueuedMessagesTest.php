<?php

use App\Enums\SteeringMode;
use App\Enums\TaskStatus;
use App\Models\PendingSteeringMessage;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadCommands;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../../Support/ThreadTurnHelpers.php';

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

/** @return array{YakTask, PendingSteeringMessage} */
function tasksG6Queued(string $source = 'dashboard', ?string $reviewer = null, array $task = []): array
{
    $running = YakTask::factory()->create(['status' => TaskStatus::Running, ...$task]);

    return [$running, PendingSteeringMessage::queueFor($running, 'also handle IPv6', $source, reviewerLogin: $reviewer)];
}

it('keeps a message queued when no turn can take it, and takes only queue or steer', function () {
    [$task, $message] = tasksG6Queued();
    $url = route('threads.queued-messages.update', [$task->thread, $message->id]);

    $this->patch($url, ['mode' => 'steer'])->assertRedirect(TaskPageUrl::forOrLog($task));
    expect($message->fresh()->mode)->toBe(SteeringMode::Queue);
    $this->patch($url, ['mode' => 'shout'])->assertSessionHasErrors('mode');
});

it('does not steer a GitHub review, so its reviewer is still asked to look again', function () {
    [$task, $message] = tasksG6Queued('github_review', 'alice');

    $this->patch(route('threads.queued-messages.update', [$task->thread, $message->id]), ['mode' => 'steer'])
        ->assertSessionHas('error', 'A GitHub review waits for the follow-up, so the reviewer is asked to look again.');

    expect($message->fresh()->mode)->toBe(SteeringMode::Queue);
});

it('hands a message to the running turn when switched to steer', function () {
    [$thread] = runningTurnFor();
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    [$task, $message] = tasksG6Queued(task: ['thread_id' => $thread->id]);
    $this->mock(ThreadCommands::class)->shouldReceive('steer')->once();

    $this->patch(route('threads.queued-messages.update', [$task->thread, $message->id]), ['mode' => 'steer'])
        ->assertRedirect(TaskPageUrl::forOrLog($task))
        ->assertSessionMissing('error');

    expect(ThreadTurnMessage::where('pending_steering_message_id', $message->id)->sole()->uuid)->not->toBeEmpty();
});

it('withdraws a message together with its files, from any run of the conversation', function () {
    Storage::fake('artifacts');
    $root = YakTask::factory()->create(['status' => TaskStatus::Success]);
    [, $message] = tasksG6Queued(task: ['parent_task_id' => $root->id]);
    $attachment = TaskAttachment::factory()->create(['yak_task_id' => null, 'pending_steering_message_id' => $message->id]);
    Storage::disk('artifacts')->put($attachment->disk_path, 'png');

    $this->delete(route('threads.queued-messages.destroy', [$root->thread, $message->id]))
        ->assertRedirect(TaskPageUrl::forOrLog($root));

    expect(PendingSteeringMessage::count())->toBe(0)->and(TaskAttachment::count())->toBe(0);
    Storage::disk('artifacts')->assertMissing($attachment->disk_path);
});

it('says Yak already has a message that is gone', function (bool $hasTask) {
    $thread = $hasTask ? YakTask::factory()->create()->thread : Thread::factory()->create();

    $this->delete(route('threads.queued-messages.destroy', [$thread, 999]))->assertSessionHas('error', 'Yak already has that message.');
    $this->patch(route('threads.queued-messages.update', [$thread, 999]), ['mode' => 'steer'])->assertSessionHas('error', 'Yak already has that message.');
})->with([true, false]);

it('refuses a person who may not drive the thread', function () {
    [$task, $message] = tasksG6Queued();
    $thread = $task->thread;
    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();

    $this->delete(route('threads.queued-messages.destroy', [$thread, $message->id]))->assertNotFound();

    expect(PendingSteeringMessage::count())->toBe(1);
});
