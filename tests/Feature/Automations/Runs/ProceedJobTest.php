<?php

use App\DataTransferObjects\StepGateResult;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Jobs\Automations\ProceedAutomationRunJob;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationStepGate;
use App\Support\UntrustedFence;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/Helpers.php';

beforeEach(function (): void {
    freezeTestClock();
    Queue::fake();
    Mail::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->person = User::factory()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'repository' => 'acme/app',
        'repositories' => ['acme/app'],
        'steps' => [['step' => 'ci_timing']],
    ]);
    $this->waiting = fn (array $attributes = []): AutomationRun => AutomationRun::factory()->create([
        'automation_id' => $this->automation->id, 'automation_version_id' => $this->automation->current_version_id,
        'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id, ...$attributes,
    ]);
    $this->gate = function (int $times, ?StepGateResult $result = null): void {
        $gate = Mockery::mock(AutomationStepGate::class);
        $gate->shouldReceive('run')->times($times)->andReturn($result ?? new StepGateResult(true, 'Two jobs got slower.', ''));
        app()->instance(AutomationStepGate::class, $gate);
    };
    $this->proceed = fn (AutomationRun $run, mixed ...$arguments) => app()->call([new ProceedAutomationRunJob($run->id, ...$arguments), 'handle']);
    $this->switchOff = fn () => $this->automation->forceFill(['is_active' => false, 'is_draft' => false])->save();
});

it('queues the code steps of a run and goes on with them in the job', function (): void {
    runsAreaTogether($this, [
        'records a run started by hand and queues its code steps, without running them in the request' => function (): void {
            ($this->gate)(0);

            $this->actingAs($this->person)->post(route('automations.run-now', $this->automation), ['revision' => $this->automation->revision()])->assertSessionHas('success');

            $run = AutomationRun::query()->sole();
            expect($run->state)->toBe(AutomationRunState::Waiting)->and($run->thread_id)->toBeNull();
            Queue::assertPushed(ProceedAutomationRunJob::class, fn (ProceedAutomationRunJob $job): bool => $job->runId === $run->id && $job->queue === 'default' && $job->timeout === 300 && $job->tries === 1 && $job->maxExceptions === 1 && $job->failOnTimeout);
        },
        'goes on in the job: the steps first, then the thread' => function (): void {
            ($this->gate)(1);
            $run = ($this->waiting)();

            ($this->proceed)($run);

            expect($run->refresh()->state)->toBe(AutomationRunState::Running)->and($run->thread_id)->not->toBeNull()
                ->and($run->payload)->toContain('Two jobs got slower.');
        },
        'leaves a run alone that is no longer waiting' => function (): void {
            ($this->gate)(0);
            $run = ($this->waiting)(['state' => AutomationRunState::Failed]);

            ($this->proceed)($run);

            expect($run->refresh()->state)->toBe(AutomationRunState::Failed)->and($run->headline)->toBeNull();
        },
        'marks a run failed when the job dies while the run waits, and leaves a finished one' => function (): void {
            $waiting = ($this->waiting)();
            $done = ($this->waiting)(['state' => AutomationRunState::Result]);

            (new ProceedAutomationRunJob($waiting->id))->failed(new RuntimeException('Timed out'));
            (new ProceedAutomationRunJob($done->id))->failed(new RuntimeException('Timed out'));

            expect($waiting->refresh()->only(['state', 'headline']))->toBe(['state' => AutomationRunState::Failed, 'headline' => 'The steps before the agent did not finish.'])
                ->and($waiting->finished_at)->not->toBeNull()
                ->and($done->refresh()->state)->toBe(AutomationRunState::Result);
        },
        'holds the job while a deploy drains, and fails it an hour after its first start' => [function (int $seconds, bool $isFailed): void {
            $job = (new ProceedAutomationRunJob(($this->waiting)()->id))->withFakeQueueInteractions();
            Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ALL);
            $take = fn () => (new Pipeline(app()))->send($job)->through($job->middleware())->then(fn () => throw new LogicException('The job ran during a drain.'));

            $take();
            $job->assertReleased(PausesDuringDrain::RELEASE_DELAY_SECONDS);
            $this->travel($seconds)->seconds();
            $take();

            $isFailed ? $job->assertFailed() : $job->assertNotFailed();
        }, [[3600, false], [3601, true]]],
        'runs a job that waited hours in its queue, once a worker takes it' => function (): void {
            ($this->gate)(1, new StepGateResult(false, null, 'Nothing.'));
            $run = ($this->waiting)();
            $job = (new ProceedAutomationRunJob($run->id))->withFakeQueueInteractions();
            $until = $job->retryUntil()->getTimestamp();

            $this->travel(2)->hours();
            (new Pipeline(app()))->send($job)->through($job->middleware())->then(fn (ProceedAutomationRunJob $job) => app()->call([$job, 'handle']));

            expect($until)->toBe(now()->subHours(2)->addDay()->getTimestamp())
                ->and($run->refresh()->headline)->toBe('Nothing.');
            $job->assertNotFailed();
        },
    ]);
});

it('refuses a run whose card changed, and counts a broken step', function (): void {
    runsAreaTogether($this, [
        'refuses a run whose card changed or was switched off before the job' => [function (array $change, AutomationRunReason $reason, bool $wasActive, string $headline): void {
            ($this->gate)(0);
            $run = ($this->waiting)(['reason' => $reason]);
            $this->automation->forceFill($change)->save();

            ($this->proceed)($run, wasActive: $wasActive);

            expect($run->refresh()->only(['state', 'headline']))->toBe(['state' => AutomationRunState::Skipped, 'headline' => $headline])
                ->and($run->finished_at)->not->toBeNull();
        }, [
            'a new version' => [['current_version_id' => 999999], AutomationRunReason::Time, true, 'It changed a moment ago.'],
            'switched off' => [['is_active' => false, 'is_draft' => false], AutomationRunReason::Time, true, 'It was switched off before the run went on.'],
            'off, not by hand' => [['is_active' => false, 'is_draft' => false], AutomationRunReason::Time, false, 'It was switched off before the run went on.'],
            'a try that started while on' => [['is_active' => false, 'is_draft' => false], AutomationRunReason::Manual, true, 'It was switched off before the run went on.'],
        ]],
        'goes on with a try of an automation that was off, and with a draft' => [function (array $change, bool $wasActive): void {
            ($this->gate)(1, new StepGateResult(false, null, 'Nothing.'));
            $this->automation->forceFill($change)->save();
            $run = ($this->waiting)(['reason' => AutomationRunReason::Manual]);

            ($this->proceed)($run, wasActive: $wasActive);

            expect($run->refresh()->headline)->toBe('Nothing.');
        }, [
            'off' => [['is_active' => false, 'is_draft' => false], false],
            'draft' => [['is_active' => false, 'is_draft' => true], true],
        ]],
        'lets a check fire again when its queued run is refused, unless another of its runs goes on' => [function (bool $hasOther, bool $isInIncident): void {
            $run = ($this->waiting)(['reason' => AutomationRunReason::Check]);
            $hasOther && ($this->waiting)(['reason' => AutomationRunReason::Check]);
            $this->automation->forceFill(['current_version_id' => 999999, 'check_state' => ['inIncident' => true]])->save();

            ($this->proceed)($run);

            expect($this->automation->fresh()->check_state['inIncident'])->toBe($isInIncident);
        }, [[false, false], [true, true]]],
        'counts the events of a refused event run as dropped' => function (): void {
            $payload = UntrustedFence::wrap((string) json_encode(['events' => [['kind' => 'pull_request.merged'], ['kind' => 'pull_request.merged']]], JSON_PRETTY_PRINT), 'json');
            $run = ($this->waiting)(['reason' => AutomationRunReason::Event, 'payload' => $payload]);
            ($this->switchOff)();

            ($this->proceed)($run);

            expect($this->automation->fresh()->events_dropped)->toBe(2);
        },
        'fails a run whose step breaks, so two broken runs in a row pause the automation' => function (): void {
            ($this->gate)(2, new StepGateResult(false, null, 'The step "ci_timing" failed, so nothing started.', hasFailed: true));

            foreach ([true, false] as $isStillOn) {
                $run = ($this->waiting)();
                ($this->proceed)($run);

                expect($run->refresh()->only(['state', 'headline']))->toBe(['state' => AutomationRunState::Failed, 'headline' => 'The step "ci_timing" failed, so nothing started.'])
                    ->and($this->automation->fresh()->is_active)->toBe($isStillOn);
            }
        },
    ]);
});
