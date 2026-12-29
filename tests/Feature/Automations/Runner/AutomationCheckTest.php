<?php

use App\DataTransferObjects\ConnectionAnswer;
use App\Enums\AutomationRunState;
use App\Enums\ThreadVisibility;
use App\Jobs\RunAutomationCheckJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationCheck;
use App\Services\Connections\ConnectionCaller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Access/Scenarios.php';

/**
 * Makes the connection answer with the next number of the list; null answers with text that has no number.
 *
 * @param  list<float|int|null>  $numbers
 */
function runnerAreaConnectionReads(array $numbers, bool $isError = false): void
{
    $answers = array_map(fn (float|int|null $number): ConnectionAnswer => new ConnectionAnswer($number === null ? 'no number here' : (string) json_encode(['total' => $number]), $isError), $numbers);
    test()->mock(ConnectionCaller::class)->shouldReceive('call')->andReturn(...$answers);
}

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->person = User::factory()->create();
    $this->connection = Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
    $this->rule = ['kind' => 'above', 'value' => 100, 'window' => 3];
    $this->automation = Automation::factory()->active()->check()->create([
        'created_by_user_id' => $this->person->id,
        'repository' => 'acme/app',
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'check' => ['connectionId' => $this->connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => $this->rule],
        'daily_limit' => 48,
    ]);
    $this->check = fn (): AutomationRun => app(AutomationCheck::class)->run($this->automation->refresh());
    $this->remember = function (array $readings, bool $isInIncident = false, array $rule = []): void {
        $this->automation->update(['check' => [...$this->automation->check, 'rule' => [...$this->rule, ...$rule]]]);
        $this->automation->update(['check_state' => ['key' => $this->automation->checkKey(), 'readings' => $readings, 'inIncident' => $isInIncident]]);
    };
});

it('reads the number of a check and acts on it', function () {
    accessAreaScenarios([
        ...accessAreaRows('wakes Yak only when a number breaks the rule', [
            'above the value' => [[], [], 101.0, true],
            'on the value, not above' => [[], [], 100.0, false],
            'below the value' => [['kind' => 'below', 'value' => 10], [], 9.0, true],
            'on the value, not below' => [['kind' => 'below', 'value' => 10], [], 10.0, false],
            'more than 50 percent away from the average' => [['kind' => 'change', 'value' => 50], [100, 100, 100], 151.0, true],
            'exactly 50 percent away' => [['kind' => 'change', 'value' => 50], [100, 100, 100], 150.0, false],
            'far below the average' => [['kind' => 'change', 'value' => 50], [100], 49.0, true],
            'nothing to compare with' => [['kind' => 'change', 'value' => 50], [], 500.0, false],
            'an average of zero and a zero' => [['kind' => 'change', 'value' => 50], [0, 0], 0.0, false],
            'an average of zero and something' => [['kind' => 'change', 'value' => 50], [0, 0], 5.0, true],
            'only the last reading of a window of one' => [['kind' => 'change', 'value' => 50, 'window' => 1], [10, 100], 120.0, false],
            'all readings within a window of five' => [['kind' => 'change', 'value' => 50, 'window' => 5], [10, 100], 120.0, true],
        ], function (array $rule, array $earlier, float $reading, bool $wakes): void {
            ($this->remember)($earlier, rule: $rule);
            // Off, so that a number which wakes Yak leaves a skipped run that says so and starts no thread.
            $this->automation->update(['is_active' => false]);
            runnerAreaConnectionReads([$reading]);

            $run = ($this->check)();

            expect($run->headline)->toBe($wakes ? 'The automation is off.' : null)
                ->and($run->thread_id)->toBeNull()
                ->and($run->reading)->toBe($reading)
                ->and($this->automation->refresh()->check_state['readings'])->toEqual([...$earlier, $reading]);
        }),
        'wakes once for each incident and records the quiet readings' => function (): void {
            runnerAreaConnectionReads([150, 160, 50, 120]);
            $runs = [];

            foreach (range(1, 4) as $unused) {
                $runs[] = $run = ($this->check)();

                if ($run->thread_id !== null) {
                    $run->update(['state' => AutomationRunState::Quiet, 'finished_at' => now()]);
                }
            }

            expect(array_map(fn (AutomationRun $run): bool => $run->thread_id !== null, $runs))->toBe([true, false, false, true])
                ->and($runs[1]->state)->toBe(AutomationRunState::Quiet)
                ->and($runs[1]->reading)->toBe(160.0)
                ->and($runs[2]->reading)->toBe(50.0);
        },
        ...accessAreaRows('tells the agent what it read and why that counts', [
            'above' => [[], [], 'The number the check reads is 150, which is above 100.'],
            'below' => [['kind' => 'below', 'value' => 200], [], 'The number the check reads is 150, which is below 200.'],
            'change' => [['kind' => 'change', 'value' => 40], [100], 'The number the check reads is 150, which is more than 40 percent away from its recent average.'],
        ], function (array $rule, array $earlier, string $sentence): void {
            ($this->remember)($earlier, rule: $rule);
            runnerAreaConnectionReads([150]);

            expect(($this->check)()->thread->tasks()->first()->description)->toContain($sentence);
        }),
        'keeps the last 50 readings' => function (): void {
            ($this->remember)(range(1, 50));
            runnerAreaConnectionReads([60]);

            ($this->check)();

            expect($this->automation->refresh()->check_state['readings'])->toEqual([...range(2, 50), 60]);
        },
        'takes the incident as not told when the run it started is skipped' => function (): void {
            ($this->remember)([20]);
            $this->automation->update(['is_active' => false]);
            runnerAreaConnectionReads([150]);

            $run = ($this->check)();

            expect($run->state)->toBe(AutomationRunState::Skipped)
                ->and($this->automation->refresh()->check_state['inIncident'])->toBeFalse()
                ->and($this->automation->check_state['readings'])->toEqual([20, 150])
                ->and($this->automation->check_state['key'])->toBe($this->automation->checkKey());
        },
        'tells an incident that began while the last run still worked once that run is over' => function (): void {
            runnerAreaConnectionReads([150, 50, 150, 160]);

            $first = ($this->check)();
            ($this->check)();
            $skipped = ($this->check)();
            expect($skipped->state)->toBe(AutomationRunState::Skipped);

            $first->update(['state' => AutomationRunState::Quiet, 'finished_at' => now()]);

            expect(($this->check)()->thread_id)->not->toBeNull()
                ->and($this->automation->runs()->whereNotNull('thread_id')->count())->toBe(2);
        },
        'says that it could not read a number, and tells the person once until it reads one again' => function (): void {
            $sent = [];
            Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$sent): void {
                $sent[] = $text;
            });
            runnerAreaConnectionReads([null, null, 5, null]);

            foreach (range(1, 4) as $unused) {
                $run = ($this->check)();
            }

            expect($sent)->toHaveCount(2)
                ->and($sent[0])->toContain('Could not read a number from the check.')
                ->and($run->headline)->toBe('Could not read a number')
                ->and($run->state)->toBe(AutomationRunState::Quiet)
                ->and($run->reading)->toBeNull();
        },
        ...accessAreaRows('pauses the automation when its person may not use the connection, or it is gone', [
            'not available' => [false, 'Analytics is not available to the person who turned this on any more.'],
            'gone' => [true, 'The connection of the check is gone.'],
        ], function (bool $isGone, string $reason): void {
            $isGone ? $this->automation->update(['check' => [...$this->automation->check, 'connectionId' => 999999]]) : $this->connection->update(['access' => 'chosen']);
            $this->mock(ConnectionCaller::class)->shouldNotReceive('call');

            $run = ($this->check)();

            expect($run->state)->toBe(AutomationRunState::Skipped)
                ->and($run->headline)->toBe($reason)
                ->and($this->automation->refresh()->is_active)->toBeFalse()
                ->and($this->automation->paused_reason)->toBe($reason)
                ->and($this->automation->runs()->whereNotNull('thread_id')->count())->toBe(0);
        }),
        'pauses after a connection did not answer twice in a row' => function (): void {
            runnerAreaConnectionReads([1, 1], isError: true);

            expect(($this->check)()->headline)->toBe('Analytics did not answer.')
                ->and($this->automation->refresh()->is_active)->toBeTrue();
            ($this->check)();

            expect($this->automation->refresh()->is_active)->toBeFalse()
                ->and($this->automation->paused_reason)->toBe('Two runs in a row failed.');
        },
        'keeps what a sensitive connection answered in a private thread that is guarded by that connection' => function (): void {
            $this->connection->update(['access' => 'chosen', 'is_sensitive' => true]);
            $this->connection->users()->attach($this->person->id);
            runnerAreaConnectionReads([98765]);

            $run = ($this->check)();
            $thread = Thread::query()->withoutGlobalScopes()->findOrFail($run->thread_id);

            expect($thread->visibility)->toBe(ThreadVisibility::Private)
                ->and(DB::table('thread_connection_uses')->where('root_thread_id', $thread->id)->pluck('connection_id')->all())->toBe([$this->connection->id]);
            $this->actingAs(User::factory()->create())->get(route('threads.show', $thread->public_id))->assertForbidden();
        },
        'queues the checks that are due, sets the next time by the check, and reads only while it is on' => function (): void {
            runnerAreaConnectionReads([50]);
            $this->automation->update(['next_run_at' => now()->subMinute(), 'check' => [...$this->automation->check, 'everyMinutes' => 30]]);

            $this->artisan('yak:run-automations')->assertSuccessful();

            expect($this->automation->refresh()->next_run_at->getTimestamp())->toBe(now()->addMinutes(30)->getTimestamp())
                ->and($this->automation->runs()->count())->toBe(0);
            Queue::assertPushed(RunAutomationCheckJob::class, fn (RunAutomationCheckJob $job): bool => $job->automationId === $this->automation->id);

            (new RunAutomationCheckJob($this->automation->id))->handle(app(AutomationCheck::class));
            expect($this->automation->runs()->count())->toBe(1);

            $this->automation->update(['is_active' => false]);
            (new RunAutomationCheckJob($this->automation->id))->handle(app(AutomationCheck::class));
            (new RunAutomationCheckJob(999999))->handle(app(AutomationCheck::class));
            expect(AutomationRun::query()->count())->toBe(1);
        },
    ], [$this->person, $this->connection, $this->automation], function (): void {
        app()->forgetInstance(ConnectionCaller::class);
        app()->forgetInstance('mail.manager');
        Mail::clearResolvedInstance('mail.manager');
        Mail::fake();
    });
});
