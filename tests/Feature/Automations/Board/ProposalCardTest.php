<?php

use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\Thread;
use App\Models\User;

beforeEach(function (): void {
    $this->person = User::factory()->create(['name' => 'Ada']);
    $this->thread = Thread::factory()->create(['owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id]);
});

function boardAreaProposed(array $attributes = []): Automation
{
    return Automation::factory()->create(['thread_id' => test()->thread->id, 'created_by_user_id' => test()->person->id, ...$attributes]);
}

it('sends the proposal with its reasons to the person who may turn it on', function (): void {
    $proposal = ['repos' => ['value' => ['mode' => 'one', 'slugs' => ['acme/app']], 'reason' => 'It has the CI.']];
    $other = User::factory()->create(['name' => 'Grace']);
    $automation = boardAreaProposed(['proposal' => $proposal, 'repositories' => ['acme/app'], 'tell_user_ids' => [$this->person->id, $other->id], 'is_private' => false]);

    $card = ThreadAutomationData::for($this->thread, $this->person);

    expect($card['proposal'])->toBe($proposal)
        ->and($card['repositories'])->toBe(['acme/app'])
        ->and($card['url'])->toBe(route('automations.show', $automation))
        ->and($card['canTurnOn'])->toBeTrue()
        ->and($card['tellsOthers'])->toBe(['Grace'])
        ->and($card['hasTeamAccount'])->toBeFalse();
});

it('sends no proposal for a draft from before the reasons existed', function (): void {
    boardAreaProposed(['repository' => 'acme/app']);

    $card = ThreadAutomationData::for($this->thread, $this->person);

    expect($card['proposal'])->toBeNull()->and($card['repositories'])->toBe(['acme/app']);
});

it('offers to turn on again what was paused, and sends no proposal once it is on', function (bool $isActive, ?string $pausedReason, bool $canTurnOn): void {
    boardAreaProposed(['is_draft' => false, 'is_active' => $isActive, 'paused_reason' => $pausedReason, 'proposal' => ['memory' => ['value' => 'Baseline 14m']]]);

    $card = ThreadAutomationData::for($this->thread, $this->person);

    expect($card['canTurnOn'])->toBe($canTurnOn)->and($card['proposal'] !== null)->toBe($canTurnOn);
})->with(['on' => [true, null, false], 'paused' => [false, 'left', true], 'off' => [false, null, false]]);

it('sends nothing without an automation, and only that a private one is on to somebody else', function (): void {
    expect(ThreadAutomationData::for($this->thread, $this->person))->toBeNull();

    $automation = boardAreaProposed(['is_private' => true, 'is_draft' => false, 'is_active' => true, 'name' => 'Mine']);
    $admin = User::factory()->admin()->create();

    expect(ThreadAutomationData::for($this->thread, $admin))->toBe(['id' => $automation->public_id, 'name' => 'Mine', 'isActive' => true, 'url' => route('automations.index')])
        ->and(ThreadAutomationData::for($this->thread, User::factory()->create()))->toBeNull();

    $automation->update(['is_active' => false]);

    expect(ThreadAutomationData::for($this->thread, $admin))->toBeNull();
});
