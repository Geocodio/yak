<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->actingAs(User::factory()->create());
});

it('moves a task to another repository and starts it there', function () {
    Repository::factory()->create(['slug' => 'web', 'is_active' => true]);
    Repository::factory()->create(['slug' => 'api', 'is_active' => true]);
    $task = YakTask::factory()->create([
        'mode' => TaskMode::Fix,
        'repo' => 'web',
        'pr_url' => null,
        'branch_name' => 'yak/web',
        'pr_body_update' => 'stale description',
        'review_replies' => ['abc' => 'stale reply'],
        'resume_after_setup_at' => now(),
        'dispatched_at' => now()->subDays(3),
        'queue_job_uuid' => 'stale-uuid',
    ]);

    $this->post(route('threads.move', $task->thread), ['repo' => 'api'])
        ->assertRedirect(TaskPageUrl::forOrLog($task->fresh()));

    Queue::assertPushed(RunYakJob::class, 1);
    expect($task->fresh())
        ->repo->toBe('api')
        ->status->toBe(TaskStatus::Pending)
        ->branch_name->toBeNull()
        ->pr_body_update->toBeNull()
        ->review_replies->toBeNull()
        ->resume_after_setup_at->toBeNull()
        ->and($task->fresh()->dispatched_at->timestamp)->toBe(now()->timestamp);
});

it('refuses a repository that is unknown or inactive and changes nothing', function (string $repository) {
    Repository::factory()->create(['slug' => 'old', 'is_active' => false]);
    $task = YakTask::factory()->create(['mode' => TaskMode::Fix, 'repo' => 'web', 'pr_url' => null]);

    $this->post(route('threads.move', $task->thread), ['repo' => $repository])
        ->assertRedirect(TaskPageUrl::forOrLog($task))
        ->assertSessionHas('error', 'Repository not found or inactive.');

    Queue::assertNothingPushed();
    expect($task->fresh()->repo)->toBe('web');
})->with(['does-not-exist', 'old']);
