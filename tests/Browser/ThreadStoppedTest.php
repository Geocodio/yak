<?php

use App\Enums\StopKind;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

it('retries a stopped thread from the card', function () {
    // The retry runs in its own queued job, which then queues the agent.
    Queue::fake()->except(RunThreadTaskActionJob::class);
    $repository = Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
    $task = YakTask::factory()->failed()->create([
        'repo' => $repository->slug,
        'pr_url' => null,
        'source' => 'dashboard',
        'stop_kind' => StopKind::YakStopped,
        'stop_summary' => 'CI failed twice on the same test.',
    ]);
    $thread = Thread::query()->findOrFail($task->thread_id);
    $this->actingAs(User::factory()->create());

    visit("/threads/{$thread->public_id}")
        ->assertSeeIn('[data-testid="stop-summary"]', 'CI failed twice on the same test.')
        ->click('[data-testid="stop-retry"]')
        ->assertMissing('[data-testid="card-stop"]')
        ->assertNoJavaScriptErrors();

    expect(YakTask::query()->where('thread_id', $thread->id)->latest('id')->first()->status)->toBe(TaskStatus::Pending);
    Queue::assertPushed(RunYakJob::class);
});
