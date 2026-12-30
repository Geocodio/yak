<?php

use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Jobs\Threads\SyncLinearIssuesJob;
use App\Models\LinearOauthConnection;
use App\Models\User;
use App\Models\YakTask;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->actingAs(User::factory()->create(['name' => 'Other Person']));
    Process::fake(['*' => Process::result()]);
});

it('cancels a running task, names who did it and leaves Linear to a queued job', function () {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    $task = YakTask::factory()->create(['status' => TaskStatus::Running, 'source' => 'linear', 'external_id' => 'LIN-9', 'linear_agent_session_id' => 'session-cancel']);
    linkLinearIssue($task);

    $this->post(route('threads.cancel', $task->thread))->assertRedirect(TaskPageUrl::forOrLog($task));

    expect($task->fresh()->status)->toBe(TaskStatus::Cancelled);
    Process::assertRan(fn ($process) => str_contains($process->command, 'incus delete'));
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Cancelled
        && $job->actingUser?->is(auth()->user()) === true
        && str_contains($job->message, 'Other Person'));
    Queue::assertPushed(SyncLinearIssuesJob::class, fn (SyncLinearIssuesJob $job): bool => $job->event === 'cancelled' && $job->subjectId === $task->id);
    Http::assertNothingSent();
});

it('moves a Linear issue to the cancelled state once', function () {
    Http::fake(['api.linear.app/*' => Http::response(['data' => ['success' => true]])]);
    LinearOauthConnection::factory()->create();
    config()->set('yak.channels.linear.webhook_secret', 'linear-secret');
    config()->set('yak.channels.linear.cancelled_state_id', 'cancelled-state');
    $task = YakTask::factory()->create(['status' => TaskStatus::Running, 'source' => 'linear', 'external_id' => 'LIN-9', 'linear_agent_session_id' => 'session-cancel']);
    linkLinearIssue($task);

    $this->post(route('threads.cancel', $task->thread));

    expect(Http::recorded(fn ($request): bool => str_contains($request['query'] ?? '', 'issueUpdate')))->toHaveCount(1);
});

it('leaves a finished task as it is', function () {
    Queue::fake();
    $task = YakTask::factory()->create(['status' => TaskStatus::Success]);

    $this->post(route('threads.cancel', $task->thread));

    expect($task->fresh()->status)->toBe(TaskStatus::Success);
    Queue::assertNotPushed(SendNotificationJob::class);
});
