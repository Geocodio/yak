<?php

use App\Enums\AutomationRunState;
use App\Enums\BuiltInAutomation;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationSwitch;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create();
    $this->turnOn = fn (Automation $automation, ?User $person = null, array $data = []) => $this->actingAs($person ?? $this->jane)
        ->post(route('automations.toggle', $automation), ['on' => true, 'revision' => $automation->refresh()->revision(), ...$data]);
    $this->errorsOf = function (array $attributes): array {
        $automation = Automation::factory()->make(['is_private' => true, ...$attributes]);

        try {
            app(AutomationSwitch::class)->assertReady($automation, $this->jane);
        } catch (ValidationException $exception) {
            return array_map(fn (array $messages): string => $messages[0], $exception->errors());
        }

        return [];
    };
});

it('turns on and tries only an automation that is ready', function () {
    accessAreaScenarios([
        'says what a draft still lacks before it can run' => function (): void {
            $cases = [
                'nothing' => [[], []],
                'no name' => [['name' => ' '], ['name' => 'Give the automation a name.']],
                'no instructions' => [['prompt' => ''], ['prompt' => 'Say what Yak should do.']],
                'a time without a schedule' => [['schedule' => null], ['schedule' => 'Pick when it runs and a time zone.']],
                'a time zone that does not exist' => [['timezone' => 'Mars/Olympus'], ['schedule' => 'Pick when it runs and a time zone.']],
                'no time zone yet' => [['timezone' => null], []],
                'an event trigger without events' => [['trigger' => 'event', 'event_trigger' => ['kinds' => []]], ['event_trigger' => 'Pick at least one thing that starts it.']],
                'all repositories without an admin' => [['repository_mode' => 'all'], ['repository_mode' => 'Only an admin can run it in all repositories. Pick the repositories it runs in.']],
                'an account that is gone' => [['claude_account_id' => 999999], ['claude_account_id' => 'Pick a shared account or one of your own.']],
            ];

            foreach ($cases as $case => [$attributes, $errors]) {
                expect(($this->errorsOf)($attributes))->toBe($errors, $case);
            }
        },
        'takes a check only when its connection, rule, interval and tool work' => function (): void {
            $connection = Connection::factory()->create(['slug' => 'analytics', 'tools' => [
                ['name' => 'read_report', 'readOnly' => true],
                ['name' => 'delete_report'],
            ]]);
            $cases = [
                'a connection that does not exist' => [['connectionId' => 999999], 'Pick a connection that you may use.'],
                'every 14 minutes' => [['everyMinutes' => 14], 'A check runs every 15 minutes to 24 hours.'],
                'every 15 minutes' => [['everyMinutes' => 15], null],
                'every 24 hours' => [['everyMinutes' => 1440], null],
                'every 24 hours and a minute' => [['everyMinutes' => 1441], 'A check runs every 15 minutes to 24 hours.'],
                'an unknown rule' => [['rule' => ['kind' => 'equals', 'value' => 1]], 'Say where the number is in the answer and when it counts.'],
                'a rule without a number' => [['rule' => ['kind' => 'above', 'value' => 'many']], 'Say where the number is in the answer and when it counts.'],
                'no path' => [['path' => ' '], 'Say where the number is in the answer and when it counts.'],
                'a tool that writes' => [['tool' => 'delete_report'], 'The tool of a check must only read, or be allowed to write on the card.'],
                'a tool that may write' => [['tool' => 'delete_report'], null, ['analytics.delete_report']],
            ];

            foreach ($cases as $case => $row) {
                [$check, $error, $allowedWrites] = [...$row, []];
                $errors = ($this->errorsOf)(['trigger' => 'check', 'allowed_writes' => $allowedWrites, 'check' => array_replace(['connectionId' => $connection->id, 'tool' => 'read_report', 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 1]], $check)]);

                expect($errors)->toBe($error === null ? [] : ['check' => $error], $case);
            }
        },
        'refuses to turn on or try a draft that is not ready or is on the account of somebody else' => function (): void {
            $draft = Automation::factory()->create(['name' => '', 'created_by_user_id' => $this->jane->id, 'is_private' => true]);

            ($this->turnOn)($draft)->assertSessionHasErrors('name');
            $this->post(route('automations.run-now', $draft), ['revision' => $draft->refresh()->revision()])->assertSessionHasErrors('name');

            $draft->update(['name' => 'Report', 'claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id])->id]);
            ($this->turnOn)($draft)->assertSessionHasErrors('claude_account_id');

            expect($draft->refresh()->is_active)->toBeFalse()->and($draft->runs()->count())->toBe(0);
        },
        'lets only an admin turn on an automation that runs in all repositories' => function (): void {
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            $admin = User::factory()->admin()->create();
            $automation = Automation::factory()->time()->create(['repository_mode' => 'all', 'created_by_user_id' => $this->jane->id]);

            ($this->turnOn)($automation)->assertSessionHasErrors('repository_mode');
            expect($automation->fresh()->is_active)->toBeFalse();

            ($this->turnOn)($automation, $admin)->assertSessionHasNoErrors();
            expect($automation->fresh()->is_active)->toBeTrue();
        },
        ...accessAreaRows('sets the next run by the trigger, gives a fresh start and records what was agreed to', [
            'a time' => ['time', '2026-03-12 08:00'],
            'a check, which reads at once' => ['check', '2026-03-11 10:00'],
            'an event, which never runs on a clock' => ['event', null],
            'a call' => ['call', null],
        ], function (string $trigger, ?string $nextRunAt): void {
            freezeTestClock(new DateTimeImmutable('2026-03-11 10:00:00 UTC'));
            $connection = Connection::factory()->create(['tools' => [['name' => 'read_report', 'readOnly' => true]]]);
            $automation = Automation::factory()->{$trigger}()->create([
                'created_by_user_id' => $this->jane->id, 'is_private' => true, 'timezone' => null, 'paused_reason' => 'Paused.', 'call_token_hash' => null, 'last_attended_at' => now()->subMonths(2),
                ...($trigger === 'check' ? ['check' => ['connectionId' => $connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 1]]] : []),
            ]);

            $token = app(AutomationSwitch::class)->turnOn($automation, $this->jane, $automation->refresh()->revision());
            $automation->refresh();

            expect($automation->next_run_at?->format('Y-m-d H:i'))->toBe($nextRunAt)
                ->and($automation->is_active)->toBeTrue()
                ->and($automation->is_draft)->toBeFalse()
                ->and($automation->paused_reason)->toBeNull()
                ->and($automation->resumed_at->toDateTimeString())->toBe('2026-03-11 10:00:00')
                ->and($automation->last_attended_at->toDateTimeString())->toBe('2026-03-11 10:00:00')
                ->and($automation->timezone)->toBe(config('app.timezone'))
                ->and($automation->current_version_id)->not->toBeNull()
                ->and($automation->consented_version_id)->toBe($automation->current_version_id);

            if ($trigger === 'call') {
                expect(strlen($token))->toBe(40)->and($automation->call_token_hash)->toBe(hash('sha256', $token));
            } else {
                expect($token)->toBeNull()->and($automation->call_token_hash)->toBeNull();
            }
        }),
        'cannot try a built-in by hand or delete it, and its switch hands it to nobody' => function (): void {
            $admin = User::factory()->admin()->create();
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            $builtIn = Automation::factory()->active()->time()->create(['created_by_user_id' => null, 'built_in' => BuiltInAutomation::FlakyTests->value]);
            $this->actingAs($admin);

            $this->post(route('automations.run-now', $builtIn), ['revision' => $builtIn->refresh()->revision()])
                ->assertSessionHasErrors(['automation' => 'A built-in runs on its own triggers, so it cannot be tried by hand.']);
            $this->delete(route('automations.destroy', $builtIn))->assertStatus(422);
            $this->post(route('automations.toggle', $builtIn), ['on' => false])->assertRedirect();

            expect($builtIn->refresh())->is_active->toBeFalse()->created_by_user_id->toBeNull()
                ->and($builtIn->runs()->count())->toBe(0);
        },
        'says what Run now did, and why a run did not happen' => function (): void {
            Repository::factory()->create(['slug' => 'acme/app']);
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->jane->id, 'repository' => 'acme/app']);
            $this->actingAs($this->jane);
            $runNow = fn () => $this->post(route('automations.run-now', $automation), ['revision' => $automation->refresh()->revision()]);

            $runNow()->assertSessionHas('success', 'It started a run.');
            $run = $automation->runs()->sole();
            expect(session('flashLink'))->toBe(['label' => 'Open the thread', 'href' => route('threads.show', Thread::query()->findOrFail($run->thread_id))]);

            $runNow()->assertSessionHas('error', 'The last run is still working.');
            $this->getJson(route('automations.runs', $automation))->assertJsonPath('runs.0.headline', 'The last run is still working.');
            $this->actingAs(User::factory()->create())->getJson(route('automations.runs', $automation))->assertJsonPath('runs.0.headline', 'The last run is still working.');

            $automation->runs()->update(['state' => AutomationRunState::Quiet]);
            $automation->update(['steps' => [['step' => 'ci_timing']]]);
            $this->actingAs($this->jane);
            $runNow()->assertSessionHas('success', 'It started a run. Its steps run first, then the thread opens.');
        },
    ], [$this->jane]);
});
