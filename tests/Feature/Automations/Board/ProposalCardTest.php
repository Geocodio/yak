<?php

use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        $this->person = User::factory()->create(['name' => 'Ada']);
        $this->thread = Thread::factory()->create(['owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id]);
    };
    ($this->setUpScenario)();

    // Each scenario of a test starts from the same empty state, without the cost of another app start.
    $this->nextScenario = function (): void {
        DB::rollBack();
        DB::beginTransaction();
        Cache::flush();
        auth()->forgetGuards();
        session()->flush();
        freezeTestClock();
        ($this->setUpScenario)();
    };
});

function boardAreaProposed(array $attributes = []): Automation
{
    return Automation::factory()->create(['thread_id' => test()->thread->id, 'created_by_user_id' => test()->person->id, ...$attributes]);
}

it('sends the proposal only to who may turn it on, and only that a private one is on to others', function (): void {
    (function (): void {
        $proposal = ['repos' => ['value' => ['mode' => 'one', 'slugs' => ['acme/app']], 'reason' => 'It has the CI.']];
        $other = User::factory()->create(['name' => 'Grace']);
        $automation = boardAreaProposed(['proposal' => $proposal, 'repositories' => ['acme/app'], 'tell_user_ids' => [$this->person->id, $other->id], 'is_private' => false]);

        $card = ThreadAutomationData::for($this->thread, $this->person);

        expect($card['proposal'])->toBe($proposal)
            ->and($card['repositories'])->toBe(['acme/app'])
            ->and($card['url'])->toBe(route('automations.show', $automation))
            ->and($card['canTurnOn'])->toBeTrue()
            ->and($card['currentRules'])->toBeNull()
            ->and($card['tellsOthers'])->toBe(['Grace'])
            ->and($card['hasTeamAccount'])->toBeFalse()
            ->and($card['triggerText'])->toBeNull()
            ->and($card['writeTools'])->toBe([]);

        $connection = Connection::factory()->create(['name' => 'Tracker', 'slug' => 'tracker', 'tools' => [['name' => 'read_report', 'annotations' => ['readOnlyHint' => true]], ['name' => 'create_issue']]]);
        $automation->update(['trigger' => 'call', 'allowed_writes' => ['tracker.create_issue']]);
        $card = ThreadAutomationData::for($this->thread, $this->person);

        expect($card['triggerText'])->toBe('When another tool calls')
            ->and($card['writeTools'])->toBe([['name' => 'tracker.create_issue', 'label' => 'Create issue', 'connection' => $connection->name, 'isAllowed' => true]]);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        boardAreaProposed(['repository' => 'acme/app']);

        $card = ThreadAutomationData::for($this->thread, $this->person);

        expect($card['proposal'])->toBeNull()->and($card['repositories'])->toBe(['acme/app']);
    })->call($this);

    foreach (['on' => [true, null, false], 'paused' => [false, 'left', true], 'off' => [false, null, false]] as $row) {
        ($this->nextScenario)();
        (function (bool $isActive, ?string $pausedReason, bool $canTurnOn): void {
            boardAreaProposed(['is_draft' => false, 'is_active' => $isActive, 'paused_reason' => $pausedReason, 'proposal' => ['memory' => ['value' => 'Baseline 14m']]]);

            $card = ThreadAutomationData::for($this->thread, $this->person);

            // A paused automation turns on again as it is now, not as it was proposed once.
            expect($card['canTurnOn'])->toBe($canTurnOn)->and($card['proposal'])->toBeNull();
        })->call($this, ...array_values(is_array($row) ? $row : [$row]));
    }

    ($this->nextScenario)();
    (function (): void {
        boardAreaProposed([
            'is_draft' => false, 'is_active' => false, 'paused_reason' => 'Paused.',
            'proposal' => ['steps' => ['value' => [['step' => 'old_step', 'settings' => [], 'reason' => 'Then.']], 'reason' => null]],
            'repository_mode' => 'all', 'steps' => [['step' => 'script', 'settings' => ['code' => 'echo secret']]], 'outcomes' => ['branch_pushes' => 'by_itself'],
            'start_mode' => 'by_itself', 'daily_limit' => 2, 'guardrails' => ['runs_per_day' => 9, 'threads_per_run' => 1, 'repositories' => ['acme/hidden' => ['runs_per_day' => 1]]],
        ]);

        // What it does now, without the code of a step or the name of a repository in its limits.
        expect(ThreadAutomationData::for($this->thread, $this->person)['currentRules'])->toEqual([
            'repos' => ['value' => ['mode' => 'all', 'slugs' => []], 'reason' => null],
            'steps' => ['value' => [['step' => 'script', 'reason' => null]], 'reason' => null],
            'outcomes' => ['value' => [['level' => null, 'kind' => 'branch_pushes', 'mode' => 'by_itself', 'reason' => null]], 'reason' => null],
            'guardrails' => ['value' => ['runs_per_day' => 2, 'threads_per_run' => 1, 'start_mode' => 'by_itself'], 'reason' => null],
        ]);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        expect(ThreadAutomationData::for($this->thread, $this->person))->toBeNull();

        $automation = boardAreaProposed(['is_private' => true, 'is_draft' => false, 'is_active' => true, 'name' => 'Mine']);
        $admin = User::factory()->admin()->create();

        expect(ThreadAutomationData::for($this->thread, $admin))->toBe(['id' => $automation->public_id, 'name' => 'Mine', 'isActive' => true, 'url' => route('automations.index')])
            ->and(ThreadAutomationData::for($this->thread, User::factory()->create()))->toBeNull();

        $automation->update(['is_active' => false]);

        expect(ThreadAutomationData::for($this->thread, $admin))->toBeNull();
    })->call($this);
});
