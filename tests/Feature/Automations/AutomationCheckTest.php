<?php

use App\DataTransferObjects\ConnectionAnswer;
use App\Enums\AutomationRunState;
use App\Jobs\RunAutomationCheckJob;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationCheck;
use App\Services\Connections\ConnectionCaller;
use App\Services\Connections\ConnectionCheckReader;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/**
 * Makes the connection answer with the next number of the list; null answers with text that has no number.
 *
 * @param  list<float|null>  $numbers
 */
function fakeReadings(array $numbers, bool $isError = false): void
{
    $answers = new ArrayIterator($numbers);
    app()->instance(ConnectionCaller::class, new class($answers, $isError) extends ConnectionCaller
    {
        public function __construct(public ArrayIterator $answers, public bool $isError) {}

        public function call(Connection $connection, ?User $user, string $tool, array $arguments, ?int $threadId = null, ?string $callId = null, bool $isPrivate = false): ConnectionAnswer
        {
            $number = $this->answers->current();
            $this->answers->next();

            return new ConnectionAnswer($number === null ? 'no number here' : (string) $number, $this->isError);
        }
    });
    app()->instance(ConnectionCheckReader::class, new class extends ConnectionCheckReader
    {
        public function number(string $text, string $path): ?float
        {
            return is_numeric($text) ? (float) $text : null;
        }
    });
}

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->person = User::factory()->create();
    $this->connection = Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
    $this->automation = Automation::factory()->active()->check()->create([
        'created_by_user_id' => $this->person->id,
        'repository' => 'acme/app',
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'check' => ['connectionId' => $this->connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 3]],
        'daily_limit' => 48,
    ]);
});

it('above, below and change wake Yak once per incident', function (array $rule, array $numbers, int $wakes) {
    $this->automation->update(['check' => [...$this->automation->check, 'rule' => $rule]]);
    fakeReadings($numbers);

    foreach ($numbers as $unused) {
        $run = app(AutomationCheck::class)->run($this->automation->refresh());

        if ($run->thread_id !== null) {
            $run->update(['state' => AutomationRunState::Quiet, 'finished_at' => now()]);
        }
    }

    expect($this->automation->runs()->whereNotNull('thread_id')->count())->toBe($wakes);
})->with([
    'above, one incident' => [['kind' => 'above', 'value' => 100, 'window' => 3], [50, 150, 160, 170], 1],
    'above, two incidents' => [['kind' => 'above', 'value' => 100, 'window' => 3], [150, 160, 50, 120], 2],
    'below' => [['kind' => 'below', 'value' => 10, 'window' => 3], [20, 5, 4, 20, 3], 2],
    'change by more than 50 percent' => [['kind' => 'change', 'value' => 50, 'window' => 3], [100, 100, 100, 200, 205], 1],
    'change within the limit' => [['kind' => 'change', 'value' => 50, 'window' => 3], [100, 110, 120, 105], 0],
]);

it('is quiet until normal again and says so in the history', function () {
    fakeReadings([150, 160, 50]);

    $first = app(AutomationCheck::class)->run($this->automation->refresh());
    $first->update(['state' => AutomationRunState::Quiet]);
    $second = app(AutomationCheck::class)->run($this->automation->refresh());
    app(AutomationCheck::class)->run($this->automation->refresh());

    expect($second->state)->toBe(AutomationRunState::Quiet)
        ->and($second->reading)->toBe(160.0)
        ->and($this->automation->refresh()->check_state['inIncident'])->toBeFalse();
});

it('no number: the page says so and tells the person once', function () {
    fakeReadings([null, null, 5, null]);
    $sent = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text) use (&$sent): void {
        $sent[] = $text;
    });

    foreach (range(1, 4) as $unused) {
        $run = app(AutomationCheck::class)->run($this->automation->refresh());
    }

    expect($sent)->toHaveCount(2)
        ->and($sent[0])->toContain('Could not read a number')
        ->and($run->headline)->toBe('Could not read a number');
});

it('a connection that the person may no longer use pauses the automation', function () {
    $this->connection->update(['access' => 'chosen']);
    fakeReadings([500]);

    $run = app(AutomationCheck::class)->run($this->automation->refresh());

    expect($run->state)->toBe(AutomationRunState::Skipped)
        ->and($this->automation->refresh()->is_active)->toBeFalse()
        ->and($this->automation->paused_reason)->toContain('Analytics is not available')
        ->and($this->automation->runs()->whereNotNull('thread_id')->count())->toBe(0);
});

it('a connection that fails twice in a row pauses the automation', function () {
    fakeReadings([1, 1], isError: true);

    app(AutomationCheck::class)->run($this->automation->refresh());
    expect($this->automation->refresh()->is_active)->toBeTrue();
    app(AutomationCheck::class)->run($this->automation->refresh());

    expect($this->automation->refresh()->is_active)->toBeFalse()->and($this->automation->paused_reason)->toBe('Two runs in a row failed.');
});

it('the command reads the checks that are due and keeps the next time', function () {
    fakeReadings([500]);
    $this->automation->update(['next_run_at' => now()->subMinute()]);

    $this->artisan('yak:run-automations')->assertSuccessful();
    Queue::assertPushed(RunAutomationCheckJob::class, fn (RunAutomationCheckJob $job): bool => $job->automationId === $this->automation->id);
    (new RunAutomationCheckJob($this->automation->id))->handle(app(AutomationCheck::class));

    $automation = $this->automation->refresh();

    expect($automation->runs()->count())->toBe(1)->and($automation->next_run_at->between(now()->addMinutes(59), now()->addMinutes(61)))->toBeTrue();
});
