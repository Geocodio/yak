<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

it('closes the thread when its PR merges', function () {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/7', 'pr_number' => 7]);

    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/web/pull/7', merged: true);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed)->and($thread->close_reason)->toBe('pr_merged');
});

it('keeps the thread open when its PR is closed unmerged', function () {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => TaskStatus::Success, 'pr_url' => 'https://github.com/acme/web/pull/8', 'pr_number' => 8]);

    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/web/pull/8', merged: false);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);
});

it('closes the family when one PR merged and the last one is closed unmerged in another sub-thread', function () {
    // The text about related pull requests goes to GitHub, and has its own tests.
    Queue::fake([RefreshSiblingBlocksJob::class]);
    $root = Thread::factory()->create();
    [$merged, $closed] = collect([1, 2])->map(fn (int $number): ThreadRepository => ThreadRepository::factory()->withPullRequest($number)->create([
        'thread_id' => Thread::factory()->child($root)->create()->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary,
    ]))->all();

    app(RecordPullRequestOutcome::class)->record($merged->pull_request_url, merged: true);
    expect($root->refresh()->status)->toBe(ThreadStatus::Open);

    app(RecordPullRequestOutcome::class)->record($closed->pull_request_url, merged: false);
    expect($root->refresh()->status)->toBe(ThreadStatus::Closed)->and($root->close_reason)->toBe('pr_merged');
});

it('never closes a thread because time passed', function () {
    $research = Thread::factory()->create(['last_activity_at' => now()]);
    YakTask::factory()->create(['thread_id' => $research->id, 'mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'pr_url' => null, 'branch_name' => null, 'completed_at' => now()]);
    $child = Thread::factory()->child($research)->create();

    $this->travel(60)->days();
    $commands = collect(app(Schedule::class)->events())
        ->map(fn (Event $event): string => (string) preg_replace('/^.*artisan\S*\s+/', '', (string) $event->command))
        ->filter(fn (string $command): bool => preg_match('/^yak:\S*(thread|close|reconcile|reap|recover)/', $command) === 1);

    expect($commands)->not->toBeEmpty();
    $commands->each(fn (string $command) => $this->artisan($command));

    expect($research->refresh()->status)->toBe(ThreadStatus::Open)->and($child->refresh()->status)->toBe(ThreadStatus::Open);
});
