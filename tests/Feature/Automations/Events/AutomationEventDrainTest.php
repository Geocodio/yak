<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\RepositoryMode;
use App\Jobs\Automations\TellAutomationCreatorJob;
use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationEventDrain;
use App\Services\Automations\AutomationEvents;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationSwitch;
use App\Services\Automations\Guardrails;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Queue::fake();
        Repository::factory()->create(['slug' => 'acme/app']);
        Repository::factory()->create(['slug' => 'acme/other']);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        foreach ([AutomationRunner::class, AutomationAccess::class] as $class) {
            app()->forgetInstance($class);
        }
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function eventsAreaDrainAutomation(array $trigger = [], array $attributes = []): Automation
{
    return Automation::factory()->active()->event()->create([
        'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'each', ...$trigger],
        'repository_mode' => RepositoryMode::All,
        ...$attributes,
    ]);
}

function eventsAreaWaiting(Automation $automation, int $number = 1, string $repository = 'acme/app', array $attributes = []): AutomationEvent
{
    return AutomationEvent::factory()->create(['automation_id' => $automation->id, 'repository' => $repository, 'payload' => ['number' => $number], ...$attributes]);
}

/**
 * A runner that may start (unless `$skip` says otherwise for a repository) and records each start.
 *
 * @param  ArrayObject<int, array<int, mixed>>  $started
 * @param  list<AutomationRunState>  $states
 */
function eventsAreaRunner(Automation $automation, ArrayObject $started, array $states = [AutomationRunState::Running], ?Closure $skip = null): void
{
    $runner = test()->mock(AutomationRunner::class);
    $runner->shouldReceive('skipReason')->andReturnUsing($skip ?? fn (): ?string => null);
    $runner->shouldReceive('startFor')->andReturnUsing(function (mixed ...$arguments) use ($automation, $started, $states): array {
        $started[] = $arguments;

        return array_map(fn (AutomationRunState $state): AutomationRun => (new AutomationRun)->forceFill(['automation_id' => $automation->id, 'state' => $state]), $states);
    });
}

function eventsAreaDrain(): void
{
    app(AutomationEventDrain::class)->drain();
}

/** @return list<array<string, mixed>> */
function eventsAreaPayloadEvents(string $payload): array
{
    return json_decode(implode("\n", array_slice(explode("\n", trim($payload)), 1, -1)), true)['events'];
}

it('starts one run per repository with at most 50 of its oldest events as fenced json that fits', function (): void {
    (function (): void {
        $automation = eventsAreaDrainAutomation();
        eventsAreaWaiting($automation, 1, attributes: ['trigger_depth' => 1, 'origin_chain' => [41]]);
        eventsAreaWaiting($automation, 2, attributes: ['trigger_depth' => 2, 'origin_automation_id' => 42, 'origin_chain' => [41, 42]]);
        eventsAreaWaiting($automation, 4, attributes: ['origin_automation_id' => 43]);
        eventsAreaWaiting($automation, 3, 'acme/other');
        $started = new ArrayObject;
        eventsAreaRunner($automation, $started, skip: fn (Automation $given, AutomationRunReason $reason, string $repository): ?string => $repository === 'acme/other' ? 'The last run is still working.' : null);

        eventsAreaDrain();

        expect($started)->toHaveCount(1);
        [$given, $reason, $payload, $repository] = $started[0];
        expect($given->id)->toBe($automation->id)
            ->and($reason)->toBe(AutomationRunReason::Event)
            ->and($repository)->toBe('acme/app')
            ->and($payload)->toStartWith('```json')
            ->and($started[0][5])->toBe(3)
            ->and($started[0][6])->toBe(42)
            ->and($started[0][7])->toBe([41, 42])
            ->and($started[0][11])->toBeTrue()
            ->and(eventsAreaPayloadEvents($payload))->toHaveCount(3)
            ->and(eventsAreaPayloadEvents($payload)[0])->toBe(['kind' => 'pull_request.merged', 'repository' => 'acme/app', 'at' => now()->startOfSecond()->toIso8601String(), 'data' => ['number' => 1]])
            ->and(array_column(array_column(eventsAreaPayloadEvents($payload), 'data'), 'number'))->toBe([1, 2, 4])
            ->and($automation->events()->pluck('repository')->all())->toBe(['acme/other'])
            ->and($automation->refresh()->events_dropped)->toBe(0);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaDrainAutomation();
        AutomationEvent::query()->insert(array_map(fn (int $number): array => ['automation_id' => $automation->id, 'kind' => 'pull_request.merged', 'repository' => 'acme/app', 'payload' => json_encode(['number' => $number]), 'dedupe_key' => "key-{$number}", 'created_at' => now()], range(1, 60)));
        $started = new ArrayObject;
        eventsAreaRunner($automation, $started);

        eventsAreaDrain();

        expect(array_column(array_column(eventsAreaPayloadEvents($started[0][2]), 'data'), 'number'))->toBe(range(1, 50))
            ->and($automation->events()->count())->toBe(10)
            ->and(AutomationEventDrain::eventCount($started[0][2]))->toBe(50);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaDrainAutomation();
        AutomationEvent::query()->insert(array_map(fn (int $number): array => ['automation_id' => $automation->id, 'kind' => 'pull_request.merged', 'repository' => 'acme/app', 'payload' => json_encode(['number' => $number, 'labels' => array_fill(0, 40, 'ab')]), 'dedupe_key' => "key-{$number}", 'created_at' => now()], range(1, 50)));
        $started = new ArrayObject;
        eventsAreaRunner($automation, $started);

        eventsAreaDrain();

        $taken = AutomationEventDrain::eventCount($started[0][2]);
        expect(mb_strlen($started[0][2]))->toBeLessThanOrEqual(16384)->toBeGreaterThan(15000)
            ->and($taken)->toBeGreaterThan(2)->toBeLessThan(50)
            ->and($automation->events()->count())->toBe(50 - $taken);

        AutomationEvent::query()->delete();
        eventsAreaWaiting($automation, attributes: ['payload' => ['body' => str_repeat('x', 20000)]]);
        eventsAreaDrain();

        expect($started)->toHaveCount(2)
            ->and(AutomationEventDrain::eventCount($started[1][2]))->toBe(1)
            ->and($automation->events()->count())->toBe(0);
    })->call($this);
});

it('waits out the batch window of the card or else the team, from the oldest event of each repository', function (): void {
    (function (): void {
        $automation = eventsAreaDrainAutomation();
        $started = new ArrayObject;
        eventsAreaRunner($automation, $started);
        $cases = [
            'each at once' => ['each', 0, true],
            'hour not yet' => ['hour', 59, false],
            'hour exactly' => ['hour', 60, true],
            'day not yet' => ['day', 24 * 60 - 1, false],
            'day exactly' => ['day', 24 * 60, true],
        ];

        foreach ($cases as $case => [$batch, $minutes, $starts]) {
            $automation->update(['event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => $batch]]);
            AutomationEvent::query()->delete();
            eventsAreaWaiting($automation, attributes: ['created_at' => now()->subMinutes($minutes)]);

            eventsAreaDrain();

            expect($automation->events()->count())->toBe($starts ? 0 : 1, $case);
        }

        expect($started)->toHaveCount(3);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaDrainAutomation(['batch' => 'hour']);
        eventsAreaWaiting($automation, 1, 'acme/app', ['created_at' => now()->subHours(2)]);
        eventsAreaWaiting($automation, 2, 'acme/app');
        eventsAreaWaiting($automation, 3, 'acme/other');
        $started = new ArrayObject;
        eventsAreaRunner($automation, $started);

        eventsAreaDrain();

        expect($started)->toHaveCount(1)
            ->and(AutomationEventDrain::eventCount($started[0][2]))->toBe(2)
            ->and($automation->events()->pluck('repository')->all())->toBe(['acme/other']);
    })->call($this);

    foreach ([
        'team default' => [[], false],
        'card choice wins' => [['batch' => 'each'], true],
    ] as $row) {
        ($this->nextScenario)();
        (function (array $trigger, bool $starts): void {
            app(Guardrails::class)->saveTeam(['event_batch' => 'hour'], []);
            $automation = eventsAreaDrainAutomation();
            $automation->update(['event_trigger' => ['kinds' => ['pull_request.merged'], ...$trigger]]);
            eventsAreaWaiting($automation);
            $started = new ArrayObject;
            eventsAreaRunner($automation, $started);

            $this->travel(30)->minutes();
            eventsAreaDrain();

            expect($started)->toHaveCount($starts ? 1 : 0);
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }
});

it('keeps events that may not run yet, and throws away with or without counting what cannot run', function (): void {
    (function (): void {
        $automation = eventsAreaDrainAutomation();
        eventsAreaWaiting($automation);
        $started = new ArrayObject;
        eventsAreaRunner($automation, $started, skip: fn (): string => 'The limit of 4 runs a day is used.');

        eventsAreaDrain();

        expect($started)->toHaveCount(0)->and($automation->events()->count())->toBe(1);
    })->call($this);

    foreach ([
        'could not start' => [[], 2],
        'skipped' => [[AutomationRunState::Skipped], 2],
        'one of two runs' => [[AutomationRunState::Skipped, AutomationRunState::Running], 0],
    ] as $row) {
        ($this->nextScenario)();
        (function (array $states, int $dropped): void {
            $automation = eventsAreaDrainAutomation();
            eventsAreaWaiting($automation, 1);
            eventsAreaWaiting($automation, 2);
            $started = new ArrayObject;
            eventsAreaRunner($automation, $started, $states);

            eventsAreaDrain();
            eventsAreaDrain();

            expect($started)->toHaveCount(1)
                ->and($automation->events()->count())->toBe(0)
                ->and($automation->refresh()->events_dropped)->toBe($dropped)
                ->and(AutomationEvents::droppedSince($automation->id, now()->subDay()))->toBe($dropped);
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        $paused = eventsAreaDrainAutomation();
        $changed = eventsAreaDrainAutomation();
        eventsAreaWaiting($paused);
        eventsAreaWaiting($changed);
        $paused->update(['is_active' => false]);
        $changed->update(['trigger' => 'time']);

        eventsAreaDrain();

        expect(AutomationEvent::query()->count())->toBe(0)
            ->and($paused->refresh()->events_dropped)->toBe(0)
            ->and($changed->refresh()->events_dropped)->toBe(0);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaDrainAutomation(attributes: ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/app']]);
        eventsAreaWaiting($automation, 1, 'acme/other');
        $started = new ArrayObject;
        eventsAreaRunner($automation, $started);

        eventsAreaDrain();

        expect($started)->toHaveCount(0)
            ->and($automation->events()->count())->toBe(0)
            ->and($automation->refresh()->events_dropped)->toBe(1);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaDrainAutomation();
        eventsAreaWaiting($automation);
        $access = Mockery::mock(AutomationAccess::class);
        $access->shouldReceive('actorCanOpen')->andReturnFalse();
        $access->shouldReceive('isNotReadForActor')->andReturnTrue();
        app()->instance(AutomationAccess::class, $access);
        $started = new ArrayObject;
        eventsAreaRunner($automation, $started);

        eventsAreaDrain();

        expect($started)->toHaveCount(0)->and($automation->events()->count())->toBe(1);
    })->call($this);
});

it('prunes events older than seven days and all but the newest 500, counting them as dropped', function (): void {
    (function (): void {
        $automation = eventsAreaDrainAutomation(['batch' => 'day']);
        eventsAreaWaiting($automation, 1, attributes: ['created_at' => now()->subDays(7)->subMinute()]);
        eventsAreaWaiting($automation, 2, attributes: ['created_at' => now()->subDays(7)->addMinute()]);
        eventsAreaRunner($automation, new ArrayObject, skip: fn (): string => 'busy');

        eventsAreaDrain();

        expect($automation->events()->pluck('payload')->all())->toBe([['number' => 2]])
            ->and($automation->refresh()->events_dropped)->toBe(1);
    })->call($this);

    foreach (['at the limit' => [500, 0], 'over the limit' => [503, 3]] as $row) {
        ($this->nextScenario)();
        (function (int $waiting, int $dropped): void {
            $automation = eventsAreaDrainAutomation(['batch' => 'day']);
            foreach (array_chunk(range(1, $waiting), 100) as $chunk) {
                AutomationEvent::query()->insert(array_map(fn (int $number): array => ['automation_id' => $automation->id, 'kind' => 'pull_request.merged', 'repository' => 'acme/app', 'payload' => '{}', 'dedupe_key' => "key-{$number}", 'created_at' => now()], $chunk));
            }

            eventsAreaDrain();

            expect($automation->events()->count())->toBe($waiting - $dropped)
                ->and($automation->events()->orderBy('id')->first()->dedupe_key)->toBe('key-' . ($dropped + 1))
                ->and($automation->refresh()->events_dropped)->toBe($dropped);
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }
});

it('drops thread events that turn out to be its own work or too deep in a chain', function (): void {
    foreach (['own run' => false, 'further up the chain' => true] as $row) {
        ($this->nextScenario)();
        (function (bool $isInChain): void {
            $automation = eventsAreaDrainAutomation(['kinds' => ['thread.opened']]);
            $runOwner = $isInChain ? Automation::factory()->create() : $automation;
            $run = AutomationRun::factory()->create(['automation_id' => $runOwner->id, 'origin_chain' => $isInChain ? [$automation->id] : null]);
            $own = Thread::factory()->create(['started_by_run_id' => $run->id]);
            $other = Thread::factory()->create();
            eventsAreaWaiting($automation, 1, attributes: ['kind' => 'thread.opened', 'payload' => ['thread_id' => $own->id]]);
            eventsAreaWaiting($automation, 2, attributes: ['kind' => 'thread.opened', 'payload' => ['thread_id' => $other->id]]);
            eventsAreaWaiting($automation, 3, attributes: ['kind' => 'thread.opened']);
            $started = new ArrayObject;
            eventsAreaRunner($automation, $started);

            eventsAreaDrain();

            expect(array_column(eventsAreaPayloadEvents($started[0][2]), 'data'))->toBe([['thread_id' => $other->id], ['number' => 3]])
                ->and($automation->events()->count())->toBe(0)
                ->and($automation->refresh()->events_dropped)->toBe(0);
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    foreach (['two deep' => [2, true], 'three deep' => [3, false]] as $row) {
        ($this->nextScenario)();
        (function (int $runDepth, bool $starts): void {
            $automation = eventsAreaDrainAutomation(['kinds' => ['thread.opened']]);
            $deep = Automation::factory()->create();
            $run = AutomationRun::factory()->create(['automation_id' => $deep->id, 'trigger_depth' => $runDepth]);
            eventsAreaWaiting($automation, 1, attributes: ['kind' => 'thread.opened', 'payload' => ['thread_id' => Thread::factory()->create(['started_by_run_id' => $run->id])->id]]);
            $started = new ArrayObject;
            eventsAreaRunner($automation, $started);

            eventsAreaDrain();

            expect($started)->toHaveCount($starts ? 1 : 0)
                ->and($automation->events()->count())->toBe(0)
                ->and($automation->refresh()->events_dropped)->toBe($starts ? 0 : 1);
            Queue::assertPushed(TellAutomationCreatorJob::class, $starts ? 0 : 1);
            if ($starts) {
                expect($started[0][5])->toBe(3)
                    ->and($started[0][6])->toBe($deep->id)
                    ->and($started[0][7])->toBe([$deep->id]);
            }
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }
});

it('picks the repository to run in and starts real runs only when the last one is done', function (): void {
    foreach ([
        'no repositories of its own' => [['repository_mode' => RepositoryMode::One, 'repository' => null, 'repositories' => null], 'acme/app', 'acme/other', [Repository::WORKSPACE_SLUG]],
        'all, events without a repository' => [[], '', '', [Repository::WORKSPACE_SLUG]],
    ] as $row) {
        ($this->nextScenario)();
        (function (array $attributes, string $first, string $second, array $expected): void {
            $automation = eventsAreaDrainAutomation(attributes: $attributes);
            eventsAreaWaiting($automation, 1, $first);
            eventsAreaWaiting($automation, 2, $second);
            $started = new ArrayObject;
            eventsAreaRunner($automation, $started);

            eventsAreaDrain();

            expect(array_column($started->getArrayCopy(), 3))->toBe($expected);
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        $automation = eventsAreaDrainAutomation(attributes: ['created_by_user_id' => User::factory()->create()->id, 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id, 'repository' => 'acme/app']);
        eventsAreaWaiting($automation, 5);

        $this->artisan('automations:drain-events')->assertSuccessful();

        $run = $automation->runs()->sole();
        expect($run->reason)->toBe(AutomationRunReason::Event)
            ->and($run->payload)->toContain('"number": 5')
            ->and($run->trigger_depth)->toBe(1)
            ->and($automation->events()->count())->toBe(0);

        $run->update(['state' => AutomationRunState::Running, 'thread_id' => $run->thread_id ?? Thread::factory()->create()->id]);
        eventsAreaWaiting($automation, 6);
        $this->artisan('automations:drain-events')->assertSuccessful();

        expect($automation->runs()->count())->toBe(1)->and($automation->events()->count())->toBe(1);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        ClaudeAccount::factory()->system()->create(['is_default' => true]);
        $owner = User::factory()->create();
        $automation = Automation::factory()->event()->create(['created_by_user_id' => $owner->id, 'next_run_at' => null]);

        app(AutomationSwitch::class)->turnOn($automation, $owner, $automation->revision());

        expect($automation->refresh())->is_active->toBeTrue()->next_run_at->toBeNull();
    })->call($this);
});
