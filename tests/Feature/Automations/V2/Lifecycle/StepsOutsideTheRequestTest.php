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
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationStepGate;
use App\Support\UntrustedFence;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->person = User::factory()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'repository' => 'acme/app',
        'repositories' => ['acme/app'],
        'steps' => [['step' => 'ci_timing']],
    ]);
});

it('runs the code steps of a run started by hand in a queued job, not in the request', function (): void {
    Http::preventStrayRequests();
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldNotReceive('run');
    app()->instance(AutomationStepGate::class, $gate);

    $this->actingAs($this->person)->post(route('automations.run-now', $this->automation), ['revision' => $this->automation->revision()])->assertSessionHas('success');

    $run = AutomationRun::query()->sole();
    expect($run->state)->toBe(AutomationRunState::Waiting)->and($run->thread_id)->toBeNull();
    Queue::assertPushed(ProceedAutomationRunJob::class, fn (ProceedAutomationRunJob $job): bool => $job->runId === $run->id && $job->queue === 'default' && $job->timeout === 300);
});

it('goes on with the run in the job: steps first, then the thread', function (): void {
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldReceive('run')->once()->andReturn(new StepGateResult(true, 'Two jobs got slower.', ''));
    app()->instance(AutomationStepGate::class, $gate);
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    expect($run->fresh()->state)->toBe(AutomationRunState::Running)->and($run->fresh()->thread_id)->not->toBeNull()
        ->and($run->fresh()->payload)->toContain('Two jobs got slower.');
});

it('leaves a run alone that is no longer waiting', function (): void {
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldNotReceive('run');
    app()->instance(AutomationStepGate::class, $gate);
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Failed, 'acts_for_user_id' => $this->person->id]);

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    expect($run->fresh()->state)->toBe(AutomationRunState::Failed);
});

it('skips the run when the card changed or was switched off before the job', function (array $change, string $headline): void {
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldNotReceive('run');
    app()->instance(AutomationStepGate::class, $gate);
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'automation_version_id' => $this->automation->current_version_id, 'state' => AutomationRunState::Waiting, 'acts_for_user_id' => $this->person->id]);
    $this->automation->forceFill($change)->save();

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    expect($run->fresh()->state)->toBe(AutomationRunState::Skipped)->and($run->fresh()->headline)->toBe($headline);
})->with([
    'a new version' => [['current_version_id' => 999999], 'It changed a moment ago.'],
    'switched off' => [['is_active' => false, 'is_draft' => false], 'It was switched off before the run went on.'],
]);

it('lets a check fire again when its queued run is refused before the steps', function (): void {
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'automation_version_id' => $this->automation->current_version_id, 'reason' => AutomationRunReason::Check, 'state' => AutomationRunState::Waiting, 'acts_for_user_id' => $this->person->id]);
    $this->automation->forceFill(['current_version_id' => 999999, 'check_state' => ['inIncident' => true]])->save();

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    expect($run->fresh()->state)->toBe(AutomationRunState::Skipped)
        ->and($this->automation->fresh()->check_state['inIncident'])->toBeFalse();
});

it('goes on with a try of an automation that is off, as a person may try it before turning it on', function (): void {
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldReceive('run')->once()->andReturn(new StepGateResult(true, 'Two jobs got slower.', ''));
    app()->instance(AutomationStepGate::class, $gate);
    $this->automation->forceFill(['is_active' => false, 'is_draft' => false])->save();
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'automation_version_id' => $this->automation->current_version_id, 'reason' => AutomationRunReason::Manual, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);

    app()->call([new ProceedAutomationRunJob($run->id, wasActive: false), 'handle']);

    expect($run->fresh()->state)->toBe(AutomationRunState::Running);
});

it('stops a try that started while it was on once its owner switches it off', function (): void {
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldNotReceive('run');
    app()->instance(AutomationStepGate::class, $gate);
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'automation_version_id' => $this->automation->current_version_id, 'reason' => AutomationRunReason::Manual, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);
    $this->automation->forceFill(['is_active' => false, 'is_draft' => false])->save();

    app()->call([new ProceedAutomationRunJob($run->id, wasActive: true), 'handle']);

    expect($run->fresh())->state->toBe(AutomationRunState::Skipped)->headline->toBe('It was switched off before the run went on.');
});

it('never runs a built-in by hand, which would pause it for having nobody behind it', function (): void {
    $builtIn = Automation::factory()->active()->time()->create(['built_in' => 'flaky-test', 'created_by_user_id' => null, 'claude_account_id' => $this->automation->claude_account_id]);

    $this->actingAs(User::factory()->admin()->create())->post(route('automations.run-now', $builtIn), ['revision' => $builtIn->revision()])->assertSessionHasErrors('automation');

    expect($builtIn->runs()->count())->toBe(0)->and($builtIn->fresh()->is_active)->toBeTrue()
        ->and(app(AutomationRunner::class)->skipReason($builtIn, AutomationRunReason::Time))->toBe('A built-in runs on its own triggers.');
});

it('tries a list of repositories in its first one, not in the workspace', function (): void {
    Repository::factory()->create(['slug' => 'acme/web']);
    $this->automation->update(['repository_mode' => 'list', 'repository' => null, 'repositories' => ['acme/web', 'acme/app']]);

    $this->actingAs($this->person)->post(route('automations.run-now', $this->automation), ['revision' => $this->automation->fresh()->revision()])->assertSessionHas('success');

    expect(AutomationRun::query()->sole()->repository)->toBe('acme/web');
});

it('marks a run failed when the job dies while the run still waits, and leaves a finished run alone', function (): void {
    $waiting = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Waiting, 'acts_for_user_id' => $this->person->id]);
    $done = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Result, 'acts_for_user_id' => $this->person->id]);

    (new ProceedAutomationRunJob($waiting->id))->failed(new RuntimeException('Timed out'));
    (new ProceedAutomationRunJob($done->id))->failed(new RuntimeException('Timed out'));

    expect($waiting->fresh()->state)->toBe(AutomationRunState::Failed)->and($waiting->fresh()->finished_at)->not->toBeNull()
        ->and($done->fresh()->state)->toBe(AutomationRunState::Result);
});

it('fails a run whose step breaks, so two broken runs in a row pause the automation', function (): void {
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldReceive('run')->twice()->andReturn(new StepGateResult(false, null, 'The step "ci_timing" failed, so nothing started.', hasFailed: true));
    app()->instance(AutomationStepGate::class, $gate);

    foreach ([1, 2] as $attempt) {
        $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);
        app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

        expect($run->fresh()->state)->toBe(AutomationRunState::Failed)->and($run->fresh()->headline)->toBe('The step "ci_timing" failed, so nothing started.');
    }

    expect($this->automation->fresh()->is_active)->toBeFalse();
});

it('counts the events of an event run as dropped when the job refuses it', function (): void {
    $payload = UntrustedFence::wrap((string) json_encode(['events' => [['kind' => 'pull_request.merged'], ['kind' => 'pull_request.merged']]], JSON_PRETTY_PRINT), 'json');
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'automation_version_id' => $this->automation->current_version_id, 'reason' => AutomationRunReason::Event, 'payload' => $payload, 'state' => AutomationRunState::Waiting, 'acts_for_user_id' => $this->person->id]);
    $this->automation->forceFill(['is_active' => false, 'is_draft' => false])->save();

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    expect($run->fresh()->state)->toBe(AutomationRunState::Skipped)->and($this->automation->fresh()->events_dropped)->toBe(2);
});

it('holds the job back while a deploy drains, so a script is never killed half-way', function (): void {
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);
    $job = (new ProceedAutomationRunJob($run->id))->withFakeQueueInteractions();
    Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ALL);

    (new Pipeline(app()))->send($job)->through($job->middleware())->then(fn () => throw new LogicException('The job ran during a drain.'));

    $job->assertReleased(PausesDuringDrain::RELEASE_DELAY_SECONDS);
    expect($run->fresh()->state)->toBe(AutomationRunState::Waiting)
        ->and($job->maxExceptions)->toBe(1)
        ->and($job->failOnTimeout)->toBeTrue();
});

it('runs a script job that waited two hours in its queue behind others, once a worker takes it', function (): void {
    $gate = Mockery::mock(AutomationStepGate::class);
    $gate->shouldReceive('run')->once()->andReturn(new StepGateResult(true, 'Two jobs got slower.', ''));
    app()->instance(AutomationStepGate::class, $gate);
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'automation_version_id' => $this->automation->current_version_id, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);
    $job = (new ProceedAutomationRunJob($run->id))->withFakeQueueInteractions();
    $dispatchedUntil = $job->retryUntil()->getTimestamp();

    $this->travel(2)->hours();
    (new Pipeline(app()))->send($job)->through($job->middleware())->then(fn (ProceedAutomationRunJob $job) => app()->call([$job, 'handle']));

    expect($dispatchedUntil)->toBeGreaterThan(now()->getTimestamp())
        ->and($run->fresh()->state)->toBe(AutomationRunState::Running);
    $job->assertNotFailed();
});

it('fails a job that a drain held for more than an hour after its first start', function (): void {
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);
    $job = (new ProceedAutomationRunJob($run->id))->withFakeQueueInteractions();
    Cache::put(PausesDuringDrain::CACHE_KEY, PausesDuringDrain::ALL);
    $pipeline = fn () => (new Pipeline(app()))->send($job)->through($job->middleware())->then(fn () => throw new LogicException('The job ran during a drain.'));

    $pipeline();
    $this->travel(61)->minutes();
    $pipeline();

    $job->assertFailed();
});
