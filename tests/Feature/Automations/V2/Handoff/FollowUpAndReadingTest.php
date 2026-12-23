<?php

use App\Enums\AutomationEffectKind;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Jobs\Automations\ProceedAutomationRunJob;
use App\Models\Automation;
use App\Models\AutomationFollowUp;
use App\Models\AutomationReading;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\Tools\RecordReadingHandler;
use App\Services\Automations\Tools\ScheduleFollowUpHandler;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->person->id, 'repository' => 'acme/app', 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id]);
    $this->run = app(AutomationRunner::class)->start($this->automation, AutomationRunReason::Time);
    $this->thread = Thread::query()->findOrFail($this->run->thread_id);
});

it('schedules a one-off follow-up and records the effect', function () {
    $result = app(ScheduleFollowUpHandler::class)->handle($this->thread, ['in_days' => 3, 'why' => 'Check the deploy again']);

    $followUp = AutomationFollowUp::query()->sole();
    expect($result->isError)->toBeFalse()
        ->and($followUp->due_at->isSameDay(now()->addDays(3)))->toBeTrue()
        ->and($followUp->automation_run_id)->toBe($this->run->id)
        ->and($this->run->effects()->where('kind', AutomationEffectKind::FollowUpScheduled)->count())->toBe(1);
});

it('refuses a follow-up once the run has ended, so nobody plans a run in its name afterwards', function () {
    $this->run->forceFill(['state' => 'result'])->save();

    $result = app(ScheduleFollowUpHandler::class)->handle($this->thread, ['in_days' => 3, 'why' => 'My own text']);

    expect($result->isError)->toBeTrue()->and(AutomationFollowUp::query()->count())->toBe(0);
});

it('refuses a follow-up with bad input, on the same day twice, and past the runs a day', function () {
    $handler = app(ScheduleFollowUpHandler::class);

    expect($handler->handle($this->thread, ['in_days' => 90, 'why' => 'x'])->isError)->toBeTrue()
        ->and($handler->handle($this->thread, ['in_days' => 2, 'why' => ''])->isError)->toBeTrue()
        ->and($handler->handle($this->thread, ['in_days' => 2, 'why' => 'a'])->isError)->toBeFalse()
        ->and($handler->handle($this->thread, ['in_days' => 2, 'why' => 'b'])->content)->toContain('already planned');

    $this->automation->update(['daily_limit' => 1]);

    expect($handler->handle($this->thread, ['in_days' => 5, 'why' => 'c'])->content)->toContain('1 follow-ups wait');
});

it('starts a run for each follow-up that is due, once', function () {
    $this->run->forceFill(['state' => 'result'])->save();
    $due = AutomationFollowUp::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app', 'why' => 'Look again', 'due_at' => now()->subMinute()]);
    $later = AutomationFollowUp::factory()->create(['automation_id' => $this->automation->id, 'due_at' => now()->addDay()]);

    $this->artisan('automations:start-follow-ups')->assertSuccessful();
    $this->artisan('automations:start-follow-ups')->assertSuccessful();

    $run = $this->automation->runs()->where('id', '!=', $this->run->id)->sole();
    expect($due->fresh()->started_at)->not->toBeNull()
        ->and($later->fresh()->started_at)->toBeNull()
        ->and($run->repository)->toBe('acme/app')
        ->and($run->payload)->toContain('Look again');
});

it('records a reading with its effect', function () {
    $result = app(RecordReadingHandler::class)->handle($this->thread, ['name' => 'open issues', 'value' => 12, 'unit' => 'issues']);

    $reading = AutomationReading::query()->sole();
    expect($result->isError)->toBeFalse()
        ->and($reading->name)->toBe('open issues')
        ->and($reading->value)->toBe(12.0)
        ->and($reading->unit)->toBe('issues')
        ->and($reading->automation_run_id)->toBe($this->run->id)
        ->and($this->run->effects()->where('kind', AutomationEffectKind::ReadingRecorded)->count())->toBe(1);
});

it('refuses a reading without a number and past 20 a run', function () {
    $handler = app(RecordReadingHandler::class);

    expect($handler->handle($this->thread, ['name' => 'x', 'value' => 'lots'])->isError)->toBeTrue()
        ->and($handler->handle($this->thread, ['name' => '', 'value' => 1])->isError)->toBeTrue();

    foreach (range(1, 20) as $number) {
        $handler->handle($this->thread, ['name' => 'n', 'value' => $number]);
    }

    expect($handler->handle($this->thread, ['name' => 'n', 'value' => 21])->isError)->toBeTrue()->and(AutomationReading::query()->count())->toBe(20);
});

it('keeps a due follow-up waiting while its run could not start, and starts it once it can', function () {
    $due = AutomationFollowUp::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app', 'why' => 'Look again', 'due_at' => now()->subMinute()]);

    // The first run is still working, so the follow-up's run would be skipped.
    $this->artisan('automations:start-follow-ups')->assertSuccessful();

    expect($due->fresh()->started_at)->toBeNull()
        ->and($this->automation->runs()->count())->toBe(1);

    $this->run->forceFill(['state' => 'result'])->save();
    $this->artisan('automations:start-follow-ups')->assertSuccessful();

    expect($due->fresh()->started_at)->not->toBeNull()
        ->and($this->automation->runs()->where('payload', 'like', '%Look again%')->count())->toBe(1);
});

it('queues the code steps of a follow-up run, so the scheduler never waits on them, and starts it once', function () {
    $this->run->forceFill(['state' => 'result'])->save();
    $this->automation->forceFill(['steps' => [['step' => 'ci_timing']]])->save();
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldNotReceive('run');
    app()->instance(AutomationStepGate::class, $gate);
    $due = AutomationFollowUp::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app', 'why' => 'Look again', 'due_at' => now()->subMinute()]);

    $this->artisan('automations:start-follow-ups')->assertSuccessful();
    $this->artisan('automations:start-follow-ups')->assertSuccessful();

    expect($due->fresh()->started_at)->not->toBeNull()
        ->and($this->automation->runs()->where('state', AutomationRunState::Waiting)->count())->toBe(1);
    Queue::assertPushed(ProceedAutomationRunJob::class, 1);
});

it('keeps a follow-up waiting when its run throws before it is recorded', function () {
    $this->run->forceFill(['state' => 'result'])->save();
    $due = AutomationFollowUp::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app', 'why' => 'Look again', 'due_at' => now()->subMinute()]);
    $runner = Mockery::mock(AutomationRunner::class)->makePartial();
    $runner->shouldReceive('waitsForGitHub')->andReturnFalse();
    $runner->shouldReceive('startFor')->andThrow(new RuntimeException('Database went away'));
    app()->instance(AutomationRunner::class, $runner);

    $this->artisan('automations:start-follow-ups')->assertSuccessful();

    expect($due->fresh()->started_at)->toBeNull();
});
