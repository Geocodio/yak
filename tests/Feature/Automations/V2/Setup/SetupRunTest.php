<?php

use App\Ai\Agents\AutomationDraftAgent;
use App\DataTransferObjects\YakToolCall;
use App\Enums\ConnectionAccess;
use App\Enums\GitHubVisibility;
use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationInventory;
use App\Services\Automations\AutomationVersions;
use App\Services\McpServerReader;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->person = User::factory()->create();
    $this->admin = User::factory()->create(['is_admin' => true]);
    ClaudeAccount::factory()->system()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/api']);
    Connection::factory()->create(['slug' => 'tracker', 'name' => 'Tracker', 'tools' => [
        ['name' => 'list_issues', 'description' => 'List', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'create_issue', 'description' => 'Create', 'inputSchema' => []],
    ]]);
    $this->setup = fn (?User $person = null): Thread => Thread::factory()->create(['owner_user_id' => ($person ?? $this->person)->id, 'created_by_user_id' => ($person ?? $this->person)->id, 'is_automation_setup' => true]);
    $this->propose = fn (Thread $thread, array $input) => app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'propose_automation', [
        'name' => 'Slow CI', 'what' => 'Find the slowest job.', 'trigger' => 'time', 'schedule' => ['every' => 'week', 'at' => '07:00', 'days_of_week' => [1]], 'timezone' => 'UTC', ...$input,
    ]));
});

it('starts a read-only research thread that proposes, without an outside call', function () {
    $response = $this->actingAs($this->person)->post(route('automations.setup.store'), ['description' => 'CI takes too long', 'repository' => 'acme/app']);
    $thread = Thread::query()->withoutGlobalScopes()->sole();

    $response->assertRedirect(route('threads.show', $thread));

    expect($thread->is_automation_setup)->toBeTrue()
        ->and($thread->repo)->toBe('acme/app')
        ->and($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and($thread->owner_user_id)->toBe($this->person->id)
        ->and($thread->tasks()->sole()->mode)->toBe(TaskMode::Research)
        ->and($thread->tasks()->sole()->description)->toContain('CI takes too long')->toContain('acme/api, acme/app')->toContain('You only read')
        ->and(Automation::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('falls back to the one-shot draft when a setup run cannot start', function () {
    ClaudeAccount::query()->delete();
    AutomationDraftAgent::fake([json_encode(['name' => 'Slow CI', 'prompt' => 'Look at CI.', 'trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '08:00']])]);

    $this->actingAs($this->person)->post(route('automations.setup.store'), ['text' => 'CI takes too long'])->assertRedirect(route('automations.index'));

    expect(Automation::query()->sole()->name)->toBe('Slow CI')
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0);
});

it('needs a description', function () {
    $this->actingAs($this->person)->post(route('automations.setup.store'), [])->assertSessionHasErrors('description');
});

it('lists what the person may use, never reads MCP servers inline, and caches', function () {
    $this->mock(McpServerReader::class)->shouldNotReceive('all');
    $stranger = User::factory()->create();
    Connection::factory()->create(['slug' => 'secret', 'tools' => [['name' => 'x', 'description' => '', 'inputSchema' => []]], 'access' => ConnectionAccess::Chosen]);

    $inventory = app(AutomationInventory::class);
    $facts = $inventory->for($this->person);

    expect(array_column($facts['repositories'], 'slug'))->toBe(['acme/api', 'acme/app'])
        ->and(array_column($facts['connections'], 'slug'))->toBe(['tracker'])
        ->and($facts['connections'][0]['tools'])->toMatchArray([['name' => 'list_issues', 'kind' => 'read', 'description' => 'List'], ['name' => 'create_issue', 'kind' => 'write', 'description' => 'Create']])
        ->and($inventory->writeToolNames($facts))->toBe(['tracker.create_issue'])
        ->and($facts['is_admin'])->toBeFalse()
        ->and($facts['team']['ceilings'])->toHaveKey('runs_per_day');

    Repository::factory()->create(['slug' => 'acme/new']);

    expect($inventory->for($this->person)['repositories'])->toHaveCount(2)
        ->and($inventory->for($this->person, fresh: true)['repositories'])->toHaveCount(3)
        ->and($inventory->for($stranger)['repositories'])->toHaveCount(3);
});

it('serves the inventory tool to a setup thread only', function () {
    $this->mock(McpServerReader::class)->shouldNotReceive('all');
    $call = new YakToolCall('c1', 'automation_inventory', []);

    $result = app(YakToolRouter::class)->handle(($this->setup)(), $call);
    $plain = app(YakToolRouter::class)->handle(Thread::factory()->create(['owner_user_id' => $this->person->id]), $call);

    expect($result->isError)->toBeFalse()
        ->and(json_decode($result->content, true))->toHaveKeys(['repositories', 'connections', 'mcp_servers', 'team', 'automations'])
        ->and($plain->isError)->toBeTrue();
});

it('refuses writes, spawn_thread and start_thread in a setup thread, with a sentence', function () {
    $thread = ($this->setup)();
    $router = app(YakToolRouter::class);

    foreach (['spawn_thread', 'start_thread'] as $tool) {
        $result = $router->handle($thread, new YakToolCall('c1', $tool, ['name' => 'x']));

        expect($result->isError)->toBeTrue()->and($result->content)->toContain($tool)->toContain('propose_automation');
    }

    $write = $router->handle($thread, new YakToolCall('c2', 'connection_call', ['connection' => 'tracker', 'tool' => 'create_issue', 'arguments' => []]));

    expect($write->isError)->toBeTrue()->and($write->content)->toContain('write_tools_wanted');
});

it('stores a v2 proposal with a value and a reason for each field', function () {
    $result = ($this->propose)(($this->setup)(), [
        'repos' => ['mode' => 'list', 'slugs' => ['acme/app', 'acme/api'], 'reason' => 'The workflows are in both.'],
        'steps' => [['step' => 'ci_timing', 'settings' => ['runs' => 30], 'reason' => 'Same every week.']],
        'outcomes' => [['level' => 'always', 'kind' => 'thread_notes', 'mode' => 'by_itself'], ['level' => 'inside_yak', 'kind' => 'threads', 'mode' => 'draft', 'reason' => 'A person reviews it.']],
        'write_tools_wanted' => [['name' => 'tracker.create_issue', 'reason' => 'To file the finding.']],
        'guardrails' => ['runs_per_day' => 99, 'threads_per_run' => 1, 'start_mode' => 'draft', 'reason' => 'One PR at a time.'],
        'memory' => ['text' => 'Baseline: tests job 9 min on 2026-12-01.', 'reason' => 'Measured today.'],
        'evidence' => [['ref' => '.github/workflows/tests.yml', 'line' => 'Runs pest in parallel.']],
        'trigger_reason' => 'Weekly is enough.',
    ]);
    $automation = Automation::query()->sole();

    expect($result->isError)->toBeFalse()->and($result->content)->toContain('runs_per_day was cut from 99 to 48')
        ->and($automation->is_draft)->toBeTrue()
        ->and($automation->repository)->toBe('acme/app')
        ->and($automation->allowed_writes)->toBe([])
        ->and($automation->proposal['repos'])->toBe(['value' => ['mode' => 'list', 'slugs' => ['acme/app', 'acme/api']], 'reason' => 'The workflows are in both.'])
        ->and($automation->proposal['guardrails']['value'])->toBe(['runs_per_day' => 48, 'threads_per_run' => 1, 'start_mode' => 'draft'])
        ->and($automation->proposal['write_tools_wanted']['value'])->toBe([['name' => 'tracker.create_issue', 'reason' => 'To file the finding.']])
        ->and($automation->proposal['memory'])->toBe(['value' => 'Baseline: tests job 9 min on 2026-12-01.', 'reason' => 'Measured today.'])
        ->and($automation->proposal['trigger']['reason'])->toBe('Weekly is enough.')
        ->and($automation->proposal['evidence']['value'][0]['ref'])->toBe('.github/workflows/tests.yml');
});

it('refuses what the inventory does not allow, with a sentence', function (array $input, string $sentence) {
    $result = ($this->propose)(($this->setup)(), $input);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain($sentence)->and(Automation::query()->count())->toBe(0);
})->with([
    'unknown repository' => [['repos' => ['mode' => 'one', 'slugs' => ['acme/nope']]], 'acme/nope is not an active repository'],
    'all repositories for a person' => [['repos' => ['mode' => 'all']], 'Only an admin'],
    'write tool that does not exist' => [['write_tools_wanted' => [['name' => 'tracker.delete_all', 'reason' => 'x']]], 'tracker.create_issue'],
    'memory over the limit' => [['repos' => ['mode' => 'one', 'slugs' => ['acme/app']], 'memory' => ['text' => str_repeat('a', 8001)]], '8000'],
    'memory without a repository' => [['memory' => ['text' => 'Facts.']], 'Memory is kept for each repository'],
    'outside outcome without a reason' => [['outcomes' => [['level' => 'outside', 'kind' => 'requests', 'mode' => 'draft']]], 'needs a reason'],
    'a kind of work the card cannot hold' => [['outcomes' => [['level' => 'inside_yak', 'kind' => 'close_own_threads', 'mode' => 'draft', 'reason' => 'x']]], 'Use one of: threads'],
]);

it('lets an admin propose every repository', function () {
    $result = ($this->propose)(($this->setup)($this->admin), ['repos' => ['mode' => 'all']]);

    expect($result->isError)->toBeFalse()->and(Automation::query()->sole()->proposal['repos']['value'])->toBe(['mode' => 'all', 'slugs' => []]);
});

it('keeps old drafts working without any of the new fields', function () {
    $result = ($this->propose)(Thread::factory()->create(['owner_user_id' => $this->person->id]), []);

    expect($result->isError)->toBeFalse()->and(Automation::query()->sole()->proposal)->toBeNull();
});

it('refuses to turn on a proposal with a kind of work the card cannot hold', function () {
    $thread = ($this->setup)();
    ($this->propose)($thread, ['outcomes' => [['level' => 'inside_yak', 'kind' => 'threads', 'mode' => 'draft', 'reason' => 'Reviewed.']]]);
    $draft = Automation::query()->sole();
    $proposal = $draft->proposal;
    $proposal['outcomes']['value'][] = ['level' => 'inside_yak', 'kind' => 'close_own_threads', 'mode' => 'by_itself', 'reason' => 'Saved before kinds were checked.'];
    $draft->forceFill(['proposal' => $proposal])->save();

    $this->actingAs($this->person)->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->fresh()->revision()])->assertSessionHasErrors();

    expect($draft->refresh()->is_active)->toBeFalse();
});

it('turns on a proposal for one repository that carries a starting memory', function () {
    $thread = ($this->setup)();
    ($this->propose)($thread, [
        'repo' => 'acme/app',
        'memory' => ['text' => 'Known: lint takes a minute.', 'reason' => 'Measured.'],
    ]);
    $draft = Automation::query()->sole();

    $this->actingAs($this->person)->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->revision()])->assertSessionDoesntHaveErrors()->assertRedirect();

    expect($draft->refresh()->is_active)->toBeTrue()
        ->and(AutomationMemoryVersion::query()->where('automation_id', $draft->id)->pluck('content', 'repository')->all())->toBe(['acme/app' => 'Known: lint takes a minute.']);
});

it('turns on: copies the proposal, saves memory version 1 for each repository, makes version 1 and switches it on', function () {
    $thread = ($this->setup)();
    ($this->propose)($thread, [
        'repos' => ['mode' => 'list', 'slugs' => ['acme/app', 'acme/api'], 'reason' => 'Both.'],
        'steps' => [['step' => 'ci_timing', 'reason' => 'Code.']],
        'outcomes' => [['level' => 'inside_yak', 'kind' => 'threads', 'mode' => 'by_itself', 'reason' => 'Reviewed by a person.']],
        'write_tools_wanted' => [['name' => 'tracker.create_issue', 'reason' => 'To file it.']],
        'guardrails' => ['runs_per_day' => 2, 'start_mode' => 'never', 'reason' => 'Careful.'],
        'memory' => ['text' => 'Known: tests take 9 minutes (2026-12-01).', 'reason' => 'Measured.'],
    ]);
    $draft = Automation::query()->sole();
    Repository::query()->where('slug', 'acme/api')->update(['github_visibility' => GitHubVisibility::Public]);
    $versions = $this->partialMock(AutomationVersions::class);
    // Turning on takes its own snapshot without a note; only the one with the reasons is checked here.
    $versions->shouldReceive('snapshot')->withArgs(fn (Automation $automation, User $actor, ?string $note = null) => $note === null)->passthru();
    $versions->shouldReceive('snapshot')->once()->withArgs(fn (Automation $automation, User $actor, ?string $note = null) => $actor->is($this->person) && str_contains((string) $note, 'Repos: Both.') && str_contains((string) $note, 'To file it.') && str_contains((string) $note, 'Reviewed by a person.'))->andReturnNull();

    $this->actingAs($this->person)->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->revision(), 'allowedWrites' => ['tracker.create_issue']])->assertSessionDoesntHaveErrors()->assertRedirect();
    $automation = $draft->refresh();

    expect($automation->is_active)->toBeTrue()
        ->and($automation->is_draft)->toBeFalse()
        ->and($automation->created_by_user_id)->toBe($this->person->id)
        ->and($automation->repository_mode->value)->toBe('list')
        ->and($automation->repositories)->toBe(['acme/app', 'acme/api'])
        ->and($automation->steps)->toBe([['step' => 'ci_timing', 'settings' => []]])
        ->and($automation->outcomes)->toBe(['threads' => 'by_itself'])
        ->and($automation->guardrails)->toBe(['runs_per_day' => 2])
        ->and($automation->start_mode->value)->toBe('never')
        ->and($automation->allowed_writes)->toBe(['tracker.create_issue'])
        ->and(AutomationMemoryVersion::query()->where('automation_id', $automation->id)->orderBy('repository')->get()->map(fn ($memory) => [$memory->repository, $memory->number, $memory->content])->all())
        ->toBe([['acme/api', 1, 'Known: tests take 9 minutes (2026-12-01).'], ['acme/app', 1, 'Known: tests take 9 minutes (2026-12-01).']])
        ->and(AutomationMemoryVersion::query()->where('automation_id', $automation->id)->orderBy('repository')->get()->map(fn ($memory) => (bool) $memory->is_public)->all())->toBe([true, false]);
});

it('sends the secret address of a proposed call automation to the thread once', function () {
    $thread = ($this->setup)();
    ($this->propose)($thread, ['trigger' => 'call', 'schedule' => null, 'repo' => 'acme/app', 'memory' => ['text' => 'Known: lint takes a minute.', 'reason' => 'Measured.']]);
    $draft = Automation::query()->sole();
    $page = route('threads.show', $thread);

    $this->actingAs($this->person)->from($page)->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->revision()])->assertSessionDoesntHaveErrors()->assertRedirect($page);

    $this->get($page)->assertInertia(fn (Assert $inertia) => $inertia
        ->where('automationCard.isActive', true)
        ->where('flash.callUrl', fn (string $url): bool => hash('sha256', basename($url)) === $draft->refresh()->call_token_hash));
    $this->get($page)->assertInertia(fn (Assert $inertia) => $inertia->missing('flash.callUrl'));
});

it('checks the proposal again at turn on and refuses a stale one', function () {
    ($this->propose)(($this->setup)(), ['repos' => ['mode' => 'one', 'slugs' => ['acme/api']], 'write_tools_wanted' => [['name' => 'tracker.create_issue', 'reason' => 'x']]]);
    $draft = Automation::query()->sole();
    Repository::query()->where('slug', 'acme/api')->update(['is_active' => false]);

    $this->actingAs($this->person)->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->revision()])->assertSessionHasErrors('proposal');

    Repository::query()->where('slug', 'acme/api')->update(['is_active' => true]);

    $this->actingAs($this->person)->post(route('automations.proposal.turn-on', $draft), ['revision' => 'old'])->assertSessionHasErrors('revision');
    $this->actingAs($this->person)->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->revision(), 'allowedWrites' => ['tracker.drop_table']])->assertSessionHasErrors('allowedWrites');

    expect($draft->refresh()->is_draft)->toBeTrue();
});

it('lets only someone who may change the draft turn it on', function () {
    ($this->propose)(($this->setup)(), []);
    $draft = Automation::query()->sole();
    $draft->update(['created_by_user_id' => $this->person->id]);

    $this->actingAs(User::factory()->create())->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->revision()])->assertForbidden();
});
