<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->shared = ClaudeAccount::factory()->system()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'repository' => 'acme/app',
        'claude_account_id' => $this->shared->id,
        'name' => 'Weekly report',
    ]);
});

it('a run starts a thread on the chosen account for the person who turned it on', function () {
    $run = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);
    $thread = Thread::query()->findOrFail($run->thread_id);

    expect($run->state)->toBe(AutomationRunState::Running)
        ->and($thread->source)->toBe(ThreadSource::Automation)
        ->and($thread->owner_user_id)->toBe($this->person->id)
        ->and($thread->created_by_user_id)->toBe($this->person->id)
        ->and($thread->claude_account_id)->toBe($this->shared->id)
        ->and($thread->title)->toBe('Weekly report')
        ->and($thread->automation_run_id)->toBe($run->id)
        ->and($thread->visibility)->toBe(ThreadVisibility::Team)
        ->and($thread->tasks()->first()->description)->toContain('Look at the weekly report');
});

it('a private automation makes a private thread on the account of its person', function () {
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
    $this->automation->update(['is_private' => true, 'claude_account_id' => $personal->id]);

    $run = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);

    expect(Thread::query()->withoutGlobalScopes()->findOrFail($run->thread_id))->visibility->toBe(ThreadVisibility::Private)->claude_account_id->toBe($personal->id);
});

it('a run does not start while the last one works', function () {
    $first = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);
    $second = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);

    expect($first->state)->toBe(AutomationRunState::Running)
        ->and($second->state)->toBe(AutomationRunState::Skipped)
        ->and($second->headline)->toBe('The last run is still working.')
        ->and(Thread::query()->where('source', ThreadSource::Automation->value)->count())->toBe(1);
});

it('the day limit holds', function () {
    $this->automation->update(['daily_limit' => 2]);
    AutomationRun::factory()->count(2)->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Quiet, 'thread_id' => Thread::factory()->create()->id]);

    $run = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);

    expect($run->state)->toBe(AutomationRunState::Skipped)->and($run->headline)->toContain('limit of 2 runs a day');
});

it('the same problem continues in the open thread', function () {
    $first = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);
    $first->update(['state' => AutomationRunState::Result, 'headline' => 'Invites fell', 'finished_at' => now()]);

    $second = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);

    expect($second->thread_id)->toBe($first->thread_id)
        ->and($second->state)->toBe(AutomationRunState::Running)
        ->and(Thread::query()->where('source', ThreadSource::Automation->value)->count())->toBe(1);
});

it('the same problem gets its own thread when the automation acts for somebody else, or is for other people now', function (Closure $change) {
    $first = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);
    $first->update(['state' => AutomationRunState::Result, 'finished_at' => now()]);

    $change($this->automation->refresh());
    $second = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Time);

    $thread = Thread::query()->withoutGlobalScopes()->findOrFail($second->thread_id);
    expect($second->state)->toBe(AutomationRunState::Running)->and($thread->id)->not->toBe($first->thread_id)
        ->and($thread->owner_user_id)->toBe($this->automation->created_by_user_id)
        ->and($thread->isPrivate())->toBe($this->automation->is_private);
})->with([
    'it changes hands' => [fn (Automation $automation) => $automation->forceFill(['created_by_user_id' => User::factory()->create(['name' => 'Priya Shah'])->id])->save()],
    'it becomes private' => [fn (Automation $automation) => $automation->update(['is_private' => true])],
    'it was private before' => [function (Automation $automation) {
        Thread::query()->withoutGlobalScopes()->whereNotNull('automation_run_id')->update(['visibility' => ThreadVisibility::Private]);
    }],
]);

it('a problem continues in a closed thread only as a new thread', function () {
    $first = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);
    $first->update(['state' => AutomationRunState::Result, 'finished_at' => now()]);
    Thread::query()->findOrFail($first->thread_id)->update(['status' => 'closed']);

    $second = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);

    expect($second->thread_id)->not->toBe($first->thread_id);
});

it('two commands at the same time start one run', function () {
    $this->automation->update(['next_run_at' => now()->subMinute()]);

    $this->artisan('yak:run-automations')->assertSuccessful();
    $this->artisan('yak:run-automations')->assertSuccessful();

    expect($this->automation->runs()->count())->toBe(1)
        ->and($this->automation->refresh()->next_run_at->isFuture())->toBeTrue();
});

it('fails a run whose steps never finished, so it no longer blocks the next run, and leaves the others alone', function () {
    $run = fn (array $attributes) => AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'acts_for_user_id' => $this->person->id, ...$attributes]);
    $jobStarted = fn (AutomationRun $run, int $minutesAgo) => Cache::put("automation-run:{$run->id}:steps-started", now()->subMinutes($minutesAgo)->getTimestamp());
    $lost = $run(['state' => AutomationRunState::Waiting, 'thread_id' => null, 'started_at' => now()->subHours(3)]);
    $jobStarted($lost, 76);
    $stepping = $run(['state' => AutomationRunState::Waiting, 'thread_id' => null, 'started_at' => now()->subHours(3)]);
    $jobStarted($stepping, 70);
    $inQueue = $run(['state' => AutomationRunState::Waiting, 'thread_id' => null, 'started_at' => now()->subHours(3)]);
    $neverTaken = $run(['state' => AutomationRunState::Waiting, 'thread_id' => null, 'started_at' => now()->subHours(25)]);
    $queued = $run(['state' => AutomationRunState::Waiting, 'thread_id' => Thread::factory()->create()->id, 'started_at' => now()->subHours(2)]);

    $this->artisan('yak:run-automations')->assertSuccessful();

    expect($lost->refresh()->state)->toBe(AutomationRunState::Failed)
        ->and($lost->headline)->toBe('The steps before the agent did not finish.')
        ->and($stepping->refresh()->state)->toBe(AutomationRunState::Waiting)
        ->and($inQueue->refresh()->state)->toBe(AutomationRunState::Waiting)
        ->and($neverTaken->refresh()->state)->toBe(AutomationRunState::Failed)
        ->and($queued->refresh()->state)->toBe(AutomationRunState::Waiting);
});

it('pauses the automation when the person who turned it on is gone', function () {
    $this->automation->update(['created_by_user_id' => null]);

    $run = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);

    expect($run->state)->toBe(AutomationRunState::Skipped)
        ->and($this->automation->refresh()->is_active)->toBeFalse()
        ->and($this->automation->paused_reason)->toBe('The person who turned it on is no longer here.');
});
