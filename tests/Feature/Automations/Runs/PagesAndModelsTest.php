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

require_once __DIR__ . '/Helpers.php';

it('links the automation models and shows the board and the settings', function (): void {
    runsAreaTogether($this, [
        'links every automation model to its automation and run' => function (): void {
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

            expect(array_map(fn (string $relation): int => $automation->{$relation}->count(), ['versions', 'memoryVersions', 'drafts', 'effects', 'events', 'suggestions', 'readings']))->toBe([1, 1, 1, 1, 1, 1, 1])
                ->and(array_map(fn (string $relation): int => $run->{$relation}->count(), ['startedThreads', 'drafts', 'effects', 'readings']))->toBe([1, 1, 1, 1])
                ->and($automation->currentVersion->is($version))->toBeTrue()
                ->and($run->version->is($version))->toBeTrue()
                ->and($run->memorySeen->is($memory))->toBeTrue()
                ->and($thread->startedByRun->is($run))->toBeTrue()
                ->and($draft->state)->toBe(AutomationDraftState::Waiting)
                ->and($draft->public_id)->toHaveLength(8)
                ->and(AutomationSuggestion::factory()->accepted()->make()->state)->toBe(AutomationSuggestionState::Accepted)
                ->and(AutomationEffect::factory()->make()->kind)->toBe(AutomationEffectKind::ThreadStarted)
                ->and(AutomationEvent::factory()->make()->kind)->toBe(AutomationEventKind::PullRequestMerged)
                ->and(DigestPreference::factory()->create()->send_at)->toBe('08:00');
        },
        'shows the board of a private automation to its owner only, and lets nobody else reset it' => function (): void {
            $owner = User::factory()->create();
            $automation = Automation::factory()->active()->create(['created_by_user_id' => $owner->id, 'is_private' => true]);

            $this->actingAs($owner)->get(route('automations.show', $automation))
                ->assertInertia(fn (Assert $page) => $page->component('Automations/Show')->where('automation.id', $automation->public_id)->where('automation.name', $automation->name));

            $this->actingAs(User::factory()->create())->get(route('automations.show', $automation))->assertNotFound();
            $this->post(route('automations.reset', $automation))->assertNotFound();
        },
        'shows the team settings with the guardrails' => function (): void {
            $this->actingAs(User::factory()->create())->get(route('settings.automations.show'))
                ->assertInertia(fn (Assert $page) => $page->component('Settings/Automations')->where('guardrails.defaults.runs_per_day', 4)->where('guardrails.ceilings.runs_per_day', 48));
        },
    ]);
});
