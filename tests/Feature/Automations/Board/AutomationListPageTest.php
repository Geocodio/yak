<?php

use App\Enums\AutomationRunState;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadStatus;
use App\Http\Resources\AutomationNeedsYouData;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        $this->person = User::factory()->create();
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

/** @return array<string, mixed> */
function boardAreaList(?User $viewer = null): array
{
    return test()->actingAs($viewer ?? test()->person)->get(route('automations.index'))->assertOk()->viewData('page')['props'];
}

function boardAreaAutomation(string $name, array $attributes = []): Automation
{
    return Automation::factory()->active()->time()->create(['name' => $name, 'created_by_user_id' => test()->person->id, ...$attributes]);
}

it('lists automations, built-in jobs once and recent setup runs without an outside call', function (): void {
    (function (): void {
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
        $alpha = boardAreaAutomation('Alpha');
        $ran = AutomationRun::factory()->result()->create(['automation_id' => $alpha->id, 'thread_id' => Thread::factory()->create()->id]);

        $props = boardAreaList();
        expect(array_column($props['automations'], 'name'))->toBe(['A draft', 'Alpha', 'Weekly report'])
            ->and($props['automations'][2])->toMatchArray(['builtIn' => null, 'repositoryMode' => 'one', 'repositories' => [], 'runs' => []])
            ->and($props['hasRepositories'])->toBeTrue()
            ->and($props['automations'][1]['runs'])->toBe([$props['automations'][1]['lastResult']])
            ->and($props['automations'][1]['lastResult'])->toMatchArray(['id' => $ran->id, 'state' => 'result', 'headline' => 'Invites rose by a fifth', 'threadId' => $ran->thread->public_id])
            ->and($props['automations'][1]['readings'])->toBe([])
            ->and($props['automations'][1]['runsOn']['account'])->toBeNull();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        Automation::factory()->active()->time()->create(['name' => 'Fix flaky tests', 'built_in' => 'flaky-test']);

        $props = boardAreaList();

        expect($props['automations'])->toBe([])
            ->and(array_column($props['builtInRows'], 'builtIn'))->toBe(['flaky-test'])
            ->and($props['builtIns'])->toHaveCount(4)
            ->and(array_column($props['builtIns'], 'id'))->not->toContain('flaky-test');
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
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
    })->call($this);
});

it('puts what waits for the person in the needs-you group, in order and in words', function (): void {
    (function (): void {
        $asking = boardAreaAutomation('Dependency upgrades');
        $thread = Thread::factory()->create(['owner_user_id' => $this->person->id]);
        AutomationRun::factory()->create(['automation_id' => $asking->id, 'thread_id' => $thread->id, 'state' => AutomationRunState::Running, 'headline' => 'Laravel 14 is out. Upgrade now, or wait?', 'asked_at' => now()]);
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
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $many = boardAreaAutomation('Many');
        foreach (['One', 'Two', 'Three'] as $title) {
            AutomationDraft::factory()->create(['automation_id' => $many->id, 'title' => $title]);
        }
        AutomationSuggestion::factory()->count(2)->create(['automation_id' => $many->id]);
        AutomationRun::factory()->create(['automation_id' => $many->id, 'asked_at' => now()]);
        $single = boardAreaAutomation('Single');
        AutomationDraft::factory()->create(['automation_id' => $single->id, 'title' => 'Only']);
        AutomationDraft::factory()->create(['automation_id' => boardAreaAutomation('Draft card', ['is_draft' => true])->id]);

        expect(array_column(AutomationNeedsYouData::for(Automation::query()->orderBy('name')->get(), $this->person), 'text'))->toBe([
            'It waits for your answer.',
            'drafted a thread for you to start: Only',
            'drafted 3 threads for you to start: Three, Two and more',
            'suggests 2 changes to how it works',
        ]);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        foreach (range(1, 13) as $number) {
            boardAreaAutomation("Paused {$number}", ['is_active' => false, 'paused_reason' => 'Off.']);
        }

        expect(AutomationNeedsYouData::for(Automation::query()->get(), $this->person))->toHaveCount(12);
    })->call($this);
});

it('tells every page how many things need the person, without those of a teammate', function (): void {
    $settings = fn (array $headers = []) => $this->actingAs($this->person)->get(route('settings.automations.show'), $headers);

    boardAreaAutomation('Of a teammate', ['created_by_user_id' => User::factory()->create()->id, 'is_active' => false, 'paused_reason' => 'Off.']);
    $settings()->assertInertia(fn (Assert $page) => $page->missing('automationCount'));

    $paused = boardAreaAutomation('Mine', ['is_active' => false, 'paused_reason' => 'Two runs in a row failed.']);
    $settings()->assertInertia(fn (Assert $page) => $page->where('automationCount', 1)
        ->reloadOnly('automationCount', function (Assert $reload) use ($paused): void {
            $reload->where('automationCount', 1);
            $paused->update(['is_active' => true, 'paused_reason' => null]);
        })
        // A reload that asks gets the zero, so the number goes away.
        ->reloadOnly('automationCount', fn (Assert $reload) => $reload->where('automationCount', 0)));
});

it('leaves out an automation that finished its work and a question of a run that failed', function (): void {
    $finished = boardAreaAutomation('Finished', ['is_active' => false, 'paused_reason' => 'The migration is done.']);
    AutomationRun::factory()->result()->create(['automation_id' => $finished->id, 'headline' => 'The migration is done.']);
    AutomationRun::factory()->create(['automation_id' => boardAreaAutomation('Asked')->id, 'state' => AutomationRunState::Failed, 'asked_at' => now()]);

    expect(AutomationNeedsYouData::for(Automation::query()->get(), $this->person))->toBe([]);
});

it('shows nothing of private automations and private threads of somebody else', function (): void {
    (function (): void {
        $theirs = boardAreaAutomation('Theirs', ['is_private' => true]);
        AutomationDraft::factory()->create(['automation_id' => $theirs->id]);

        $props = boardAreaList(User::factory()->admin()->create());

        expect($props['automations'])->toBe([['id' => $theirs->public_id, 'name' => 'Theirs', 'isActive' => true, 'createdBy' => $this->person->name, 'isNameOnly' => true]])
            ->and($props['needsYou'])->toBe([]);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $owner = User::factory()->create();
        $team = boardAreaAutomation('Team watch', ['created_by_user_id' => $owner->id]);
        $run = AutomationRun::factory()->result()->create(['automation_id' => $team->id, 'thread_id' => Thread::factory()->private($owner)->create()->id]);
        AutomationDraft::factory()->create(['automation_id' => $team->id, 'automation_run_id' => $run->id, 'title' => 'Rotate the leaked key']);
        AutomationSuggestion::factory()->create(['automation_id' => $team->id, 'automation_run_id' => $run->id, 'why' => 'The logs held a secret.']);

        expect(array_column(boardAreaList()['needsYou'], 'text'))->toBe(['drafted a thread for you to start: A draft from a private thread', 'suggests a change, from a private thread you cannot open']);
    })->call($this);
});

it('links a waiting question to its thread only for a person who can open all its repositories', function (): void {
    askGitHubWhoOpensRepositories();
    $app = Repository::factory()->create(['slug' => 'acme/app']);
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    $outsider = User::factory()->create();
    letOpen($app, RepositoryPermission::Write, $this->person, $outsider);
    letOpen($secret, RepositoryPermission::Write, $this->person);
    $asking = boardAreaAutomation('Dependency upgrades', ['repository' => 'acme/app']);
    $thread = Thread::factory()->create(['repo' => 'acme/app']);
    ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/secret']);
    AutomationRun::factory()->create(['automation_id' => $asking->id, 'repository' => 'acme/app', 'thread_id' => $thread->id, 'asked_at' => now()]);

    expect(boardAreaList($outsider)['needsYou'][0])->toMatchArray(['kind' => 'question', 'threadId' => null])
        ->and(boardAreaList($this->person)['needsYou'][0])->toMatchArray(['kind' => 'question', 'threadId' => $thread->public_id]);
});
