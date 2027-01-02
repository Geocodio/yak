<?php

use App\Ai\Agents\AutomationDraftAgent;
use App\DataTransferObjects\YakToolCall;
use App\Enums\ConnectionAccess;
use App\Enums\GitHubVisibility;
use App\Enums\TaskMode;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationVersion;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Automations\AutomationInventory;
use App\Services\McpServerReader;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/Helpers.php';

beforeEach(function (): void {
    $this->fresh = fn () => Queue::fake();
    $this->person = User::factory()->create();
    ClaudeAccount::factory()->system()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    Repository::factory()->create(['slug' => 'acme/api']);
    Connection::factory()->create(['slug' => 'tracker', 'name' => 'Tracker', 'tools' => [
        ['name' => 'list_issues', 'description' => 'List', 'inputSchema' => [], 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'create_issue', 'description' => str_repeat('c', 201), 'inputSchema' => []],
    ]]);
    $this->setup = fn (?User $person = null): Thread => Thread::factory()->create(['owner_user_id' => ($person ?? $this->person)->id, 'created_by_user_id' => ($person ?? $this->person)->id, 'is_automation_setup' => true]);
    $this->call = fn (Thread $thread, string $tool, array $input = []) => app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', $tool, $input));
    $this->propose = fn (Thread $thread, array $input = []) => ($this->call)($thread, 'propose_automation', [
        'name' => 'Slow CI', 'what' => 'Find the slowest job.', 'trigger' => 'time', 'schedule' => ['every' => 'week', 'at' => '07:00', 'days_of_week' => [1]], 'timezone' => 'UTC', ...$input,
    ]);
    $this->turnOn = fn (Automation $draft, array $data = []) => $this->actingAs($this->person)->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->fresh()->revision(), ...$data]);
});

it('starts a setup run that only reads, from what the person may use', function (): void {
    runsAreaTogether($this, [
        'starts a read-only research thread that proposes, without an outside call' => function (): void {
            $response = $this->actingAs($this->person)->post(route('automations.setup.store'), ['description' => 'CI takes too long', 'repository' => 'acme/app']);
            $thread = Thread::query()->withoutGlobalScopes()->sole();

            $response->assertRedirect(route('threads.show', $thread));
            expect($thread->only(['is_automation_setup', 'repo', 'visibility', 'owner_user_id', 'title']))->toBe([
                'is_automation_setup' => true, 'repo' => 'acme/app', 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->person->id, 'title' => 'Set up: CI takes too long',
            ])
                ->and($thread->tasks()->sole()->mode)->toBe(TaskMode::Research)
                ->and($thread->tasks()->sole()->description)->toContain('CI takes too long')->toContain('They mentioned the repository acme/app.')
                ->toContain('acme/api, acme/app')->toContain('You only read')->toContain('runs_per_day 48, threads_per_run 10, open_at_once 15')
                ->and(Automation::query()->count())->toBe(0);
            Http::assertNothingSent();
        },
        'keeps the setup run out of a public repository that it was given as a hint' => function (): void {
            Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => GitHubVisibility::Public]);

            $this->actingAs($this->person)->post(route('automations.setup.store'), ['description' => 'CI takes too long', 'repository' => 'acme/app']);

            expect(Thread::query()->withoutGlobalScopes()->sole()->repo)->toBe('workspace');
        },
        'needs a description and a repository that is in use' => [function (array $data, string $field): void {
            Repository::factory()->inactive()->create(['slug' => 'acme/old']);
            Repository::workspace();

            $this->actingAs($this->person)->post(route('automations.setup.store'), $data)->assertSessionHasErrors($field);
        }, [
            'nothing' => [[], 'description'],
            'too long' => [['description' => str_repeat('a', 2001)], 'description'],
            'inactive repository' => [['description' => 'x', 'repository' => 'acme/old'], 'repository'],
            'the workspace' => [['description' => 'x', 'repository' => 'workspace'], 'repository'],
        ]],
        'falls back to the one-shot draft when a setup run cannot start' => function (): void {
            ClaudeAccount::query()->delete();
            AutomationDraftAgent::fake([json_encode(['name' => 'Slow CI', 'prompt' => 'Look at CI.', 'trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '08:00']])]);

            $response = $this->actingAs($this->person)->post(route('automations.setup.store'), ['text' => 'CI takes too long']);
            $draft = Automation::query()->sole();

            $response->assertRedirect(route('automations.index'))->assertSessionHas('draftId', $draft->public_id);
            expect($draft->name)->toBe('Slow CI')->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0);
        },
        'lists what the person may use, never reads MCP servers inline, and keeps it for a minute' => function (): void {
            $this->mock(McpServerReader::class)->shouldNotReceive('all');
            Connection::factory()->create(['slug' => 'secret', 'access' => ConnectionAccess::Chosen]);
            Automation::factory()->active()->create(['name' => 'Team one', 'created_by_user_id' => $this->person->id, 'repository' => 'acme/app']);
            Automation::factory()->active()->create(['name' => 'Theirs', 'created_by_user_id' => User::factory()->create()->id, 'is_private' => true]);
            Automation::factory()->create(['name' => 'A draft', 'created_by_user_id' => $this->person->id]);
            $inventory = app(AutomationInventory::class);

            $facts = $inventory->for($this->person);

            expect(array_column($facts['repositories'], 'slug'))->toBe(['acme/api', 'acme/app'])
                ->and(array_column($facts['connections'], 'slug'))->toBe(['tracker'])
                ->and($facts['connections'][0]['tools'])->toBe([['name' => 'list_issues', 'kind' => 'read', 'description' => 'List'], ['name' => 'create_issue', 'kind' => 'write', 'description' => str_repeat('c', 200)]])
                ->and($inventory->writeToolNames($facts))->toBe(['tracker.create_issue'])
                ->and(array_column($facts['automations'], 'name'))->toBe(['Team one'])
                ->and($facts['is_admin'])->toBeFalse()
                ->and($facts['team']['ceilings'])->toBe(['runs_per_day' => 48, 'threads_per_run' => 10, 'open_at_once' => 15]);

            Repository::factory()->create(['slug' => 'acme/new']);

            expect($inventory->for($this->person)['repositories'])->toHaveCount(2)
                ->and($inventory->for($this->person, fresh: true)['repositories'])->toHaveCount(3);
        },
        'serves the inventory tool to a setup thread only' => function (): void {
            $this->mock(McpServerReader::class)->shouldNotReceive('all');

            $result = ($this->call)(($this->setup)(), 'automation_inventory');
            $plain = ($this->call)(Thread::factory()->create(['owner_user_id' => $this->person->id]), 'automation_inventory');
            $facts = json_decode($result->content, true);

            expect($result->isError)->toBeFalse()
                ->and($facts)->toHaveKeys(['repositories', 'connections', 'mcp_servers', 'team', 'automations'])
                ->and($facts['mcp_servers_state'])->toStartWith('Yak is still reading them.')
                ->and($plain->isError)->toBeTrue()
                ->and($plain->content)->toBe('automation_inventory is only for a conversation that sets up an automation.');
        },
        'names nothing in a handed over setup thread that somebody who reads it may not see' => function (): void {
            [$earlier, $reader] = User::factory()->count(2)->create();
            Connection::factory()->create(['slug' => 'secret', 'name' => 'Secret', 'access' => ConnectionAccess::Chosen])->users()->attach([$this->person->id, $earlier->id]);
            Automation::factory()->active()->create(['name' => 'Shared', 'created_by_user_id' => $this->person->id, 'repository' => 'acme/app']);
            Automation::factory()->active()->create(['name' => 'Private', 'created_by_user_id' => $this->person->id, 'repository' => 'acme/app', 'is_private' => true]);
            $thread = ($this->setup)();
            $thread->update(['visibility' => ThreadVisibility::Private]);
            $named = function () use ($thread): array {
                $facts = json_decode(($this->call)($thread->refresh(), 'automation_inventory')->content, true);

                return [array_column($facts['connections'], 'slug'), array_column($facts['automations'], 'name')];
            };

            expect($named())->toEqualCanonicalizing([['secret', 'tracker'], ['Private', 'Shared']]);

            $thread->update(['former_owner_ids' => [$earlier->id]]);

            expect($named())->toEqualCanonicalizing([['secret', 'tracker'], ['Private', 'Shared']]);

            ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $earlier->id]);

            expect($named())->toEqualCanonicalizing([['secret', 'tracker'], ['Shared']]);

            ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $reader->id]);

            expect($named())->toBe([['tracker'], ['Shared']]);
        },
        'refuses writes and new threads in a setup thread, and only those' => function (): void {
            $thread = ($this->setup)();

            foreach (['spawn_thread', 'start_thread'] as $tool) {
                $result = ($this->call)($thread, $tool, ['name' => 'x']);
                expect($result->isError)->toBeTrue()->and($result->content)->toContain($tool)->toContain('propose_automation');
            }
            $connection = fn (Thread $in, string $tool) => ($this->call)($in, 'connection_call', ['connection' => 'tracker', 'tool' => $tool, 'arguments' => []]);

            expect($connection($thread, 'create_issue')->content)->toContain('write_tools_wanted')
                ->and($connection($thread, 'list_issues')->content)->not->toContain('write_tools_wanted')
                ->and($connection(Thread::factory()->create(), 'create_issue')->content)->not->toContain('write_tools_wanted');
        },
    ]);
});

it('stores a proposal that fits what the person may use', function (): void {
    runsAreaTogether($this, [
        'stores a proposal with a value and a reason for each field' => function (): void {
            $result = ($this->propose)(($this->setup)(), [
                'repos' => ['mode' => 'list', 'slugs' => ['acme/app', 'acme/api'], 'reason' => 'The workflows are in both.'],
                'steps' => [['step' => 'ci_timing', 'settings' => ['runs' => 30], 'reason' => 'Same every week.']],
                'outcomes' => [['level' => 'always', 'kind' => 'thread_notes', 'mode' => 'by_itself'], ['level' => 'inside_yak', 'kind' => 'threads', 'mode' => 'draft', 'reason' => 'A person reviews it.']],
                'write_tools_wanted' => [['name' => 'tracker.create_issue', 'reason' => 'To file the finding.']],
                'guardrails' => ['runs_per_day' => 99, 'threads_per_run' => 1, 'start_mode' => 'draft', 'reason' => 'One PR at a time.'],
                'memory' => ['text' => 'Baseline: tests job 9 min.', 'reason' => 'Measured today.'],
                'evidence' => [['ref' => '.github/workflows/tests.yml', 'line' => 'Runs pest in parallel.']],
                'trigger_reason' => 'Weekly is enough.',
            ]);
            $draft = Automation::query()->sole();

            expect($result->isError)->toBeFalse()->and($result->content)->toContain('runs_per_day was cut from 99 to 48')
                ->and($draft->only(['is_draft', 'repository', 'allowed_writes']))->toBe(['is_draft' => true, 'repository' => 'acme/app', 'allowed_writes' => []])
                ->and($draft->proposal['repos'])->toBe(['value' => ['mode' => 'list', 'slugs' => ['acme/app', 'acme/api']], 'reason' => 'The workflows are in both.'])
                ->and($draft->proposal['steps']['value'])->toBe([['step' => 'ci_timing', 'settings' => ['runs' => 30], 'reason' => 'Same every week.']])
                ->and($draft->proposal['outcomes']['value'][1])->toBe(['level' => 'inside_yak', 'kind' => 'threads', 'mode' => 'draft', 'reason' => 'A person reviews it.'])
                ->and($draft->proposal['guardrails']['value'])->toBe(['runs_per_day' => 48, 'threads_per_run' => 1, 'start_mode' => 'draft'])
                ->and($draft->proposal['write_tools_wanted']['value'])->toBe([['name' => 'tracker.create_issue', 'reason' => 'To file the finding.']])
                ->and($draft->proposal['memory'])->toBe(['value' => 'Baseline: tests job 9 min.', 'reason' => 'Measured today.'])
                ->and($draft->proposal['trigger']['reason'])->toBe('Weekly is enough.')
                ->and($draft->proposal['evidence']['value'])->toBe([['ref' => '.github/workflows/tests.yml', 'line' => 'Runs pest in parallel.']]);
        },
        'refuses what the inventory or the card does not allow, and stores nothing' => function (): void {
            $thread = ($this->setup)();
            $cases = [
                'acme/nope is not an active repository' => ['repos' => ['mode' => 'one', 'slugs' => ['acme/nope']]],
                'Only an admin' => ['repos' => ['mode' => 'all']],
                'tracker.create_issue' => ['write_tools_wanted' => [['name' => 'tracker.delete_all', 'reason' => 'x']]],
                'needs a reason' => ['outcomes' => [['level' => 'outside', 'kind' => 'requests', 'mode' => 'draft']]],
                'Use one of: threads' => ['outcomes' => [['level' => 'inside_yak', 'kind' => 'close_own_threads', 'mode' => 'draft', 'reason' => 'x']]],
            ];

            foreach ($cases as $sentence => $input) {
                $result = ($this->propose)($thread, $input);

                expect($result->isError)->toBeTrue()->and($result->content)->toContain($sentence);
            }

            expect(Automation::query()->count())->toBe(0);
        },
        'lets an admin propose every repository' => function (): void {
            ($this->propose)(($this->setup)(User::factory()->admin()->create()), ['repos' => ['mode' => 'all']]);

            expect(Automation::query()->sole()->proposal['repos']['value'])->toBe(['mode' => 'all', 'slugs' => []]);
        },
        'keeps drafts working without any of the new fields' => function (): void {
            $result = ($this->propose)(Thread::factory()->create(['owner_user_id' => $this->person->id]));

            expect($result->isError)->toBeFalse()->and(Automation::query()->sole()->proposal)->toBeNull();
        },
    ]);
});

it('turns a proposal on only after checking it again', function (): void {
    runsAreaTogether($this, [
        'turns a draft on: copies the proposal, saves the starting memory and records the reasons' => function (): void {
            ($this->propose)(($this->setup)(), [
                'repos' => ['mode' => 'list', 'slugs' => ['acme/app', 'acme/api'], 'reason' => 'Both.'],
                'steps' => [['step' => 'ci_timing', 'reason' => 'Code.']],
                'outcomes' => [['level' => 'inside_yak', 'kind' => 'threads', 'mode' => 'by_itself', 'reason' => 'Reviewed by a person.']],
                'write_tools_wanted' => [['name' => 'tracker.create_issue', 'reason' => 'To file it.']],
                'guardrails' => ['runs_per_day' => 2, 'start_mode' => 'never', 'reason' => 'Careful.'],
                'memory' => ['text' => 'Known: tests take 9 minutes.', 'reason' => 'Measured.'],
            ]);
            $draft = Automation::query()->sole();
            Repository::query()->where('slug', 'acme/api')->update(['github_visibility' => GitHubVisibility::Public]);

            ($this->turnOn)($draft, ['allowedWrites' => ['tracker.create_issue']])->assertSessionDoesntHaveErrors()->assertRedirect();
            $automation = $draft->refresh();

            expect($automation->only(['is_active', 'is_draft', 'created_by_user_id', 'repositories', 'steps', 'outcomes', 'guardrails', 'allowed_writes']))->toBe([
                'is_active' => true, 'is_draft' => false, 'created_by_user_id' => $this->person->id, 'repositories' => ['acme/app', 'acme/api'],
                'steps' => [['step' => 'ci_timing', 'settings' => []]], 'outcomes' => ['threads' => 'by_itself'], 'guardrails' => ['runs_per_day' => 2], 'allowed_writes' => ['tracker.create_issue'],
            ])
                ->and($automation->repository_mode->value)->toBe('list')
                ->and($automation->start_mode->value)->toBe('never')
                ->and(AutomationMemoryVersion::query()->orderBy('repository')->get()->map(fn (AutomationMemoryVersion $memory): array => [$memory->repository, $memory->number, $memory->content, (bool) $memory->is_public, $memory->created_by_user_id, $memory->note])->all())->toBe([
                    ['acme/api', 1, 'Known: tests take 9 minutes.', true, $this->person->id, 'Starting memory from the setup run.'],
                    ['acme/app', 1, 'Known: tests take 9 minutes.', false, $this->person->id, 'Starting memory from the setup run.'],
                ])
                ->and(AutomationVersion::query()->where('automation_id', $automation->id)->pluck('note')->filter()->implode("\n"))->toContain('Repos: Both.')->toContain('To file it.')->toContain('Reviewed by a person.');
        },
        'saves the starting memory of a proposal for one repository' => function (): void {
            ($this->propose)(($this->setup)(), ['repo' => 'acme/app', 'memory' => ['text' => 'Known: lint takes a minute.']]);
            $draft = Automation::query()->sole();

            ($this->turnOn)($draft)->assertSessionDoesntHaveErrors();

            expect($draft->refresh()->is_active)->toBeTrue()
                ->and(AutomationMemoryVersion::query()->pluck('content', 'repository')->all())->toBe(['acme/app' => 'Known: lint takes a minute.']);
        },
        'sends the secret address of a proposed call automation to the thread once' => function (): void {
            $thread = ($this->setup)();
            ($this->propose)($thread, ['trigger' => 'call', 'schedule' => null, 'repo' => 'acme/app']);
            $draft = Automation::query()->sole();
            $page = route('threads.show', $thread);

            $this->from($page);
            ($this->turnOn)($draft)->assertSessionDoesntHaveErrors()->assertRedirect($page);

            $this->get($page)->assertInertia(fn (Assert $inertia) => $inertia
                ->where('automationCard.isActive', true)
                ->where('flash.callUrl', fn (string $url): bool => hash('sha256', basename($url)) === $draft->refresh()->call_token_hash));
            $this->get($page)->assertInertia(fn (Assert $inertia) => $inertia->missing('flash.callUrl'));
        },
        'checks the proposal again at turn on and refuses a stale one' => function (): void {
            ($this->propose)(($this->setup)(), ['repos' => ['mode' => 'one', 'slugs' => ['acme/api']], 'write_tools_wanted' => [['name' => 'tracker.create_issue', 'reason' => 'x']]]);
            $draft = Automation::query()->sole();
            Repository::query()->where('slug', 'acme/api')->update(['is_active' => false]);
            ($this->turnOn)($draft)->assertSessionHasErrors('proposal');
            Repository::query()->where('slug', 'acme/api')->update(['is_active' => true]);

            ($this->turnOn)($draft, ['revision' => 'old'])->assertSessionHasErrors('revision');
            ($this->turnOn)($draft, ['allowedWrites' => ['tracker.drop_table']])->assertSessionHasErrors('allowedWrites');
            // A draft that a thread proposed belongs to nobody, so give it a person before a stranger tries.
            $draft->update(['created_by_user_id' => $this->person->id]);
            $this->actingAs(User::factory()->create())->post(route('automations.proposal.turn-on', $draft), ['revision' => $draft->revision()])->assertForbidden();
            expect($draft->refresh()->is_draft)->toBeTrue();

            $draft->forceFill(['is_draft' => false])->save();
            ($this->turnOn)($draft)->assertSessionHasErrors(['proposal' => 'This automation is on already. Change it on its page.']);
        },
        'dismisses the card and the older drafts behind it, for who may open the thread' => function (): void {
            $thread = ($this->setup)();
            $thread->forceFill(['visibility' => ThreadVisibility::Private])->save();
            ($this->propose)($thread);
            ($this->propose)($thread, ['name' => 'Slow CI, again']);
            ($this->propose)(($this->setup)(), ['name' => 'Of another thread']);
            $draft = Automation::query()->firstWhere('name', 'Slow CI, again');
            $revision = $thread->fresh()->page_revision;

            $this->actingAs(User::factory()->create())->delete(route('automations.proposal.dismiss', $draft), ['revision' => $draft->revision()])->assertForbidden();
            expect(Automation::query()->count())->toBe(3);

            $this->actingAs($this->person)->from(route('threads.show', $thread))->delete(route('automations.proposal.dismiss', $draft), ['revision' => $draft->revision()])
                ->assertRedirect(route('threads.show', $thread))->assertSessionHas('success');

            expect(Automation::query()->pluck('name')->all())->toBe(['Of another thread'])
                ->and($thread->fresh()->page_revision)->toBe($revision + 1);
        },
        'does not dismiss a draft that Yak drew again since the person looked' => function (): void {
            $thread = ($this->setup)();
            ($this->propose)($thread);
            $draft = Automation::query()->sole();
            $seen = $draft->revision();
            ($this->propose)($thread, ['what' => 'Find the slowest test.']);

            $this->actingAs($this->person)->delete(route('automations.proposal.dismiss', $draft), ['revision' => $seen])->assertSessionHasErrors(['revision' => 'This draft changed. Look at it again.']);

            expect($draft->fresh()->prompt)->toBe('Find the slowest test.');
        },
        'does not dismiss or turn on a draft when only what it proposes was drawn again' => function (): void {
            $thread = ($this->setup)();
            ($this->propose)($thread, ['guardrails' => ['threads_per_run' => 1, 'reason' => 'One at a time.']]);
            $draft = Automation::query()->sole();
            $seen = $draft->revision();
            ($this->propose)($thread, ['guardrails' => ['threads_per_run' => 2, 'reason' => 'Two at a time.']]);

            $this->actingAs($this->person)->delete(route('automations.proposal.dismiss', $draft), ['revision' => $seen])->assertSessionHasErrors('revision');
            ($this->turnOn)($draft, ['revision' => $seen])->assertSessionHasErrors('revision');

            expect($draft->fresh()->is_draft)->toBeTrue();
        },
        'does not dismiss an automation that somebody turned on' => function (): void {
            ($this->propose)(($this->setup)());
            $draft = Automation::query()->sole();
            $draft->forceFill(['is_draft' => false, 'is_active' => true, 'created_by_user_id' => $this->person->id])->save();

            $this->actingAs($this->person)->delete(route('automations.proposal.dismiss', $draft), ['revision' => $draft->revision()])->assertSessionHasErrors('proposal');

            expect($draft->fresh())->not->toBeNull();
        },
        'refuses to turn on a stored proposal with a kind of work the card cannot hold' => function (): void {
            ($this->propose)(($this->setup)(), ['outcomes' => [['level' => 'inside_yak', 'kind' => 'threads', 'mode' => 'draft', 'reason' => 'Reviewed.']]]);
            $draft = Automation::query()->sole();
            $proposal = $draft->proposal;
            $proposal['outcomes']['value'][] = ['level' => 'inside_yak', 'kind' => 'close_own_threads', 'mode' => 'by_itself', 'reason' => 'Saved before kinds were checked.'];
            $draft->forceFill(['proposal' => $proposal])->save();

            ($this->turnOn)($draft)->assertSessionHasErrors();

            expect($draft->refresh()->is_active)->toBeFalse();
        },
    ]);
});
