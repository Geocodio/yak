<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Http\Resources\ThreadComposerData;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\RunawayGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

it('closes a thread when its pull request merges, not when it is closed unmerged', function (): void {
    // The text about related pull requests goes to GitHub, and has its own tests.
    Queue::fake([RefreshSiblingBlocksJob::class]);
    $threads = [];
    foreach (['merged' => 7, 'unmerged' => 8] as $case => $number) {
        $threads[$case] = Thread::factory()->create();
        YakTask::factory()->create(['thread_id' => $threads[$case]->id, 'status' => TaskStatus::Success, 'pr_url' => "https://github.com/acme/web/pull/{$number}", 'pr_number' => $number]);
        app(RecordPullRequestOutcome::class)->record("https://github.com/acme/web/pull/{$number}", merged: $case === 'merged');
    }

    expect($threads['merged']->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($threads['merged']->close_reason)->toBe('pr_merged')
        ->and($threads['unmerged']->refresh()->status)->toBe(ThreadStatus::Open);

    $root = Thread::factory()->create();
    [$merged, $closed] = collect([1, 2])->map(fn (int $number): ThreadRepository => ThreadRepository::factory()->withPullRequest($number)->create([
        'thread_id' => Thread::factory()->child($root)->create()->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary,
    ]))->all();

    app(RecordPullRequestOutcome::class)->record($merged->pull_request_url, merged: true);
    expect($root->refresh()->status)->toBe(ThreadStatus::Open);

    app(RecordPullRequestOutcome::class)->record($closed->pull_request_url, merged: false);
    expect($root->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($root->close_reason)->toBe('pr_merged');
});

it('never closes a thread because time passed', function (): void {
    $research = Thread::factory()->create(['last_activity_at' => now()]);
    YakTask::factory()->create(['thread_id' => $research->id, 'mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'pr_url' => null, 'branch_name' => null, 'completed_at' => now()]);
    $child = Thread::factory()->child($research)->create();

    $this->travel(60)->days();
    $commands = collect(app(Schedule::class)->events())
        ->map(fn (Event $event): string => (string) preg_replace('/^.*artisan\S*\s+/', '', (string) $event->command))
        ->filter(fn (string $command): bool => preg_match('/^yak:\S*(thread|close|reconcile|reap|recover)/', $command) === 1);

    expect($commands)->not->toBeEmpty();
    $commands->each(fn (string $command) => $this->artisan($command));

    expect($research->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($child->refresh()->status)->toBe(ThreadStatus::Open);
});

it('adds steps to a running turn that has a step limit, for people who can see the thread', function (): void {
    config(['yak.max_turns' => 300]);
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'sentry']);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'driver_user_id' => null, 'source' => 'sentry', 'assistant_turns' => 262]);
    $composer = fn (): ?array => ThreadComposerData::for($thread->fresh(), $owner)['turn'];
    $url = route('threads.step-limit.store', $thread);

    expect($composer())->toMatchArray(['steps' => 262, 'limit' => 300, 'canAddSteps' => true, 'stepsToAdd' => 300, 'isRunning' => true]);

    $this->actingAs(User::factory()->create())->post($url)->assertNotFound();
    expect($run->refresh()->extra_turns)->toBe(0);

    $this->actingAs($owner)->post($url)->assertRedirect();
    expect($run->refresh()->extra_turns)->toBe(300)
        ->and(RunawayGuard::turnLimit($run))->toBe(600)
        ->and((new RunawayGuard)->check($run, CarbonImmutable::now(), 599))->toBeNull();

    // A turn that a person started has no step limit.
    $run->update(['driver_user_id' => $owner->id]);
    $this->post($url)->assertSessionHas('error');
    expect($composer())->toMatchArray(['steps' => 262, 'limit' => null, 'canAddSteps' => false, 'stepsToAdd' => 300, 'isRunning' => true]);

    session()->forget('error');
    $run->update(['driver_user_id' => null, 'turn_state' => TurnState::Completed]);
    $this->post($url)->assertSessionHas('error');
    expect($run->refresh()->extra_turns)->toBe(300)
        ->and($composer())->toBeNull();
});

it('sends the end of the oldest turn whose changes are not saved and forgets a mark that no job will clear', function (): void {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id]);
    $turn = ['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id, 'thread_id' => $thread->id];
    $savingSince = fn (): ?string => ThreadComposerData::for($thread->fresh(), $owner)['savingSince'];

    TaskRun::factory()->create($turn);
    TaskRun::factory()->create([...$turn, 'saving_since' => now()->subHours(6)]);
    expect($savingSince())->toBeNull();

    TaskRun::factory()->create([...$turn, 'saving_since' => now()->subMinutes(29)]);
    TaskRun::factory()->create([...$turn, 'saving_since' => now()->subMinute()]);
    expect($savingSince())->toBe(now()->subMinutes(29)->toIso8601String());
});
