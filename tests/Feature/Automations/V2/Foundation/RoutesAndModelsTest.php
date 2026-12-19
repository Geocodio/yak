<?php

use App\Enums\AutomationDraftState;
use App\Enums\AutomationEffectKind;
use App\Enums\AutomationEventKind;
use App\Enums\AutomationSuggestionState;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationEffect;
use App\Models\AutomationEvent;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationReading;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\AutomationVersion;
use App\Models\DigestPreference;
use App\Models\Thread;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

it('builds every new model with its factory and relations', function () {
    $automation = Automation::factory()->create();
    $run = AutomationRun::factory()->for($automation)->create();
    $version = AutomationVersion::factory()->for($automation)->create();
    $memory = AutomationMemoryVersion::factory()->for($automation)->create(['automation_run_id' => $run->id]);
    $draft = AutomationDraft::factory()->for($automation)->create(['automation_run_id' => $run->id]);
    AutomationEffect::factory()->for($automation)->create(['automation_run_id' => $run->id]);
    AutomationEvent::factory()->for($automation)->create();
    AutomationSuggestion::factory()->for($automation)->create();
    AutomationReading::factory()->for($automation)->create(['automation_run_id' => $run->id]);
    $thread = Thread::factory()->create(['started_by_run_id' => $run->id]);
    $run->forceFill(['automation_version_id' => $version->id, 'memory_version_seen_id' => $memory->id])->save();
    $automation->forceFill(['current_version_id' => $version->id])->save();

    expect($automation->versions)->toHaveCount(1)
        ->and($automation->currentVersion->is($version))->toBeTrue()
        ->and($automation->memoryVersions)->toHaveCount(1)
        ->and($automation->drafts)->toHaveCount(1)
        ->and($automation->effects)->toHaveCount(1)
        ->and($automation->events)->toHaveCount(1)
        ->and($automation->suggestions)->toHaveCount(1)
        ->and($automation->readings)->toHaveCount(1)
        ->and($run->version->is($version))->toBeTrue()
        ->and($run->memorySeen->is($memory))->toBeTrue()
        ->and($run->startedThreads->first()->is($thread))->toBeTrue()
        ->and($run->drafts)->toHaveCount(1)
        ->and($run->effects)->toHaveCount(1)
        ->and($run->readings)->toHaveCount(1)
        ->and($thread->startedByRun->is($run))->toBeTrue()
        ->and($draft->state)->toBe(AutomationDraftState::Waiting)
        ->and($draft->public_id)->toHaveLength(8)
        ->and(AutomationSuggestion::factory()->accepted()->make()->state)->toBe(AutomationSuggestionState::Accepted)
        ->and(AutomationEffect::factory()->make()->kind)->toBe(AutomationEffectKind::ThreadStarted)
        ->and(AutomationEvent::factory()->make()->kind)->toBe(AutomationEventKind::PullRequestMerged)
        ->and(DigestPreference::factory()->create()->send_at)->toBe('08:00');
});

it('renders a first page for the automation board and refuses another person a private one', function () {
    $owner = User::factory()->create();
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $owner->id, 'is_private' => true]);

    $this->actingAs($owner)->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page->component('Automations/Show')->where('automation.id', $automation->public_id)->where('automation.name', $automation->name));

    $this->actingAs(User::factory()->create())->get(route('automations.show', $automation))->assertStatus(404);
});

it('renders the team settings with the guardrails', function () {
    $this->actingAs(User::factory()->create())->get(route('settings.automations.show'))
        ->assertInertia(fn (Assert $page) => $page->component('Settings/Automations')->where('guardrails.defaults.runs_per_day', 4)->where('guardrails.ceilings.runs_per_day', 12));
});

it('answers 501 on the stubbed endpoints for a person who may change the automation', function () {
    $owner = User::factory()->create();
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $owner->id]);
    $draft = AutomationDraft::factory()->for($automation)->create();
    $version = AutomationVersion::factory()->for($automation)->create();

    $this->actingAs($owner);
    $this->post(route('automations.drafts.start', [$automation, $draft]))->assertStatus(501);
    $this->get(route('automations.versions.index', $automation))->assertStatus(501);
    $this->post(route('automations.versions.restore', [$automation, $version]))->assertStatus(501);
    $this->post(route('automations.reset', $automation))->assertStatus(501);
    $this->post(route('automations.setup.store'))->assertStatus(501);
    $this->get(route('automations.memory.show', [$automation, 'acme/widgets']))->assertStatus(501);
});

it('refuses another person on a stubbed endpoint', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => User::factory()->create()->id, 'is_private' => true]);

    $this->actingAs(User::factory()->create())->post(route('automations.reset', $automation))->assertStatus(404);
});
