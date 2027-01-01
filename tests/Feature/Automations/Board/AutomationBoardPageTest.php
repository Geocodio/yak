<?php

use App\Enums\AutomationRunState;
use App\Enums\RepositoryPermission;
use App\Http\Resources\AutomationBoard\BoardRunsData;
use App\Http\Resources\AutomationBoard\BoardValueData;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\AutomationBoardScenario;

beforeEach(function (): void {
    $this->setUpScenario = function (): void {
        Queue::fake();
        $this->owner = User::factory()->create(['name' => 'Ada']);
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
function boardAreaProps(Automation $automation, User $viewer): array
{
    return test()->actingAs($viewer)->get(route('automations.show', $automation))->assertOk()->viewData('page')['props'];
}

/** @return array<string, mixed> */
function boardAreaDeferred(Automation $automation, User $viewer): array
{
    // The page version of the request before this one.
    $version = Inertia::getVersion();

    return test()->actingAs($viewer)->get(route('automations.show', $automation), ['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Automations/Show', 'X-Inertia-Partial-Data' => 'counts,value,cost', 'X-Inertia-Version' => $version])->assertOk()->json('props');
}

it('gives the owner the whole board, and loads the counts, chart and cost after the first paint', function (): void {
    (function (): void {
        $automation = AutomationBoardScenario::fortnight($this->owner);

        $this->actingAs($this->owner)->get(route('automations.show', $automation))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Automations/Show')
                ->where('automation.canEdit', true)
                ->where('automation.isMine', true)
                ->where('automation.pausedReason', null)
                ->where('automation.startMode', 'draft')
                ->where('automation.repositories', ['acme/app', 'acme/api'])
                ->where('automation.version', ['number' => 3, 'count' => 3])
                ->where('guardrails.values.open_at_once', 6)
                ->where('guardrails.defaults.open_at_once', 5)
                ->where('guardrails.ceilings.open_at_once', 15)
                ->where('guardrails.overrides', ['open_at_once' => 6])
                ->where('guardrails.customized', ['open_at_once'])
                ->where('guardrails.repositoryLimits', [])
                ->where('guardrails.prBudgets', fn ($budgets): bool => collect($budgets)->sortKeys()->all() === ['acme/api' => 2, 'acme/app' => 8])
                ->where('memory.limit', 8000)
                ->where('memory.repositories', ['acme/app', 'acme/api'])
                ->where('memory.versions.acme/app.number', 3)
                ->where('memory.versions.acme/app.by', 'Ada')
                ->where('memory.versions.acme/app.runId', null)
                ->where('memory.versions.acme/api', null)
                ->where('memory.lockedBy', [])
                ->has('memoryEdits', 1)
                ->where('memoryEdits.0.number', 3)
                ->where('memoryEdits.0.by', 'Ada')
                ->where('memoryEdits.0.before', fn (string $before): bool => str_contains($before, '#801 merged') && ! str_contains($before, 'docker/'))
                ->has('drafts', 1)
                ->where('drafts.0.title', 'Skip browser tests for docs-only changes')
                ->where('drafts.0.key', 'ci-path-filters')
                ->where('drafts.0.why', 'About a third of pull requests touch neither code nor tests.')
                ->has('suggestions', 1)
                ->where('suggestions.0.setting', 'runs_per_day')
                ->where('suggestions.0.from', 4)
                ->where('suggestions.0.to', 6)
                ->where('suggestions.0.evidence', 'Runs of Feb 25, Feb 27 and Mar 1.')
                ->has('effects', 2)
                ->where('effects.1.subject', 'acme/app#829')
                ->where('effects.1.summary', 'Labelled ci-speed')
                ->where('effects.1.canUndo', true)
                ->where('effects.0.canUndo', false)
                ->has('versions', 3)
                ->where('versions.0.number', 3)
                ->where('versions.0.isCurrent', true)
                ->where('versions.2.isCurrent', false)
                ->where('versions.2.by', 'Ada')
                ->where('versions.2.note', 'Made from the description.')
                ->where('options.repositories', ['acme/api', 'acme/app'])
                ->where('options.people.0.name', 'Ada')
                ->missing('counts')
                ->missing('value')
                ->missing('cost'));

        $runs = boardAreaProps($automation, $this->owner)['runs'];
        expect($runs)->toHaveCount(11)
            ->and(array_column($runs, 'id'))->toBe(collect($runs)->pluck('id')->sortDesc()->values()->all())
            ->and(array_values(array_filter(array_keys($runs), fn (int $index): bool => $runs[$index]['threads'] !== [])))->toBe([1, 5, 7, 8])
            ->and($runs[1]['threads'][0])->toMatchArray(['title' => 'Run lint and tsc in their own job', 'key' => 'lint-tsc', 'kind' => 'fix', 'isOpen' => true])
            ->and($runs[1]['threads'][0]['pullRequest'])->toMatchArray(['number' => 829, 'state' => 'open'])
            ->and($runs[1]['threads'][1])->toMatchArray(['kind' => 'research', 'isOpen' => false, 'pullRequest' => null])
            ->and($runs[5]['threads'][0]['pullRequest'])->toMatchArray(['number' => 812, 'state' => 'closed'])
            ->and($runs[8]['threads'][0])->toMatchArray(['title' => 'Cache vendor/ by composer.lock hash', 'isOpen' => false])
            ->and($runs[8]['memory'])->toMatchArray(['seenNumber' => 1, 'savedNumber' => 2])
            ->and($runs[8]['memory']['before'])->toContain('Cache vendor/: idea')
            ->and($runs[8]['memory']['after'])->toContain('38s faster')
            ->and($runs[0])->toMatchArray(['state' => 'result', 'headline' => null, 'versionNumber' => 3, 'memory' => null, 'isAsking' => false, 'repository' => 'acme/app'])
            ->and($runs[2]['headline'])->toBe('GitHub answered 502 while reading CI timing')
            ->and($runs[3]['headline'])->toBe('No job got slower and no idea was waiting');

        $run = $automation->runs()->orderByDesc('id')->first();
        TaskRun::factory()->create(['automation_run_id' => $run->id, 'cost_usd' => 0, 'recorded_cost_usd' => 1.5]);

        AutomationMemoryVersion::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/api', 'automation_run_id' => $run->id]);

        $props = boardAreaDeferred($automation, $this->owner);

        // The first of the eleven runs and the first memory version are fourteen days old, at 06:00.
        expect($props['counts'])->toBe(['days' => 14, 'runs' => 10, 'wentOn' => 8, 'stopped' => 2, 'started' => 5, 'pullRequests' => 4, 'merged' => 2, 'open' => 1, 'closed' => 1, 'asked' => 0, 'memoryRuns' => 1, 'memoryPeople' => ['Ada']])
            ->and($props['value']['series'])->toHaveCount(1)
            ->and($props['value']['series'][0])->toMatchArray(['name' => 'CI run-time', 'unit' => 's'])
            ->and(array_column($props['value']['series'][0]['points'], 'value'))->toEqual([860, 858, 820, 819, 810, 756, 753, 705, 605, 604, 605])
            ->and(array_column($props['value']['markers'], 'number'))->toBe([801, 806, 812, 829])
            ->and(array_column($props['value']['markers'], 'state'))->toBe(['merged', 'merged', 'closed', 'open'])
            ->and($props['cost']['byRun'])->toHaveCount(11)
            ->and($props['cost']['byRun'][$run->id])->toEqual(1.5);

        $stranger = User::factory()->create();
        expect(BoardValueData::cost($automation, User::factory()->admin()->create()))->not->toBeNull()
            ->and(BoardValueData::cost($automation, $stranger))->toBeNull();

        $seen = boardAreaProps($automation, $stranger);
        expect($seen['automation']['canEdit'])->toBeFalse()
            ->and($seen['effects'][1]['canUndo'])->toBeFalse()
            ->and($seen['options'])->toBe(['repositories' => [], 'people' => []]);

        // Only the newest 10 runs carry what their script printed and what they did to memory.
        $version = $automation->memoryVersions()->where('repository', 'acme/app')->orderByDesc('number')->value('id');
        $automation->runs()->update(['script_exit_code' => 0, 'script_output' => 'ran', 'memory_version_seen_id' => null, 'memory_version_saved_id' => $version]);
        $runs = BoardRunsData::runs($automation, $this->owner);
        expect(array_column(array_column($runs, 'script'), 'output'))->toBe([...array_fill(0, 10, 'ran'), null])
            ->and(array_column(array_column($runs, 'memory'), 'savedNumber'))->toBe(array_fill(0, 10, 3))
            ->and($runs[10]['memory'])->toBeNull();
    })->call($this);
});

it('keeps private automations and what private threads wrote from other people', function (): void {
    (function (): void {
        $automation = Automation::factory()->active()->create(['is_private' => true, 'created_by_user_id' => $this->owner->id]);

        $this->actingAs(User::factory()->create())->get(route('automations.show', $automation))->assertNotFound();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id]);
        $thread = Thread::factory()->private($this->owner)->create();
        $run = AutomationRun::factory()->result()->create(['automation_id' => $automation->id, 'thread_id' => $thread->id, 'headline' => 'The key leaked']);
        AutomationDraft::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $run->id, 'title' => 'Rotate the leaked key', 'key' => 'rotate-leaked-key', 'payload' => ['what' => 'The key is in the logs.']]);
        AutomationSuggestion::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $run->id, 'why' => 'The logs held a secret.', 'evidence' => 'line 42']);

        $hidden = boardAreaProps($automation, User::factory()->create());
        expect($hidden['drafts'][0])->toMatchArray(['title' => BoardRunsData::HIDDEN_DRAFT, 'why' => null, 'key' => null])
            ->and($hidden['suggestions'][0])->toMatchArray(['why' => 'It came from a private thread you cannot open.', 'evidence' => null])
            ->and($hidden['runs'][0])->toMatchArray(['headline' => null, 'threadId' => null])
            ->and($hidden['runs'][0]['drafts'][0]['title'])->toBe('A draft from a private thread');

        $open = boardAreaProps($automation, $this->owner);
        expect($open['drafts'][0])->toMatchArray(['title' => 'Rotate the leaked key', 'why' => 'The key is in the logs.', 'key' => 'rotate-leaked-key'])
            ->and($open['suggestions'][0])->toMatchArray(['why' => 'The logs held a secret.', 'evidence' => 'line 42'])
            ->and($open['runs'][0])->toMatchArray(['headline' => 'The key leaked', 'threadId' => $thread->public_id]);
    })->call($this);
});

it('shows fresh, paused, asking and built-in automations on the same page', function (): void {
    (function (): void {
        $fresh = AutomationBoardScenario::fresh($this->owner);

        $props = boardAreaProps($fresh, $this->owner);
        expect($props['runs'])->toBe([])
            ->and($props['drafts'])->toBe([])
            ->and($props['effects'])->toBe([])
            ->and($props['versions'])->toHaveCount(1);

        $fresh->forceFill(['is_active' => false, 'paused_reason' => 'Nobody looked at its work for 14 days.'])->save();

        expect(boardAreaProps($fresh, $this->owner)['automation'])->toMatchArray(['isActive' => false, 'pausedReason' => 'Nobody looked at its work for 14 days.']);
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        Repository::factory()->create(['slug' => 'acme/app']);
        $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id, 'repository' => 'acme/app']);
        $asking = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/app', 'asked_at' => now()]);

        $props = boardAreaProps($automation, $this->owner);
        expect($props['runs'][0]['isAsking'])->toBeTrue()->and($props['memory']['lockedBy'])->toBe([]);

        $working = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/app']);

        $props = boardAreaProps($automation, $this->owner);
        expect(array_column($props['runs'], 'isAsking'))->toBe([false, true])
            ->and($props['memory']['lockedBy'])->toBe(['acme/app' => ['runId' => $working->id, 'threadId' => null]]);

        $asking->update(['state' => AutomationRunState::Result]);

        expect(boardAreaProps($automation, $this->owner)['runs'][1]['isAsking'])->toBeFalse();
    })->call($this);

    ($this->nextScenario)();
    (function (): void {
        $automation = AutomationBoardScenario::builtIn();

        $this->actingAs($this->owner)->get(route('automations.show', $automation))
            ->assertInertia(fn (Assert $page) => $page->component('Automations/Show')->where('automation.builtIn.key', 'flaky-test'));

        expect(Automation::query()->count())->toBe(1);
    })->call($this);
});

it('leads to the thread of a run only for a person who can open all its repositories', function (): void {
    askGitHubWhoOpensRepositories();
    $app = Repository::factory()->create(['slug' => 'acme/app']);
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    $outsider = User::factory()->create();
    letOpen($app, RepositoryPermission::Write, $this->owner, $outsider);
    letOpen($secret, RepositoryPermission::Write, $this->owner);
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id, 'repository' => 'acme/app']);
    $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/app']);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'title' => 'Rotate the key', 'automation_key' => 'rotate-key', 'started_by_run_id' => $run->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/app/pull/7', 'pull_request_state' => 'open']);
    ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/secret']);
    $run->update(['thread_id' => $thread->id]);

    $hidden = boardAreaProps($automation, $outsider);
    expect($hidden['runs'][0]['threads'][0])->toMatchArray(['id' => null, 'title' => null, 'key' => null, 'pullRequest' => null])
        ->and($hidden['memory']['lockedBy']['acme/app'])->toBe(['runId' => $run->id, 'threadId' => null]);

    $open = boardAreaProps($automation, $this->owner);
    expect($open['runs'][0]['threads'][0])->toMatchArray(['id' => $thread->public_id, 'title' => 'Rotate the key', 'key' => 'rotate-key', 'pullRequest' => ['number' => 7, 'url' => 'https://github.com/acme/app/pull/7', 'state' => 'open']])
        ->and($open['memory']['lockedBy']['acme/app'])->toBe(['runId' => $run->id, 'threadId' => $thread->public_id]);
});
