<?php

use App\Enums\AutomationRunState;
use App\Jobs\Automations\ProceedAutomationRunJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => User::factory()->create()->id,
        'repository' => 'acme/app',
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'schedule' => ['every' => 'hour', 'at' => '00:00'],
    ]);
    $this->command = fn () => $this->artisan('yak:run-automations')->assertSuccessful()->run();
});

it('saves the next time before the run starts, and runs a missed time once', function () {
    $this->automation->update(['next_run_at' => now()->subDays(3)]);
    $runsAtFirstSave = null;
    Automation::saved(function (Automation $automation) use (&$runsAtFirstSave): void {
        $runsAtFirstSave ??= $automation->runs()->count();
    });

    ($this->command)();
    ($this->command)();

    expect($runsAtFirstSave)->toBe(0)
        ->and($this->automation->runs()->sole()->state)->toBe(AutomationRunState::Running)
        ->and($this->automation->refresh()->next_run_at->isFuture())->toBeTrue();
});

it('starts what is due and tidies what never finished', function () {
    accessAreaScenarios([
        'leaves an automation that is off or not due alone' => function (): void {
            $this->automation->update(['next_run_at' => now()->addSecond()]);
            $off = Automation::factory()->time()->create(['next_run_at' => now()->subHour(), 'is_active' => false]);

            ($this->command)();

            expect($this->automation->runs()->count())->toBe(0)->and($off->runs()->count())->toBe(0);
        },
        'queues the code steps of a scheduled run, so the scheduler never waits on GitHub' => function (): void {
            $this->automation->update(['next_run_at' => now(), 'steps' => [['step' => 'flaky_tests', 'settings' => []]]]);

            ($this->command)();

            Queue::assertPushed(ProceedAutomationRunJob::class, 1);
            expect($this->automation->runs()->sole()->state)->toBe(AutomationRunState::Waiting);
        },
        ...accessAreaRows('fails a run whose steps never finished and leaves the others alone', [
            'its job started 76 minutes ago' => [fn () => ['started_at' => now()->subHours(3)], 76, AutomationRunState::Failed],
            'its job started 74 minutes ago' => [fn () => ['started_at' => now()->subHours(3)], 74, AutomationRunState::Waiting],
            'its job waits in the queue' => [fn () => ['started_at' => now()->subHours(24)], null, AutomationRunState::Waiting],
            'no job took it for more than a day' => [fn () => ['started_at' => now()->subHours(25)], null, AutomationRunState::Failed],
            'it has a thread' => [fn () => ['started_at' => now()->subHours(30), 'thread_id' => Thread::factory()->create()->id], null, AutomationRunState::Waiting],
        ], function (Closure $attributes, ?int $jobStartedMinutesAgo, AutomationRunState $state): void {
            $attributes = $attributes();
            $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Waiting, 'thread_id' => null, ...$attributes]);
            $jobStartedMinutesAgo === null || Cache::put("automation-run:{$run->id}:steps-started", now()->subMinutes($jobStartedMinutesAgo)->getTimestamp());

            ($this->command)();

            expect($run->refresh()->state)->toBe($state)
                ->and($run->headline)->toBe($state === AutomationRunState::Failed ? 'The steps before the agent did not finish.' : null);
        }),
        'deletes quiet runs without a thread after 30 days, and nothing else' => function (): void {
            $run = fn (array $attributes) => AutomationRun::factory()->quiet()->create(['automation_id' => $this->automation->id, ...$attributes])->id;
            $run(['created_at' => now()->subDays(30)->subMinute()]);
            $kept = [
                $run(['created_at' => now()->subDays(30)->addMinute()]),
                $run(['created_at' => now()->subDays(40), 'thread_id' => Thread::factory()->create()->id]),
                $run(['created_at' => now()->subDays(40), 'state' => AutomationRunState::Failed]),
            ];

            ($this->command)();

            expect(AutomationRun::query()->orderBy('id')->pluck('id')->all())->toBe($kept);
        },
    ], [$this->automation]);
});
