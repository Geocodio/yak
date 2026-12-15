<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Threads\Repos\ThreadsAwaitingRepository;
use Illuminate\Support\Facades\Queue;

it('restarts a summon on a person\'s pull request as a follow-up on the pull request\'s branch', function () {
    Queue::fake();
    $repository = Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api']);
    $thread = Thread::factory()->create(['repo' => 'acme-api', 'blocked_reason' => ThreadBlockReason::WaitingForRepository]);
    $task = YakTask::factory()->create([
        'thread_id' => $thread->id,
        'repo' => 'acme-api',
        'mode' => TaskMode::Fix,
        'status' => TaskStatus::Pending,
        'branch_name' => 'feature/export',
        'pr_url' => 'https://github.com/acme/api/pull/9',
        'external_id' => 'https://github.com/acme/api/pull/9-summon',
        'targets_external_pr' => true,
    ]);

    app(ThreadsAwaitingRepository::class)->release($repository);

    Queue::assertPushed(RunFollowUpJob::class, fn (RunFollowUpJob $job): bool => $job->task->is($task));
    Queue::assertNotPushed(RunYakJob::class);
    expect($task->refresh()->branch_name)->toBe('feature/export');
});
