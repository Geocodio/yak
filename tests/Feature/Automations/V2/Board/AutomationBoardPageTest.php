<?php

use App\Enums\AutomationRunState;
use App\Http\Resources\AutomationBoard\BoardRunsData;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AutomationBoardScenario;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    $this->owner = User::factory()->create();
});

it('gives the board the card, the guardrails, the memory and the lists', function (): void {
    $automation = AutomationBoardScenario::fortnight($this->owner);

    $this->actingAs($this->owner)->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Automations/Show')
            ->where('automation.canEdit', true)
            ->where('automation.startMode', 'draft')
            ->where('automation.repositories', ['acme/app', 'acme/api'])
            ->where('automation.version.number', 3)
            ->where('guardrails.customized', fn ($customized) => collect($customized)->contains('open_at_once') || isset($customized['open_at_once']))
            ->has('guardrails.defaults')
            ->has('guardrails.ceilings')
            ->has('memory.versions')
            ->where('memory.limit', 8000)
            ->has('runs', 11)
            ->has('drafts', 1)
            ->has('suggestions', 1)
            ->has('effects', 2)
            ->has('versions', 3)
            ->has('options.people')
            ->missing('counts')
            ->missing('value')
            ->missing('cost'));
});

it('puts the started threads and the memory it changed on the run', function (): void {
    $automation = AutomationBoardScenario::fortnight($this->owner);

    $this->actingAs($this->owner)->get(route('automations.show', $automation))
        ->assertInertia(function (Assert $page): void {
            $runs = collect($page->toArray()['props']['runs']);
            $withThreads = $runs->filter(fn (array $run): bool => count($run['threads']) > 0);

            expect($withThreads)->toHaveCount(4)
                ->and($withThreads->flatMap(fn (array $run) => $run['threads'])->pluck('title'))->toContain('Cache vendor/ by composer.lock hash')
                ->and($runs->contains(fn (array $run): bool => ($run['memory']['after'] ?? null) !== null))->toBeTrue();
        });
});

it('loads the numbers after the first paint, and the cost for the owner only', function (): void {
    $automation = AutomationBoardScenario::fortnight($this->owner);
    $other = User::factory()->create();
    $version = $this->actingAs($this->owner)->get(route('automations.show', $automation))->viewData('page')['version'];

    $this->actingAs($this->owner)->get(route('automations.show', $automation), ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Automations/Show', 'X-Inertia-Partial-Data' => 'counts,value,cost', 'X-Inertia-Version' => $version])
        ->assertOk()
        ->assertJsonPath('props.value.series.0.name', 'CI run-time')
        ->assertJsonStructure(['props' => ['counts', 'value', 'cost']]);

    $this->actingAs($other)->get(route('automations.show', $automation), ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Automations/Show', 'X-Inertia-Partial-Data' => 'cost', 'X-Inertia-Version' => $version])
        ->assertOk()
        ->assertJsonPath('props.cost', null);
});

it('lets someone else read but not change it', function (): void {
    $automation = AutomationBoardScenario::fortnight($this->owner);

    $this->actingAs(User::factory()->create())->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page->where('automation.canEdit', false)->where('effects.0.canUndo', false)->where('options.people', []));
});

it('keeps a private automation from other people', function (): void {
    $automation = AutomationBoardScenario::fresh($this->owner);
    $automation->forceFill(['is_private' => true])->save();

    $this->actingAs(User::factory()->create())->get(route('automations.show', $automation))->assertNotFound();
});

it('shows a fresh automation with nothing yet', function (): void {
    $automation = AutomationBoardScenario::fresh($this->owner);

    $this->actingAs($this->owner)->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page->has('runs', 0)->has('drafts', 0)->has('effects', 0)->has('versions', 1));
});

it('says what a run is waiting for and locks the memory it will write', function (): void {
    $automation = AutomationBoardScenario::waitingForAnswer($this->owner);

    $this->actingAs($this->owner)->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page
            ->where('runs.1.isAsking', true)
            ->where('memory.lockedBy', fn ($locked) => count((array) $locked) > 0));
});

it('says why it is off', function (): void {
    $automation = AutomationBoardScenario::paused($this->owner);

    $this->actingAs($this->owner)->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page->where('automation.isActive', false)->where('automation.pausedReason', 'Nobody looked at its work for 14 days.'));
});

it('shows a built-in on the same page', function (): void {
    $automation = AutomationBoardScenario::builtIn();

    $this->actingAs($this->owner)->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page->component('Automations/Show')->where('automation.builtIn.key', 'flaky-test'));

    expect(Automation::query()->count())->toBe(1);
});

it('keeps the drafts and suggestions of a run in a private thread to the people who may open it', function (): void {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id]);
    $thread = Thread::factory()->private($this->owner)->create();
    $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'thread_id' => $thread->id, 'state' => AutomationRunState::Result]);
    AutomationDraft::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $run->id, 'title' => 'Rotate the leaked key', 'key' => 'rotate-leaked-key', 'payload' => ['what' => 'The key is in the logs.']]);
    AutomationSuggestion::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $run->id, 'why' => 'The logs held a secret.', 'evidence' => 'line 42']);

    $this->actingAs(User::factory()->create())->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page
            ->where('drafts.0.title', BoardRunsData::HIDDEN_DRAFT)
            ->where('drafts.0.why', null)
            ->where('drafts.0.key', null)
            ->where('suggestions.0.evidence', null)
            ->where('suggestions.0.why', 'It came from a private thread you cannot open.'));

    $this->actingAs($this->owner)->get(route('automations.show', $automation))
        ->assertInertia(fn (Assert $page) => $page
            ->where('drafts.0.title', 'Rotate the leaked key')
            ->where('drafts.0.why', 'The key is in the logs.')
            ->where('suggestions.0.evidence', 'line 42'));
});
