<?php

use App\Channels\Sentry\SentryPolicy;
use App\Enums\BuiltInAutomation;
use App\Enums\StartMode;
use App\Models\Automation;
use App\Models\User;
use App\Services\Automations\BuiltInAutomations;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    $this->member = User::factory()->create();
    $this->builtIn = app(BuiltInAutomations::class)->row(BuiltInAutomation::CiFailures);
});

it('resets a built-in automation to the version of Yak and leaves its switch and repositories alone', function () {
    $this->builtIn->update(['prompt' => 'Something else', 'steps' => [], 'guardrails' => ['open_at_once' => 9], 'outcomes' => ['threads' => 'never'], 'is_active' => false, 'excluded_repository_ids' => [4]]);

    $this->actingAs($this->admin)->post(route('automations.reset', $this->builtIn))->assertRedirect();

    $fresh = $this->builtIn->fresh();
    expect($fresh->prompt)->toBe(BuiltInAutomation::CiFailures->defaultPrompt())
        ->and($fresh->steps)->toBe(BuiltInAutomation::CiFailures->defaultSteps())
        ->and($fresh->guardrails)->toBe(['open_at_once' => 3])
        ->and($fresh->outcomes)->toBe(['threads' => 'by_itself'])
        ->and($fresh->is_active)->toBeFalse()
        ->and($fresh->excluded_repository_ids)->toBe([4]);
});

it('brings back the runs per day of Yak when a built-in is reset', function () {
    $previews = app(BuiltInAutomations::class)->row(BuiltInAutomation::PreviewRepairs);
    $previews->update(['daily_limit' => 11, 'is_active' => false]);

    $this->actingAs($this->admin)->post(route('automations.reset', $previews))->assertRedirect()->assertSessionHasNoErrors();

    expect($previews->fresh()->daily_limit)->toBe(BuiltInAutomation::PreviewRepairs->defaultGuardrails()['runs_per_day'])
        ->and(app(BuiltInAutomations::class)->cap(BuiltInAutomation::PreviewRepairs, 'runs_per_day', 99))->toBe(BuiltInAutomation::PreviewRepairs->defaultGuardrails()['runs_per_day']);
});

it('keeps the team Sentry daily limit when the Sentry job is reset', function () {
    SentryPolicy::saveGlobal([...SentryPolicy::global()->values, 'dailyLimit' => 9]);
    $sentry = app(BuiltInAutomations::class)->row(BuiltInAutomation::SentryIssues);
    $sentry->update(['daily_limit' => 9, 'is_active' => false, 'prompt' => 'Changed']);

    $this->actingAs($this->admin)->post(route('automations.reset', $sentry))->assertRedirect()->assertSessionHasNoErrors();

    expect(SentryPolicy::global()->values['dailyLimit'])->toBe(9)
        ->and($sentry->fresh()->daily_limit)->toBe(9)
        ->and($sentry->fresh()->prompt)->toBe(BuiltInAutomation::SentryIssues->defaultPrompt());
});

it('keeps the limits of each repository when a built-in is reset', function () {
    $previews = app(BuiltInAutomations::class)->row(BuiltInAutomation::PreviewRepairs);
    $previews->update(['is_active' => false, 'guardrails' => ['open_at_once' => 9, 'repositories' => ['acme/api' => ['runs_per_day' => 2]]]]);

    $this->actingAs($this->admin)->post(route('automations.reset', $previews))->assertRedirect()->assertSessionHasNoErrors();

    expect($previews->fresh()->guardrails)->toBe([...(BuiltInAutomation::PreviewRepairs->defaultGuardrails()), 'repositories' => ['acme/api' => ['runs_per_day' => 2]]]);
});

it('refuses to reset an automation that Yak did not ship, and a person who may not change it', function () {
    $custom = Automation::factory()->create(['created_by_user_id' => $this->admin->id, 'is_draft' => false, 'prompt' => 'Mine']);

    $this->actingAs($this->admin)->post(route('automations.reset', $custom))->assertStatus(422);
    expect($custom->fresh()->prompt)->toBe('Mine');

    $this->builtIn->update(['prompt' => 'Edited']);
    $this->actingAs($this->member)->post(route('automations.reset', $this->builtIn))->assertForbidden();
    expect($this->builtIn->fresh()->prompt)->toBe('Edited');
});

it('copies a built-in automation as a custom draft that is off', function () {
    $this->builtIn->update(['prompt' => 'With the words of the team', 'guardrails' => ['open_at_once' => 2], 'repository_notes' => ['acme/api' => 'Careful']]);

    $response = $this->actingAs($this->admin)->post(route('automations.duplicate', $this->builtIn));

    $copy = Automation::query()->whereNull('built_in')->sole();
    $response->assertRedirect(route('automations.show', $copy));
    expect($copy->name)->toBe('Fix CI failures (copy)')
        ->and($copy->prompt)->toBe('With the words of the team')
        ->and($copy->steps)->toBe($this->builtIn->steps)
        ->and($copy->guardrails)->toBe(['open_at_once' => 2])
        ->and($copy->repository_notes)->toBe(['acme/api' => 'Careful'])
        ->and($copy->is_draft)->toBeTrue()
        ->and($copy->is_active)->toBeFalse()
        ->and($copy->start_mode)->toBe(StartMode::Draft)
        ->and($copy->created_by_user_id)->toBe($this->admin->id)
        ->and($copy->schedule)->toBe(['every' => 'day', 'at' => '08:00'])
        ->and($this->builtIn->fresh()->built_in)->toBe('ci-failure');
});

it('copies a custom automation with its own trigger and limits', function () {
    $custom = Automation::factory()->time()->create(['created_by_user_id' => $this->admin->id, 'is_draft' => false, 'schedule' => ['every' => 'week', 'at' => '07:00', 'daysOfWeek' => [1]], 'daily_limit' => 2]);

    $this->actingAs($this->admin)->post(route('automations.duplicate', $custom))->assertRedirect();

    $copy = Automation::query()->where('name', "{$custom->name} (copy)")->sole();
    expect($copy->schedule)->toBe($custom->schedule)->and($copy->daily_limit)->toBe(2)->and($copy->is_active)->toBeFalse();
});

it('refuses to delete a built-in automation, which is turned off instead', function () {
    $this->actingAs($this->admin)->delete(route('automations.destroy', $this->builtIn))->assertStatus(422);

    expect($this->builtIn->fresh())->not->toBeNull();
});
