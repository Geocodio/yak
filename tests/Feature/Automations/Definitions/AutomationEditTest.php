<?php

use App\Enums\AutomationTrigger;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\Guardrails;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->actingAs($this->jane);
    $this->automation = fn (array $more = []): Automation => Automation::factory()->time()->create(['created_by_user_id' => $this->jane->id, ...$more]);
    $this->save = fn (Automation $automation, array $data) => $this->patch(route('automations.update', $automation), $data);
    $this->check = fn (array $more = []): array => array_replace_recursive(['connectionId' => 1, 'tool' => 'read_report', 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 1]], $more);
});

it('takes the fields of a card within their bounds', function () {
    accessAreaScenarios([
        'makes a private card for its maker from a name and instructions' => function (): void {
            $response = $this->post(route('automations.store'), ['name' => 'Nightly', 'prompt' => 'Look.']);

            $automation = Automation::query()->sole();
            $response->assertRedirect(route('automations.show', $automation));
            expect($automation)->trigger->toBe(AutomationTrigger::Time)
                ->is_private->toBeTrue()->is_draft->toBeTrue()->is_active->toBeFalse()
                ->created_by_user_id->toBe($this->jane->id)
                ->tell_user_ids->toBe([$this->jane->id])
                ->name->toBe('Nightly')->prompt->toBe('Look.')
                ->and($automation->versions()->pluck('note'))->toContain('Created');
        },
        'takes the fields of a new card under the names that the page sends' => function (): void {
            $account = ClaudeAccount::factory()->system()->create();

            $this->post(route('automations.store'), ['name' => 'Nightly', 'prompt' => 'Look.', 'claudeAccountId' => $account->id, 'isPrivate' => false, 'dailyLimit' => 7])->assertSessionHasNoErrors();

            expect(Automation::query()->sole())->claude_account_id->toBe($account->id)->is_private->toBeFalse()->daily_limit->toBe(7);
        },
        'refuses a new card with fields that are out of bounds' => function (): void {
            Repository::factory()->create(['slug' => 'acme/old', 'is_active' => false]);
            $other = ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id]);

            $this->post(route('automations.store'), [
                'name' => str_repeat('n', 121), 'prompt' => str_repeat('p', 20001), 'text' => str_repeat('t', 2001),
                'repository' => 'acme/old', 'claude_account_id' => $other->id, 'tell_user_ids' => [999999], 'allowed_writes' => [str_repeat('w', 301)],
            ])->assertSessionHasErrors(['name', 'prompt', 'text', 'repository', 'claude_account_id', 'tell_user_ids.0', 'allowed_writes.0']);
            $this->post(route('automations.store'), [])->assertSessionHasErrors(['text', 'name', 'prompt']);

            expect(Automation::query()->count())->toBe(0);
        },
        'takes each value of a card at its bounds' => function (): void {
            $automation = ($this->automation)();
            $ceiling = app(Guardrails::class)->ceilings()['runs_per_day'] ?? 48;

            ($this->save)($automation, [
                'name' => str_repeat('n', 120), 'prompt' => str_repeat('p', 20000), 'dailyLimit' => $ceiling,
                'schedule' => ['every' => 'month', 'at' => '23:59', 'dayOfMonth' => 28, 'daysOfWeek' => [1, 7]],
                'check' => ($this->check)(['everyMinutes' => 1440, 'rule' => ['window' => 50]]),
                'steps' => [['step' => 'script', 'settings' => ['script' => str_repeat('s', 20000)]]],
            ])->assertSessionHasNoErrors();
            ($this->save)($automation, ['dailyLimit' => 1, 'check' => ($this->check)(['everyMinutes' => 15, 'rule' => ['window' => 1]]), 'schedule' => ['every' => 'month', 'at' => '00:00', 'dayOfMonth' => 1]])->assertSessionHasNoErrors();

            expect($automation->refresh())->daily_limit->toBe(1)->schedule->toBe(['every' => 'month', 'at' => '00:00', 'dayOfMonth' => 1]);
        },
        'refuses each value of a card past its bounds' => function (): void {
            $ceiling = app(Guardrails::class)->ceilings()['runs_per_day'] ?? 48;
            $automation = ($this->automation)(['name' => 'Kept']);

            ($this->save)($automation, [
                'name' => str_repeat('n', 121), 'prompt' => str_repeat('p', 20001), 'dailyLimit' => 0, 'timezone' => 'Mars/Olympus',
                'schedule' => ['at' => '24:00', 'dayOfMonth' => 29, 'daysOfWeek' => [8]],
                'check' => ($this->check)(['everyMinutes' => 14, 'rule' => ['kind' => 'equals', 'window' => 51]]),
                'steps' => [['step' => 'nonsense']],
                'event_trigger' => ['kinds' => [], 'filters' => ['colour' => ['red']]],
            ])->assertSessionHasErrors(['name', 'prompt', 'dailyLimit', 'timezone', 'schedule.every', 'schedule.at', 'schedule.dayOfMonth', 'schedule.daysOfWeek.0', 'check.everyMinutes', 'check.rule.kind', 'check.rule.window', 'steps.0.step', 'event_trigger.kinds', 'event_trigger.filters']);
            ($this->save)($automation, ['dailyLimit' => $ceiling + 1, 'check' => ($this->check)(['everyMinutes' => 1441])])->assertSessionHasErrors(['dailyLimit', 'check.everyMinutes']);
            ($this->save)($automation, ['steps' => [['step' => 'script', 'settings' => ['script' => str_repeat('s', 20001)]]]])->assertSessionHasErrors(['steps' => 'A script is text of up to 20,000 characters.']);

            expect($automation->refresh()->name)->toBe('Kept');
        },
        'saves the filters of events' => function (): void {
            $automation = Automation::factory()->event()->create(['created_by_user_id' => $this->jane->id]);

            ($this->save)($automation, ['event_trigger' => ['kinds' => ['issue.labeled'], 'batch' => 'day', 'filters' => ['labels' => ['bug', 'security']]]])->assertSessionHasNoErrors();

            expect($automation->fresh()->event_trigger['filters'])->toBe(['labels' => ['bug', 'security']]);
        },
        ...accessAreaRows('says what a card may not name', [
            'all repositories without an admin' => [[], ['repository_mode' => 'all'], 'repository_mode', 'Only an admin can pick all repositories.'],
            'an empty list in list mode' => [['repository_mode' => 'list', 'repositories' => ['acme/app']], ['repositories' => []], 'repositories', 'Pick at least one repository.'],
            'list mode without a list' => [[], ['repository_mode' => 'list'], 'repositories', 'Pick at least one repository.'],
            'a limit for a repository outside the list' => [['repository_mode' => 'list', 'repositories' => ['acme/app']], ['guardrails' => ['repositories' => ['acme/web' => ['runs_per_day' => 1]]]], 'guardrails.repositories', 'A limit names acme/web, which this automation does not run in.'],
            'a note for a repository that does not exist' => [[], ['repository_notes' => ['acme/nothing' => 'Note']], 'repository_notes', 'A note belongs to a repository that exists.'],
            'an unknown kind of work' => [[], ['outcomes' => ['bogus' => 'draft']], 'outcomes', 'Unknown kind of work: bogus.'],
        ], function (array $stored, array $data, string $field, string $message): void {
            Repository::factory()->create(['slug' => 'acme/web']);
            $automation = ($this->automation)($stored);

            ($this->save)($automation, $data)->assertSessionHasErrors([$field => $message]);
        }),
        'refuses a check on a public repository, on a new card and on a change' => function (): void {
            Repository::factory()->public()->create(['slug' => 'acme/open']);
            Connection::factory()->create();

            $this->post(route('automations.store'), ['name' => 'Check', 'prompt' => 'Look.', 'repository' => 'acme/open', 'check' => ($this->check)()])->assertSessionHasErrors('check');
            expect(Automation::query()->count())->toBe(0);

            $automation = ($this->automation)(['repository' => 'acme/open']);
            ($this->save)($automation, ['check' => ($this->check)()])->assertSessionHasErrors('check');
            expect($automation->refresh()->check)->toBeNull();

            $checking = ($this->automation)(['repository' => 'acme/app', 'check' => ($this->check)()]);
            ($this->save)($checking, ['repository' => 'acme/open'])->assertSessionHasErrors('repository');
            expect($checking->refresh()->repository)->toBe('acme/app');
        },
    ], [$this->jane], fn () => $this->actingAs($this->jane));
});
