<?php

use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Exceptions\ClaudeAuthException;
use App\Jobs\SendNotificationJob;
use App\Jobs\SetupYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAgentRunner;
use Tests\Support\FakeSandboxManager;

it('fails a repository setup and tells the source when Claude is signed out', function () {
    Queue::fake();
    Process::fake();
    $this->app->instance(IncusSandboxManager::class, new FakeSandboxManager);
    Repository::factory()->create(['slug' => 'setup-repo']);
    $task = YakTask::factory()->pending()->create(['repo' => 'setup-repo', 'source' => 'slack']);

    (new SetupYakJob($task))->handle((new FakeAgentRunner)->queueException(
        new ClaudeAuthException('Claude CLI authentication error: Not authenticated.')
    ));

    expect($task->refresh()->status)->toBe(TaskStatus::Failed)
        ->and($task->error_log)->toContain('Claude CLI authentication error');
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error);
});
