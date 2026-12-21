<?php

use App\Console\Commands\DrainAutomationEventsCommand;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationEventDrain;
use App\Services\Automations\AutomationEvents;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationSwitch;
use App\Services\Automations\Guardrails;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

beforeEach(function () {
    Queue::fake();
    app(Guardrails::class)->saveTeam(['event_batch' => 'each'], []);
    foreach (['acme/app', 'acme/other', 'acme/blocked', 'acme/fresh'] as $slug) {
        Repository::factory()->create(['slug' => $slug]);
    }
});

function waiting(Automation $automation, int $number = 1, string $repository = 'acme/app', array $attributes = []): AutomationEvent
{
    return AutomationEvent::factory()->create(['automation_id' => $automation->id, 'repository' => $repository, 'payload' => ['number' => $number, 'title' => "PR {$number}"], ...$attributes]);
}

function eventAutomation(array $trigger = [], array $attributes = []): Automation
{
    return Automation::factory()->active()->event()->create([
        'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'each', ...$trigger],
        'created_by_user_id' => User::factory()->create()->id,
        'repository_mode' => 'all',
        ...$attributes,
    ]);
}

function runnerThatStarts(): MockInterface
{
    return test()->mock(AutomationRunner::class, function ($mock): void {
        $mock->shouldReceive('skipReason')->andReturnNull();
    });
}

it('starts one run per repository with the events as fenced json and deletes what it took', function () {
    $automation = eventAutomation();
    waiting($automation, 1);
    waiting($automation, 2);
    waiting($automation, 3, 'acme/other');
    $started = [];
    $runner = $this->mock(AutomationRunner::class);
    $runner->shouldReceive('skipReason')->andReturnUsing(function () use (&$started) {
        return $started === [] ? null : 'The last run is still working.';
    });
    $runner->shouldReceive('startFor')->andReturnUsing(function (...$arguments) use (&$started, $automation) {
        $started[] = $arguments;

        return [AutomationRun::query()->create(['automation_id' => $automation->id, 'reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running])];
    });

    app(AutomationEventDrain::class)->drain();

    expect($started)->toHaveCount(1)
        ->and($started[0][1])->toBe(AutomationRunReason::Event)
        ->and($started[0][2])->toStartWith('```json')->toContain('"number": 1')->toContain('"number": 2')->not->toContain('"number": 3')
        ->and($started[0][3])->toBe('acme/app')
        ->and($automation->events()->pluck('repository')->all())->toBe(['acme/other']);
});

it('passes depth and origin to the run, one deeper than the events', function () {
    $automation = eventAutomation();
    waiting($automation, 1, attributes: ['trigger_depth' => 1, 'origin_automation_id' => 42]);
    waiting($automation, 2, attributes: ['trigger_depth' => 2, 'origin_automation_id' => 43]);
    $runner = runnerThatStarts();
    $runner->shouldReceive('startFor')->once()->withArgs(fn (Automation $given, $reason, $payload, $repository, $pressedBy = null, $depth = 0, $origin = null): bool => $depth === 3 && $origin === 42)->andReturn([AutomationRun::query()->create(['automation_id' => $automation->id, 'reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running])]);

    app(AutomationEventDrain::class)->drain();
});

it('takes at most 50 events a run and leaves the rest waiting', function () {
    $automation = eventAutomation();
    foreach (range(1, 60) as $number) {
        waiting($automation, $number);
    }
    $runner = runnerThatStarts();
    $runner->shouldReceive('startFor')->once()->andReturn([AutomationRun::query()->create(['automation_id' => $automation->id, 'reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running])]);

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(10);
});

it('waits for the batch window', function (string $batch, int $minutes, bool $isStarted) {
    $automation = eventAutomation(['batch' => $batch]);
    waiting($automation);
    $runner = runnerThatStarts();
    $runner->shouldReceive('startFor')->times($isStarted ? 1 : 0)->andReturn([AutomationRun::query()->create(['automation_id' => $automation->id, 'reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running])]);

    $this->travel($minutes)->minutes();
    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe($isStarted ? 0 : 1);
})->with([
    'each starts at once' => ['each', 0, true],
    'hour waits' => ['hour', 59, false],
    'hour starts after an hour' => ['hour', 61, true],
    'day waits' => ['day', 23 * 60, false],
    'day starts after a day' => ['day', 25 * 60, true],
]);

it('asks the runner first and keeps the events when a run may not start', function () {
    $automation = eventAutomation();
    waiting($automation);
    $this->mock(AutomationRunner::class)->shouldReceive('skipReason')->once()->andReturn('The limit of 4 runs a day is used.');

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(1);
});

it('starts a real run whose payload carries the events', function () {
    $automation = eventAutomation(attributes: ['claude_account_id' => ClaudeAccount::factory()->system()->create()->id, 'repository' => 'acme/app']);
    waiting($automation, 5);

    $this->artisan(DrainAutomationEventsCommand::class)->assertSuccessful();

    $run = $automation->runs()->sole();
    expect($run->reason)->toBe(AutomationRunReason::Event)
        ->and($run->payload)->toContain('"number": 5')->and($run->trigger_depth)->toBe(1)
        ->and($automation->events()->count())->toBe(0);
});

it('does not start again while the last run works', function () {
    $automation = eventAutomation(attributes: ['claude_account_id' => ClaudeAccount::factory()->system()->create()->id, 'repository' => 'acme/app']);
    $automation->runs()->create(['reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running, 'thread_id' => Thread::factory()->create()->id, 'started_at' => now()]);
    waiting($automation);

    $this->artisan(DrainAutomationEventsCommand::class);

    expect($automation->runs()->count())->toBe(1)->and($automation->events()->count())->toBe(1);
});

it('throws away what waited for an automation that was paused or changed its trigger', function () {
    $paused = eventAutomation();
    $changed = eventAutomation();
    waiting($paused);
    waiting($changed);
    $paused->forceFill(['is_active' => false])->save();
    $changed->forceFill(['trigger' => 'time'])->save();

    app(AutomationEventDrain::class)->drain();

    expect(AutomationEvent::query()->count())->toBe(0);
});

it('prunes events older than seven days and counts them as dropped', function () {
    $automation = eventAutomation(['batch' => 'day']);
    waiting($automation, 1, attributes: ['created_at' => now()->subDays(8)]);
    waiting($automation, 2, attributes: ['created_at' => now()->subHours(2)]);

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->pluck('payload')->all())->toBe([['number' => 2, 'title' => 'PR 2']])
        ->and($automation->refresh()->events_dropped)->toBe(1);
});

it('keeps the newest 500 events of an automation and counts the others as dropped', function () {
    $automation = eventAutomation(['batch' => 'day']);
    $rows = collect(range(1, 503))->map(fn (int $number): array => ['automation_id' => $automation->id, 'kind' => 'pull_request.merged', 'repository' => 'acme/app', 'payload' => '{}', 'dedupe_key' => "key-{$number}", 'created_at' => now()]);
    $rows->chunk(100)->each(fn ($chunk) => AutomationEvent::query()->insert($chunk->all()));

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(500)
        ->and($automation->events()->min('dedupe_key'))->not->toBeNull()
        ->and($automation->events()->orderBy('id')->first()->dedupe_key)->toBe('key-4')
        ->and($automation->refresh()->events_dropped)->toBe(3);
});

it('drops thread events the listener caused itself, which were marked as its work after they were recorded', function () {
    $automation = eventAutomation(['kinds' => ['thread.opened']]);
    $run = $automation->runs()->create(['reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running]);
    $thread = Thread::factory()->create(['started_by_run_id' => $run->id]);
    $other = Thread::factory()->create();
    waiting($automation, 1, attributes: ['kind' => 'thread.opened', 'payload' => ['thread_id' => $thread->id]]);
    waiting($automation, 2, attributes: ['kind' => 'thread.opened', 'payload' => ['thread_id' => $other->id]]);
    $runner = runnerThatStarts();
    $runner->shouldReceive('startFor')->once()->withArgs(fn ($given, $reason, string $payload): bool => str_contains($payload, (string) $other->id) && ! str_contains($payload, "\"thread_id\": {$thread->id},"))->andReturn([AutomationRun::query()->create(['automation_id' => $automation->id, 'reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running])]);

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(0);
});

it('takes the events whose steps found nothing, so the steps do not run again every minute', function () {
    $automation = eventAutomation();
    waiting($automation);
    runnerThatStarts()->shouldReceive('startFor')->once()->andReturn([AutomationRun::query()->create(['automation_id' => $automation->id, 'reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Skipped])]);

    app(AutomationEventDrain::class)->drain();
    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(0);
});

it('drops a thread event whose origin, read again now, makes the chain too deep', function () {
    $automation = eventAutomation(['kinds' => ['thread.opened']]);
    $deep = Automation::factory()->create();
    $run = $deep->runs()->create(['reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running, 'trigger_depth' => AutomationEvents::MAX_DEPTH]);
    waiting($automation, 1, attributes: ['kind' => 'thread.opened', 'payload' => ['thread_id' => Thread::factory()->create(['started_by_run_id' => $run->id])->id], 'trigger_depth' => 0]);
    $this->mock(AutomationNotice::class)->shouldReceive('tellCreator')->once();
    runnerThatStarts()->shouldNotReceive('startFor');

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(0)->and($automation->fresh()->events_dropped)->toBe(1);
});

it('gives an event automation that is turned on no time to run, as only its events start it', function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $owner = User::factory()->create();
    $automation = Automation::factory()->event()->create(['created_by_user_id' => $owner->id, 'is_active' => false, 'is_draft' => true, 'next_run_at' => null]);

    app(AutomationSwitch::class)->turnOn($automation, $owner, $automation->revision());

    expect($automation->refresh())->is_active->toBeTrue()->next_run_at->toBeNull();
});

it('counts the events as dropped when their run could not start', function () {
    $automation = eventAutomation();
    waiting($automation, 1);
    waiting($automation, 2);
    runnerThatStarts()->shouldReceive('startFor')->once()->andReturn([]);

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(0)
        ->and($automation->fresh()->events_dropped)->toBe(2)
        ->and(AutomationEvents::droppedSince($automation->id, now()->subDay()))->toBe(2);
});

it('keeps a payload of full events under the length the runner keeps', function () {
    $automation = eventAutomation();
    foreach (range(1, 50) as $number) {
        waiting($automation, $number, attributes: ['payload' => ['number' => $number, 'labels' => array_fill(0, 40, 'ab')]]);
    }
    $payload = null;
    $runner = runnerThatStarts();
    $runner->shouldReceive('startFor')->once()->andReturnUsing(function (...$arguments) use (&$payload, $automation) {
        $payload = $arguments[2];

        return [AutomationRun::query()->create(['automation_id' => $automation->id, 'reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running])];
    });

    app(AutomationEventDrain::class)->drain();

    expect(mb_strlen($payload))->toBeLessThanOrEqual(16384)->and($payload)->toContain('"number": 3')
        ->and($automation->events()->count())->toBeGreaterThan(0)->and($automation->events()->count())->toBeLessThan(50);
});

it('waits for the team default batch when the card has not chosen one', function () {
    app(Guardrails::class)->saveTeam(['event_batch' => 'hour'], []);
    $automation = eventAutomation();
    $automation->forceFill(['event_trigger' => ['kinds' => ['pull_request.merged']]])->save();
    waiting($automation);
    $this->mock(AutomationRunner::class)->shouldNotReceive('startFor');

    $this->travel(30)->minutes();
    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(1);
});

it('drops waiting events of a repository the card no longer covers', function () {
    $automation = eventAutomation(attributes: ['repository_mode' => 'list', 'repositories' => ['acme/app']]);
    waiting($automation, 1, 'acme/removed');
    $runner = $this->mock(AutomationRunner::class);
    $runner->shouldNotReceive('startFor');
    $runner->shouldReceive('skipReason')->andReturnNull();

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(0)->and($automation->fresh()->events_dropped)->toBe(1);
});

it('starts the runs of an automation without repositories in the workspace, whichever repository the event came from', function () {
    $automation = eventAutomation(attributes: ['repository_mode' => 'one', 'repository' => null, 'repositories' => null]);
    waiting($automation, 1, 'acme/app');
    waiting($automation, 2, 'acme/other');
    $started = [];
    $runner = runnerThatStarts();
    $runner->shouldReceive('startFor')->andReturnUsing(function (...$arguments) use (&$started, $automation) {
        $started[] = $arguments[3];

        return [AutomationRun::query()->create(['automation_id' => $automation->id, 'reason' => AutomationRunReason::Event, 'state' => AutomationRunState::Running])];
    });

    app(AutomationEventDrain::class)->drain();

    expect($started)->toBe([Repository::WORKSPACE_SLUG]);
});

it('waits out the batch window of each repository on its own', function () {
    $automation = eventAutomation(['batch' => 'hour']);
    waiting($automation, 1, 'acme/blocked', ['created_at' => now()->subHours(2)]);
    waiting($automation, 2, 'acme/fresh');
    $runner = $this->mock(AutomationRunner::class);
    $runner->shouldReceive('skipReason')->andReturnUsing(fn ($automation, $reason, $repository) => $repository === 'acme/blocked' ? 'The limit of 4 runs a day is used.' : null);
    $runner->shouldNotReceive('startFor');

    app(AutomationEventDrain::class)->drain();

    expect($automation->events()->count())->toBe(2);
});
