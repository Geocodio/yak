<?php

use App\Enums\AutomationEffectKind;
use App\Enums\AutomationRunState;
use App\Jobs\Automations\ProceedAutomationRunJob;
use App\Models\Automation;
use App\Models\AutomationFollowUp;
use App\Models\AutomationReading;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\Tools\RecordReadingHandler;
use App\Services\Automations\Tools\ScheduleFollowUpHandler;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->automation = Automation::factory()->active()->time()->create(['created_by_user_id' => User::factory()->create()->id, 'repository' => 'acme/app', 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id]);
    $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/app']);
    $this->thread = Thread::factory()->create(['repo' => 'acme/app', 'automation_run_id' => $this->run->id]);
    $this->run->update(['thread_id' => $this->thread->id]);
});

function handoffAreaFollowUp(array $attributes = []): AutomationFollowUp
{
    return AutomationFollowUp::factory()->create(['automation_id' => test()->automation->id, 'repository' => 'acme/app', 'why' => 'Look again', 'due_at' => now(), ...$attributes]);
}

function handoffAreaStartFollowUps(): void
{
    test()->artisan('automations:start-follow-ups')->assertSuccessful();
}

it('schedules a one-off follow-up and records the effect', function (): void {
    $result = app(ScheduleFollowUpHandler::class)->handle($this->thread, ['in_days' => 3, 'why' => str_repeat('w', 501)]);

    $followUp = AutomationFollowUp::query()->sole();
    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('A follow-up run is planned in 3 days. It counts toward the runs a day.')
        ->and($followUp->due_at->equalTo(now()->addDays(3)->startOfSecond()))->toBeTrue()
        ->and($followUp)->automation_run_id->toBe($this->run->id)->repository->toBe('acme/app')->why->toBe(str_repeat('w', 500))
        ->and($this->run->effects()->sole()->kind)->toBe(AutomationEffectKind::FollowUpScheduled);
});

it('takes a follow-up from 1 to 30 days with a note', function (): void {
    $cases = [
        '0 days' => [0, 'x', true], '1 day' => [1, 'x', false], '30 days' => [30, 'x', false], '31 days' => [31, 'x', true],
        'no number' => ['soon', 'x', true], 'blank note' => [2, '  ', true],
    ];

    foreach ($cases as $case => [$days, $why, $isError]) {
        expect(app(ScheduleFollowUpHandler::class)->handle($this->thread, ['in_days' => $days, 'why' => $why])->isError)->toBe($isError, $case);
    }

    expect(AutomationFollowUp::query()->count())->toBe(2);
});

it('refuses a follow-up on the same day twice and past the runs a day', function (): void {
    $handler = app(ScheduleFollowUpHandler::class);
    $handler->handle($this->thread, ['in_days' => 2, 'why' => 'a']);

    expect($handler->handle($this->thread, ['in_days' => 2, 'why' => 'b'])->content)->toContain('already planned');

    $this->automation->update(['daily_limit' => 1]);

    expect($handler->handle($this->thread, ['in_days' => 5, 'why' => 'c'])->content)->toContain('1 follow-ups wait')
        ->and(AutomationFollowUp::query()->count())->toBe(1);
});

it('refuses a follow-up once the run has ended', function (): void {
    $this->run->update(['state' => AutomationRunState::Result]);

    $result = app(ScheduleFollowUpHandler::class)->handle($this->thread->fresh(), ['in_days' => 3, 'why' => 'My own text']);

    expect($result->isError)->toBeTrue()->and(AutomationFollowUp::query()->count())->toBe(0);
});

it('starts a run for a due follow-up once, after the run that is working', function (): void {
    $due = handoffAreaFollowUp();
    $later = handoffAreaFollowUp(['due_at' => now()->addMinute()]);

    handoffAreaStartFollowUps();
    expect($due->fresh()->started_at)->toBeNull()->and($this->automation->runs()->count())->toBe(1);

    $this->run->update(['state' => AutomationRunState::Result]);
    handoffAreaStartFollowUps();
    handoffAreaStartFollowUps();

    $run = $this->automation->runs()->whereKeyNot($this->run->id)->sole();
    expect($due->fresh()->started_at)->not->toBeNull()
        ->and($later->fresh()->started_at)->toBeNull()
        ->and($run->repository)->toBe('acme/app')
        ->and($run->payload)->toContain('A follow-up that an earlier run asked for. Why: Look again');
});

it('queues the code steps of a follow-up run, so the scheduler never waits on them', function (): void {
    $this->run->update(['state' => AutomationRunState::Result]);
    $this->automation->update(['steps' => [['step' => 'ci_timing']]]);
    $this->mock(AutomationStepGate::class)->shouldNotReceive('run');
    handoffAreaFollowUp();

    handoffAreaStartFollowUps();

    expect($this->automation->runs()->where('state', AutomationRunState::Waiting)->count())->toBe(1);
    Queue::assertPushed(ProceedAutomationRunJob::class, 1);
});

it('keeps a follow-up waiting unless its run really happened', function (Closure $startFor, ?string $skipAfter, bool $waitsForGitHub, int $hoursOverdue, bool $isStarted): void {
    $due = handoffAreaFollowUp(['due_at' => now()->subHours($hoursOverdue)]);
    $runner = Mockery::mock(AutomationRunner::class)->makePartial();
    $runner->shouldReceive('skipReason')->andReturn(null, $skipAfter);
    $runner->shouldReceive('waitsForGitHub')->andReturn($waitsForGitHub);
    $runner->shouldReceive('startFor')->andReturnUsing($startFor);
    app()->instance(AutomationRunner::class, $runner);

    handoffAreaStartFollowUps();

    expect($due->fresh()->started_at !== null)->toBe($isStarted);
})->with([
    'the run throws' => [fn () => throw new RuntimeException('Database went away'), null, false, 0, false],
    'GitHub not read yet' => [fn () => [], null, true, 23, false],
    'GitHub not read for a day' => [fn () => [new AutomationRun], null, true, 25, true],
    'skipped because it could not start' => [fn () => [(new AutomationRun)->forceFill(['state' => AutomationRunState::Skipped])], 'busy', false, 0, false],
    'skipped by its steps' => [fn () => [(new AutomationRun)->forceFill(['state' => AutomationRunState::Skipped])], null, false, 0, true],
]);

it('records a reading with its effect', function (): void {
    $result = app(RecordReadingHandler::class)->handle($this->thread, ['name' => str_repeat('n', 101), 'value' => '12', 'unit' => str_repeat('u', 31)]);

    expect($result->isError)->toBeFalse()
        ->and($result->content)->toBe('Recorded ' . str_repeat('n', 100) . ' = 12 ' . str_repeat('u', 30) . '.')
        ->and(AutomationReading::query()->sole())->name->toBe(str_repeat('n', 100))->value->toBe(12.0)->unit->toBe(str_repeat('u', 30))
        ->automation_run_id->toBe($this->run->id)->repository->toBe('acme/app')
        ->and($this->run->effects()->sole()->kind)->toBe(AutomationEffectKind::ReadingRecorded);
});

it('refuses a reading without a name or a number, and more than 20 a run', function (): void {
    $handler = app(RecordReadingHandler::class);

    expect($handler->handle($this->thread, ['name' => 'x', 'value' => 'lots'])->isError)->toBeTrue()
        ->and($handler->handle($this->thread, ['name' => '', 'value' => 1])->isError)->toBeTrue();

    AutomationReading::factory()->count(19)->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id]);

    expect($handler->handle($this->thread, ['name' => 'n', 'value' => 20, 'unit' => ''])->isError)->toBeFalse()
        ->and(AutomationReading::query()->orderByDesc('id')->first()->unit)->toBeNull()
        ->and($handler->handle($this->thread, ['name' => 'n', 'value' => 21])->isError)->toBeTrue()
        ->and(AutomationReading::query()->count())->toBe(20);
});
