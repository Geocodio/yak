<?php

use App\Enums\AutomationRunState;
use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->person = User::factory()->create();
});

/** @return array<string, mixed> */
function boardAreaList(?User $viewer = null): array
{
    return test()->actingAs($viewer ?? test()->person)->get(route('automations.index'))->assertOk()->viewData('page')['props'];
}

function boardAreaAutomation(string $name, array $attributes = []): Automation
{
    return Automation::factory()->active()->time()->create(['name' => $name, 'created_by_user_id' => test()->person->id, ...$attributes]);
}

it('sends the lists the page reads, without an outside call and nothing from the old editing dialog', function (): void {
    Process::preventStrayProcesses();

    $this->actingAs($this->person)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Automations/Index')
            ->where('automations', [])
            ->has('builtIns', 5)
            ->where('needsYou', [])
            ->where('settingUp', [])
            ->where('hasRepositories', false)
            ->where('callUrl', null)
            ->missing('picker')
            ->missing('connections'));

    Repository::factory()->create(['slug' => 'acme/app']);
    boardAreaAutomation('Weekly report');
    boardAreaAutomation('A draft', ['is_draft' => true, 'is_active' => false]);
    boardAreaAutomation('Alpha');

    $props = boardAreaList();
    expect(array_column($props['automations'], 'name'))->toBe(['A draft', 'Alpha', 'Weekly report'])
        ->and($props['automations'][2])->toMatchArray(['builtIn' => null, 'repositoryMode' => 'one', 'repositories' => [], 'runs' => []])
        ->and($props['hasRepositories'])->toBeTrue();
});

it('lists a built-in job once, from its automation when it has one', function (): void {
    Automation::factory()->active()->time()->create(['name' => 'Fix flaky tests', 'built_in' => 'flaky-test']);

    $props = boardAreaList();

    expect($props['automations'])->toBe([])
        ->and(array_column($props['builtInRows'], 'builtIn'))->toBe(['flaky-test'])
        ->and($props['builtIns'])->toHaveCount(4)
        ->and(array_column($props['builtIns'], 'id'))->not->toContain('flaky-test');
});

it('puts what waits for the person in the needs-you group, questions first', function (): void {
    $asking = boardAreaAutomation('Dependency upgrades');
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id]);
    AutomationRun::factory()->create(['automation_id' => $asking->id, 'thread_id' => $thread->id, 'state' => AutomationRunState::Quiet, 'headline' => 'Laravel 14 is out. Upgrade now, or wait?', 'asked_at' => now()]);
    $drafting = boardAreaAutomation('Stale flags');
    AutomationDraft::factory()->create(['automation_id' => $drafting->id, 'title' => 'First']);
    AutomationDraft::factory()->create(['automation_id' => $drafting->id, 'title' => 'Second']);
    AutomationDraft::factory()->started()->create(['automation_id' => $drafting->id]);
    $suggesting = boardAreaAutomation('Trim CI');
    AutomationSuggestion::factory()->create(['automation_id' => $suggesting->id, 'why' => 'It hit the limit three days in a row.']);
    $paused = boardAreaAutomation('Paused one', ['is_active' => false, 'paused_reason' => 'Nobody looked at its work for 14 days.']);

    $items = boardAreaList()['needsYou'];

    expect(array_column($items, 'kind'))->toBe(['question', 'drafts', 'suggestions', 'paused'])
        ->and(array_column($items, 'id'))->toBe(["question-{$asking->public_id}", "drafts-{$drafting->public_id}", "suggestions-{$suggesting->public_id}", "paused-{$paused->public_id}"])
        ->and($items[0])->toMatchArray(['automationName' => 'Dependency upgrades', 'text' => 'Laravel 14 is out. Upgrade now, or wait?', 'threadId' => $thread->public_id])
        ->and($items[1])->toMatchArray(['count' => 2, 'text' => 'drafted 2 threads for you to start: Second, First'])
        ->and($items[2]['text'])->toBe('suggests a change: It hit the limit three days in a row.')
        ->and($items[3]['text'])->toBe('Nobody looked at its work for 14 days.');
});

it('words one draft, more than two drafts, several suggestions and a question without a headline', function (): void {
    $many = boardAreaAutomation('Many');
    foreach (['One', 'Two', 'Three'] as $title) {
        AutomationDraft::factory()->create(['automation_id' => $many->id, 'title' => $title]);
    }
    AutomationSuggestion::factory()->count(2)->create(['automation_id' => $many->id]);
    AutomationRun::factory()->create(['automation_id' => $many->id, 'asked_at' => now()]);
    $single = boardAreaAutomation('Single');
    AutomationDraft::factory()->create(['automation_id' => $single->id, 'title' => 'Only']);
    AutomationDraft::factory()->create(['automation_id' => boardAreaAutomation('Draft card', ['is_draft' => true])->id]);

    expect(array_column(boardAreaList()['needsYou'], 'text'))->toBe([
        'It waits for your answer.',
        'drafted a thread for you to start: Only',
        'drafted 3 threads for you to start: Three, Two and more',
        'suggests 2 changes to how it works',
    ]);
});

it('shows no more than 12 things that wait', function (): void {
    foreach (range(1, 13) as $number) {
        boardAreaAutomation("Paused {$number}", ['is_active' => false, 'paused_reason' => 'Off.']);
    }

    expect(boardAreaList()['needsYou'])->toHaveCount(12);
});

it('shows only the name of somebody else\'s private automation, and nothing that waits on it', function (): void {
    $theirs = boardAreaAutomation('Theirs', ['is_private' => true]);
    AutomationDraft::factory()->create(['automation_id' => $theirs->id]);

    $props = boardAreaList(User::factory()->admin()->create());

    expect($props['automations'])->toBe([['id' => $theirs->public_id, 'name' => 'Theirs', 'isActive' => true, 'createdBy' => $this->person->name, 'isNameOnly' => true]])
        ->and($props['needsYou'])->toBe([]);
});

it('hides the drafts and suggestions of a run in a private thread from people who may not open it', function (): void {
    $owner = User::factory()->create();
    $team = boardAreaAutomation('Team watch', ['created_by_user_id' => $owner->id]);
    $run = AutomationRun::factory()->result()->create(['automation_id' => $team->id, 'thread_id' => Thread::factory()->private($owner)->create()->id]);
    AutomationDraft::factory()->create(['automation_id' => $team->id, 'automation_run_id' => $run->id, 'title' => 'Rotate the leaked key']);
    AutomationSuggestion::factory()->create(['automation_id' => $team->id, 'automation_run_id' => $run->id, 'why' => 'The logs held a secret.']);

    expect(array_column(boardAreaList()['needsYou'], 'text'))->toBe(['drafted a thread for you to start: A draft from a private thread', 'suggests a change, from a private thread you cannot open']);
});

it('shows the newest three setup runs that have not drawn an automation yet', function (): void {
    $setup = fn (array $attributes = []): Thread => Thread::factory()->create(['is_automation_setup' => true, 'owner_user_id' => $this->person->id, ...$attributes]);
    $setup();
    $drawing = $setup(['current_step' => 'Reading .github/workflows']);
    $waiting = $setup(['queued_for_slot_at' => now()]);
    $failed = $setup(['status' => ThreadStatus::Closed, 'current_step' => 'Stopped here']);
    Automation::factory()->create(['thread_id' => $setup()->id, 'created_by_user_id' => $this->person->id]);
    $setup(['owner_user_id' => User::factory()->create()->id]);
    $setup(['created_at' => now()->subDay()->subMinute()]);

    $runs = boardAreaList()['settingUp'];

    expect(array_column($runs, 'threadId'))->toBe([$failed->public_id, $waiting->public_id, $drawing->public_id])
        ->and(array_column($runs, 'state'))->toBe(['failed', 'waiting', 'drawing'])
        ->and(array_column($runs, 'step'))->toBe([null, null, 'Reading .github/workflows'])
        ->and($runs[2]['startedAt'])->toBe($drawing->fresh()->created_at->toIso8601String());
});
