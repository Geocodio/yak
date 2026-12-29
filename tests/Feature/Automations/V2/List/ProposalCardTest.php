<?php

use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\Thread;
use App\Models\User;

beforeEach(function () {
    $this->person = User::factory()->create();
    $this->thread = Thread::factory()->create(['owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id]);
});

it('sends the proposal with its reasons to the person who may turn it on', function () {
    $proposal = ['repos' => ['value' => ['mode' => 'one', 'slugs' => ['acme/app']], 'reason' => 'It has the CI.'], 'evidence' => ['value' => [['ref' => '.github/workflows/ci.yml', 'line' => 'Runs serially.']], 'reason' => null]];
    Automation::factory()->create(['thread_id' => $this->thread->id, 'created_by_user_id' => $this->person->id, 'proposal' => $proposal, 'repositories' => ['acme/app']]);

    $card = ThreadAutomationData::for($this->thread, $this->person);

    expect($card['proposal'])->toBe($proposal)
        ->and($card['repositories'])->toBe(['acme/app'])
        ->and($card['url'])->toBe(route('automations.show', Automation::query()->sole()));
});

it('sends no proposal for a draft from before the reasons existed', function () {
    Automation::factory()->create(['thread_id' => $this->thread->id, 'created_by_user_id' => $this->person->id, 'repository' => 'acme/app']);

    $card = ThreadAutomationData::for($this->thread, $this->person);

    expect($card['proposal'])->toBeNull()->and($card['repositories'])->toBe(['acme/app']);
});

it('sends no proposal once the automation is on', function () {
    Automation::factory()->active()->create(['thread_id' => $this->thread->id, 'created_by_user_id' => $this->person->id, 'proposal' => ['memory' => ['value' => 'Baseline 14m', 'reason' => null]]]);

    expect(ThreadAutomationData::for($this->thread, $this->person)['proposal'])->toBeNull();
});

it('sends no proposal for a paused automation, so it turns on again as it is now', function () {
    Automation::factory()->create(['thread_id' => $this->thread->id, 'created_by_user_id' => $this->person->id, 'is_draft' => false, 'is_active' => false, 'paused_reason' => 'Paused.', 'proposal' => ['memory' => ['value' => 'Baseline 14m', 'reason' => null]]]);

    $card = ThreadAutomationData::for($this->thread, $this->person);

    expect($card['canTurnOn'])->toBeTrue()->and($card['proposal'])->toBeNull();
});

it('sends what a paused automation does now, not what was proposed once, and names no repository in its limits', function () {
    Automation::factory()->create([
        'thread_id' => $this->thread->id, 'created_by_user_id' => $this->person->id, 'is_draft' => false, 'is_active' => false, 'paused_reason' => 'Paused.',
        'proposal' => ['steps' => ['value' => [['step' => 'old_step', 'settings' => [], 'reason' => 'Then.']], 'reason' => null]],
        'repository_mode' => 'all', 'steps' => [['step' => 'script', 'settings' => ['code' => 'echo secret']]], 'outcomes' => ['branch_pushes' => 'by_itself'],
        'start_mode' => 'by_itself', 'daily_limit' => 2, 'guardrails' => ['runs_per_day' => 9, 'threads_per_run' => 1, 'repositories' => ['acme/hidden' => ['runs_per_day' => 1]]],
    ]);

    $card = ThreadAutomationData::for($this->thread, $this->person);

    expect($card['currentRules'])->toEqual([
        'repos' => ['value' => ['mode' => 'all', 'slugs' => []], 'reason' => null],
        'steps' => ['value' => [['step' => 'script', 'reason' => null]], 'reason' => null],
        'outcomes' => ['value' => [['level' => null, 'kind' => 'branch_pushes', 'mode' => 'by_itself', 'reason' => null]], 'reason' => null],
        'guardrails' => ['value' => ['runs_per_day' => 2, 'threads_per_run' => 1, 'start_mode' => 'by_itself'], 'reason' => null],
    ]);
});

it('sends no current rules for a draft, whose proposal the card shows', function () {
    Automation::factory()->create(['thread_id' => $this->thread->id, 'created_by_user_id' => $this->person->id, 'proposal' => ['memory' => ['value' => 'Baseline 14m', 'reason' => null]]]);

    expect(ThreadAutomationData::for($this->thread, $this->person)['currentRules'])->toBeNull();
});
