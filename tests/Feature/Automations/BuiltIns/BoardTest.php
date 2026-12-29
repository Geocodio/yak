<?php

use App\Channels\Sentry\SentryPolicy;
use App\Enums\BuiltInAutomation;
use App\Enums\StartMode;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\User;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\BuiltInAutomations;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/cases.php';

it('lets an admin see, switch, reset and copy a built-in automation', function (): void {
    builtInsAreaCases($this, [
        'opens the board of a built-in automation and says when it runs' => [function (): void {
            $automation = app(BuiltInAutomations::class)->row(BuiltInAutomation::FlakyTests);
            app(BuiltInAutomations::class)->ensureRows();

            $this->actingAs($this->admin)->get(route('automations.show', $automation))
                ->assertInertia(fn (Assert $page) => $page->component('Automations/Show')->where('automation.builtIn.key', 'flaky-test')->where('automation.builtIn.when', 'Every 2 hours, from the CI logs')->etc());

            $this->get(route('automations.index'))
                ->assertInertia(fn (Assert $page) => $page->where('builtInRows', fn ($rows): bool => collect($rows)->firstWhere('builtIn', 'flaky-test')['triggerText'] === 'Every 2 hours, from the CI logs')->etc());
        }],

        'turns a built-in off and on without handing it to the admin or giving it a second schedule, and keeps it on through changes' => [function (): void {
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            $automation = app(BuiltInAutomations::class)->row(BuiltInAutomation::FlakyTests);

            $this->actingAs($this->admin)->post(route('automations.toggle', $automation), ['on' => false])->assertRedirect();
            expect($automation->refresh()->is_active)->toBeFalse();

            $this->post(route('automations.toggle', $automation), ['on' => true])->assertRedirect()->assertSessionHasNoErrors();
            expect($automation->refresh())->is_active->toBeTrue()->created_by_user_id->toBeNull()->next_run_at->toBeNull();

            app(AutomationVersions::class)->save($automation, ['prompt' => 'Fix the flaky tests.'], $this->admin);
            expect($automation->refresh()->is_active)->toBeTrue();

            $this->post(route('automations.reset', $automation))->assertRedirect();
            expect($automation->refresh())->is_active->toBeTrue()->prompt->toBe(BuiltInAutomation::FlakyTests->defaultPrompt())
                ->and($automation->currentVersion->note)->toBe("Reset to Yak's version");

            $this->actingAs(User::factory()->create())->post(route('automations.toggle', $automation), ['on' => false])->assertForbidden();
        }],

        'resets a built-in to the version of Yak and leaves its switch, repositories and repository limits alone' => [function (): void {
            $row = app(BuiltInAutomations::class)->row(BuiltInAutomation::CiFailures);
            $row->update(['prompt' => 'Something else', 'steps' => [], 'guardrails' => ['open_at_once' => 9, 'repositories' => ['acme/api' => ['runs_per_day' => 2]]], 'outcomes' => ['threads' => 'never'], 'daily_limit' => 11, 'is_active' => false, 'excluded_repository_ids' => [4]]);

            $this->actingAs($this->admin)->post(route('automations.reset', $row))->assertRedirect()->assertSessionHasNoErrors();

            expect($row->fresh())->prompt->toBe(BuiltInAutomation::CiFailures->defaultPrompt())->steps->toBe(BuiltInAutomation::CiFailures->defaultSteps())
                ->outcomes->toBe(['threads' => 'by_itself'])->daily_limit->toBe(4)->is_active->toBeFalse()->excluded_repository_ids->toBe([4])
                ->and($row->fresh()->guardrails)->toEqual(['open_at_once' => 3, 'repositories' => ['acme/api' => ['runs_per_day' => 2]]]);
        }],

        'keeps the team Sentry daily limit when the Sentry job is reset' => [function (): void {
            SentryPolicy::saveGlobal([...SentryPolicy::global()->values, 'dailyLimit' => 9]);
            $row = app(BuiltInAutomations::class)->row(BuiltInAutomation::SentryIssues);
            $row->update(['is_active' => false, 'prompt' => 'Changed']);

            $this->actingAs($this->admin)->post(route('automations.reset', $row))->assertRedirect()->assertSessionHasNoErrors();

            expect(SentryPolicy::global()->values['dailyLimit'])->toBe(9)
                ->and($row->fresh())->daily_limit->toBe(9)->prompt->toBe(BuiltInAutomation::SentryIssues->defaultPrompt());
        }],

        'refuses to reset an automation that Yak did not ship or a person who may not change it, and to delete a built-in' => [function (): void {
            $custom = Automation::factory()->create(['created_by_user_id' => $this->admin->id, 'is_draft' => false, 'prompt' => 'Mine']);
            $row = app(BuiltInAutomations::class)->row(BuiltInAutomation::CiFailures);
            $row->update(['prompt' => 'Edited']);

            $this->actingAs($this->admin)->post(route('automations.reset', $custom))->assertStatus(422);
            $this->delete(route('automations.destroy', $row))->assertStatus(422);
            $member = User::factory()->create();
            $this->actingAs($member)->post(route('automations.reset', $row))->assertForbidden();
            $this->post(route('automations.duplicate', $row))->assertForbidden();

            expect($custom->fresh()->prompt)->toBe('Mine')
                ->and($row->fresh()->prompt)->toBe('Edited')
                ->and(Automation::query()->count())->toBe(2);
        }],

        'copies a built-in automation as a private draft of the person that is off and runs daily' => [function (): void {
            $row = app(BuiltInAutomations::class)->row(BuiltInAutomation::CiFailures);
            $row->update(['name' => str_repeat('n', 118), 'prompt' => 'With the words of the team', 'guardrails' => ['open_at_once' => 2], 'repository_notes' => ['acme/api' => 'Careful']]);

            $response = $this->actingAs($this->admin)->post(route('automations.duplicate', $row));

            $copy = Automation::query()->whereNull('built_in')->sole();
            $response->assertRedirect(route('automations.show', $copy));
            expect($copy)->name->toBe(str_repeat('n', 118) . ' (')->prompt->toBe('With the words of the team')->steps->toBe($row->steps)
                ->guardrails->toBe(['open_at_once' => 2])->repository_notes->toBe(['acme/api' => 'Careful'])
                ->is_draft->toBeTrue()->is_active->toBeFalse()->is_private->toBeTrue()->start_mode->toBe(StartMode::Draft)
                ->tell_user_ids->toBe([$this->admin->id])->allowed_writes->toBe([])->created_by_user_id->toBe($this->admin->id)
                ->schedule->toBe(['every' => 'day', 'at' => '08:00'])->daily_limit->toBe(4)
                ->and($copy->trigger->value)->toBe('time')
                ->and($row->fresh()->built_in)->toBe('ci-failure');
        }],

        'copies a custom automation with its own trigger and limits' => [function (): void {
            $custom = Automation::factory()->event()->create(['name' => 'Weekly', 'created_by_user_id' => $this->admin->id, 'is_draft' => false, 'daily_limit' => 2]);

            $this->actingAs($this->admin)->post(route('automations.duplicate', $custom))->assertRedirect();

            $copy = Automation::query()->where('name', 'Weekly (copy)')->sole();
            expect($copy)->event_trigger->toEqual($custom->event_trigger)->daily_limit->toBe(2)->is_active->toBeFalse()
                ->and($copy->trigger->value)->toBe('event');
        }],
    ], function (): void {
        $this->admin = User::factory()->admin()->create();
    });
});
