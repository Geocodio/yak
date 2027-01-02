<?php

use App\Channels\GitHub\AppService;
use App\Enums\AutomationEffectKind;
use App\Enums\AutomationEventKind;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Enums\RepositoryMode;
use App\Enums\RepositoryPermission;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationEffect;
use App\Models\AutomationEvent;
use App\Models\AutomationFollowUp;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\AutomationVersion;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationEventDrain;
use App\Services\Automations\AutomationEvents;
use App\Services\Automations\AutomationFollowUps;
use App\Services\Automations\AutomationHandOff;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\Guardrails;
use App\Services\Automations\Tools\AutomationInventoryHandler;
use App\Services\Automations\Tools\ProposeAutomationHandler;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function (): void {
    Queue::fake();
    askGitHubWhoOpensRepositories();
    $this->jane = User::factory()->withGitHub(101, 'jane')->create();
    $this->priya = User::factory()->withGitHub(102, 'priya')->create();
    $this->shared = ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->open = Repository::factory()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    $this->secret = Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    letOpen($this->open, RepositoryPermission::Write, $this->jane, $this->priya);
    letOpen($this->secret, RepositoryPermission::Write, $this->jane);
    $this->automation = fn (User $maker, array $more = []): Automation => Automation::factory()->active()->time()->create([
        'name' => 'Weekly report', 'created_by_user_id' => $maker->id, 'is_private' => false, 'claude_account_id' => $this->shared->id, ...$more,
    ]);
    $this->failToRead = function (Repository $repository): void {
        config(['yak.channels.github.installation_id' => 42]);
        $this->mock(AppService::class)->shouldReceive('repositoryCollaborators')->andThrow(new RuntimeException('GitHub said no'));
        askGitHubWhoOpensRepositories();
        expect(fn () => app(RepositoryPeople::class)->sync($repository))->toThrow(RuntimeException::class);
    };
    $this->namesOf = function (User $viewer): array {
        $names = [];
        $this->actingAs($viewer)->get(route('automations.index'))->assertInertia(function (Assert $page) use (&$names): Assert {
            $names = array_column($page->toArray()['props']['automations'], 'name');

            return $page;
        });

        return $names;
    };
});

it('shows, saves and runs an automation only for the repositories that its people can open', function () {
    accessAreaScenarios([
        'hides an automation that names a repository the person cannot open, except from its maker' => function (): void {
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open', 'acme/secret']]);

            expect(($this->namesOf)($this->jane))->toBe(['Weekly report'])
                ->and(($this->namesOf)($this->priya))->toBe([]);

            $this->actingAs($this->priya)->get(route('automations.show', $automation))->assertNotFound();
            $this->actingAs($this->priya)->getJson(route('automations.runs', $automation))->assertNotFound();
            $this->actingAs($this->priya)->patch(route('automations.update', $automation), ['name' => 'Mine'])->assertForbidden();
            $this->actingAs($this->priya)->post(route('automations.toggle', $automation), ['on' => false])->assertForbidden();
            $this->actingAs($this->jane)->get(route('automations.show', $automation))->assertOk();
        },
        'keeps an automation for all repositories visible and leaves out what the viewer cannot open' => function (): void {
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::All]);
            AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open', 'state' => AutomationRunState::Quiet]);
            $hidden = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/secret', 'state' => AutomationRunState::Quiet]);
            AutomationMemoryVersion::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/secret', 'content' => 'secret notes']);
            $runsOf = fn (User $viewer): array => $this->actingAs($viewer)->getJson(route('automations.runs', $automation))->json('runs.*.id');

            expect(($this->namesOf)($this->priya))->toBe(['Weekly report'])
                ->and($runsOf($this->priya))->toHaveCount(1)->not->toContain($hidden->id)
                ->and($runsOf($this->jane))->toHaveCount(2);

            $page = $this->actingAs($this->priya)->get(route('automations.show', $automation));
            $page->assertOk();

            $memoryOfJane = $this->actingAs($this->jane)->get(route('automations.show', $automation))->inertiaProps('memory');
            expect(json_encode($memoryOfJane, JSON_UNESCAPED_SLASHES))->toContain('acme/secret')->toContain('secret notes')
                ->and(json_encode($page->inertiaProps('memory'), JSON_UNESCAPED_SLASHES))->not->toContain('acme/secret')->not->toContain('secret notes');
            $this->actingAs($this->priya)->getJson(route('automations.memory.show', [$automation, 'acme/secret']))->assertNotFound();
        },
        'refuses to save a card that names a repository the editor cannot open' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open']]);

            $this->actingAs($this->priya)->patch(route('automations.update', $automation), ['repository_mode' => 'list', 'repositories' => ['acme/open', 'acme/secret']])->assertSessionHasErrors('repositories');
            $this->actingAs($this->priya)->patch(route('automations.update', $automation), ['repository' => 'acme/secret'])->assertSessionHasErrors('repository');

            expect($automation->refresh()->repositories)->toBe(['acme/open']);
        },
        'runs with the access of the person it acts for' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/secret', 'acme/open']]);

            $runs = app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Time);

            // A repository that the card names is not left out silently: its run says why it did not start.
            expect(array_map(fn (AutomationRun $run): array => [$run->repository, $run->state === AutomationRunState::Skipped], $runs))->toBe([[null, true], ['acme/open', false]])
                ->and($runs[0]->headline)->toBe('The person it acts for cannot open the repository of this run on GitHub.');

            $skipped = app(AutomationRunner::class)->start($automation, AutomationRunReason::Time, repository: 'acme/secret');

            expect($skipped->state)->toBe(AutomationRunState::Skipped)->and($skipped->headline)->not->toContain('acme/secret');
        },
        'starts every repository of the person for an automation on all repositories, and keeps built-ins whole' => function (): void {
            $all = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All]);
            $builtIn = Automation::factory()->active()->time()->create(['created_by_user_id' => null, 'repository_mode' => RepositoryMode::All, 'claude_account_id' => $this->shared->id]);

            $own = app(AutomationRunner::class)->startFor($all, AutomationRunReason::Time);

            expect(array_map(fn (AutomationRun $run): ?string => $run->repository, $own))->toBe(['acme/open'])
                ->and(app(AutomationAccess::class)->actorCanOpen($builtIn, 'acme/secret'))->toBeTrue();
        },
        'counts only the runs that the person of the digest can open' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All, 'tell_user_ids' => [$this->priya->id]]);
            AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open', 'state' => AutomationRunState::Failed, 'headline' => 'open failed', 'created_at' => now()]);
            AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/secret', 'state' => AutomationRunState::Failed, 'headline' => 'secret failed', 'created_at' => now()]);

            expect(app(AutomationDigest::class)->build($this->priya, now()->subDay())['failed'])->toBe([$automation->name => 1]);
        },
        'keeps closed repositories out of the versions of an automation' => function (): void {
            $this->jane->forceFill(['is_admin' => true])->save();
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::All]);
            $versions = app(AutomationVersions::class);
            $versions->save($automation, ['repository_notes' => ['acme/open' => 'Open note']], $this->jane);
            $versions->save($automation, ['repository_notes' => ['acme/open' => 'Other note', 'acme/secret' => 'Hidden note']], $this->jane);
            $read = fn (User $viewer): string => json_encode([
                $this->actingAs($viewer)->getJson(route('automations.versions.index', $automation))->assertOk()->json(),
                $this->actingAs($viewer)->get(route('automations.show', $automation))->assertOk()->inertiaProps('versions'),
            ], JSON_UNESCAPED_SLASHES);

            expect($read($this->jane))->toContain('acme/secret')->toContain('Hidden note')
                ->and($read($this->priya))->toContain('Other note')->not->toContain('acme/secret')->not->toContain('Hidden note');
        },
        'tries an automation for all repositories in one that its maker can open' => function (): void {
            // The first one by name is closed for the maker.
            Repository::factory()->create(['slug' => 'acme/aaa']);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All]);

            expect(app(AutomationRunner::class)->tryRepository($automation))->toBe('acme/open');
        },
        'records one skipped run when the maker can open no repository' => function (): void {
            $sam = User::factory()->create();
            $automation = ($this->automation)($sam, ['repository_mode' => RepositoryMode::All]);

            $runs = app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Check, incidentKey: 'check', reading: 5.0);

            expect($runs)->toHaveCount(1)
                ->and($runs[0]->state)->toBe(AutomationRunState::Skipped)
                ->and($runs[0]->headline)->toBe('The person it acts for can open no repository on GitHub.')
                ->and($runs[0]->repository)->toBeNull();
        },
    ], [$this->jane, $this->priya, $this->shared, $this->open, $this->secret], function (): void {
        app()->forgetInstance(AppService::class);
        askGitHubWhoOpensRepositories();
    });
});

it('hides what a run in a closed repository left behind, and keeps closed repositories in the list of an automation', function () {
    accessAreaScenarios([
        'keeps what a run in a closed repository left behind off the page, and out of reach' => function (): void {
            $this->priya->forceFill(['is_admin' => true])->save();
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::All]);
            $closed = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/secret', 'state' => AutomationRunState::Quiet]);
            $open = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open', 'state' => AutomationRunState::Quiet]);
            $of = fn (AutomationRun $run): array => ['automation_id' => $automation->id, 'automation_run_id' => $run->id];
            $draft = AutomationDraft::factory()->create([...$of($closed), 'title' => 'Closed draft']);
            // Its run worked in an open repository, but the thread would start in the closed one.
            $draftElsewhere = AutomationDraft::factory()->create([...$of($open), 'title' => 'Closed target', 'payload' => ['what' => 'Closed work', 'repo' => 'acme/secret']]);
            AutomationDraft::factory()->create([...$of($open), 'title' => 'Open draft', 'payload' => ['what' => 'Open work', 'repo' => 'acme/open']]);
            $suggestion = AutomationSuggestion::factory()->create([...$of($closed), 'why' => 'Closed reason']);
            AutomationSuggestion::factory()->create([...$of($open), 'why' => 'Open reason']);
            $effect = AutomationEffect::factory()->undoable()->create([...$of($closed), 'subject_ref' => 'closedref']);
            $openEffect = AutomationEffect::factory()->undoable()->create([...$of($open), 'subject_ref' => 'openref']);
            $effects = fn (User $viewer): array => array_column($this->actingAs($viewer)->get(route('automations.show', $automation))->inertiaProps('effects'), 'id');
            $page = fn (User $viewer): string => json_encode([...$this->actingAs($viewer)->get(route('automations.show', $automation))->assertOk()->inertiaProps(), 'list' => $this->actingAs($viewer)->get(route('automations.index'))->inertiaProps()], JSON_UNESCAPED_SLASHES);

            expect($page($this->jane))->toContain('Closed draft')->toContain('Closed target')->toContain('Closed reason')
                ->and($page($this->priya))->toContain('Open draft')->toContain('Open reason')
                ->not->toContain('Closed draft')->not->toContain('Closed target')->not->toContain('Closed work')->not->toContain('Closed reason')
                ->and($effects($this->jane))->toHaveCount(2)
                ->and($effects($this->priya))->toBe([$openEffect->id]);

            $this->actingAs($this->priya);
            $this->post(route('automations.effects.undo', [$automation, $effect]))->assertNotFound();
            $this->post(route('automations.suggestions.accept', [$automation, $suggestion]))->assertNotFound();
            $this->post(route('automations.suggestions.dismiss', [$automation, $suggestion]))->assertNotFound();

            foreach ([$draft, $draftElsewhere] as $hidden) {
                $this->post(route('automations.drafts.start', [$automation, $hidden]))->assertNotFound();
                $this->post(route('automations.drafts.skip', [$automation, $hidden]))->assertNotFound();
            }
        },
        'leaves a draft for a closed repository out of the count of what needs a person' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All, 'tell_user_ids' => [$this->priya->id]]);
            AutomationDraft::factory()->create(['automation_id' => $automation->id, 'title' => 'Closed target', 'payload' => ['what' => 'Closed work', 'repo' => 'acme/secret']]);
            expect(app(AutomationDigest::class)->needsYouCount($this->priya))->toBe(0);

            AutomationDraft::factory()->create(['automation_id' => $automation->id, 'title' => 'Open target', 'payload' => ['what' => 'Open work', 'repo' => 'acme/open']]);

            expect(app(AutomationDigest::class)->needsYouCount($this->priya))->toBe(1);
        },
        'keeps a listed repository that its maker cannot open now when they change the list' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/secret', 'acme/open']]);
            $more = Repository::factory()->create(['slug' => 'acme/more']);
            letOpen($more, RepositoryPermission::Write, $this->priya);

            $this->actingAs($this->priya)->patch(route('automations.update', $automation), ['repository_mode' => 'list', 'repositories' => ['acme/more']])->assertSessionHasNoErrors();

            expect($automation->refresh()->repositories)->toBe(['acme/more', 'acme/secret']);
        },
        'drops a listed repository that Yak no longer has' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/gone', 'acme/open'], 'repository_notes' => ['acme/gone' => 'Old note']]);
            letOpen(Repository::factory()->create(['slug' => 'acme/more']), RepositoryPermission::Write, $this->priya);

            app(AutomationVersions::class)->save($automation, ['repositories' => ['acme/more'], 'repository_notes' => []], $this->priya);

            expect($automation->refresh()->repositories)->toBe(['acme/more'])->and($automation->repository_notes ?? [])->toBe([]);
        },
    ], [$this->jane, $this->priya, $this->shared, $this->open, $this->secret], function (): void {
        app()->forgetInstance(AppService::class);
        askGitHubWhoOpensRepositories();
    });
});

it('hides suggestions about a closed repository, and lets nobody undo an effect in it', function () {
    accessAreaScenarios([
        'hides a suggested repository and what a run wrote about a version from who cannot open the repository' => function (): void {
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::All]);
            $closed = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/secret']);
            AutomationSuggestion::factory()->create(['automation_id' => $automation->id, 'setting' => 'repositories', 'from' => ['acme/secret'], 'to' => ['acme/open', 'acme/secret']]);
            AutomationVersion::factory()->create(['automation_id' => $automation->id, 'number' => 50, 'note' => 'Found it in payroll', 'source_run_id' => $closed->id]);
            $notes = fn (User $viewer): array => array_column($this->actingAs($viewer)->getJson(route('automations.versions.index', $automation))->assertOk()->json('versions'), 'note');
            $page = fn (User $viewer) => $this->actingAs($viewer)->get(route('automations.show', $automation))->assertOk();

            expect($page($this->jane)->inertiaProps('suggestions.0.to'))->toBe(['acme/open', 'acme/secret'])
                ->and($page($this->priya)->inertiaProps('suggestions.0.to'))->toBe(['acme/open'])
                ->and($page($this->jane)->inertiaProps('suggestions.0.from'))->toBe(['acme/secret'])
                ->and($page($this->priya)->inertiaProps('suggestions.0.from'))->toBe([])
                ->and($notes($this->jane))->toContain('Found it in payroll')
                ->and($notes($this->priya))->not->toContain('Found it in payroll')
                ->and(array_column($page($this->jane)->inertiaProps('versions'), 'note'))->toContain('Found it in payroll')
                ->and(array_column($page($this->priya)->inertiaProps('versions'), 'note'))->not->toContain('Found it in payroll');
        },
        ...accessAreaRows('lets nobody undo an effect in a repository that they cannot open', [
            'a thread' => [fn (): array => ['subject_type' => 'thread', 'subject_ref' => Thread::factory()->create(['repo' => 'acme/secret'])->public_id]],
            'a pull request' => [fn (): array => ['kind' => AutomationEffectKind::PullRequestOpened, 'subject_type' => 'pull_request', 'subject_ref' => 'https://github.com/acme/secret/pull/7']],
        ], function (Closure $effect): void {
            $this->priya->forceFill(['is_admin' => true])->save();
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::All]);
            $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open']);
            $effect = AutomationEffect::factory()->undoable()->create(['automation_id' => $automation->id, 'automation_run_id' => $run->id, ...$effect()]);
            $shown = fn (User $viewer): array => array_column($this->actingAs($viewer)->get(route('automations.show', $automation))->inertiaProps('effects'), 'id');

            expect($shown($this->jane))->toBe([$effect->id])->and($shown($this->priya))->toBe([]);
            $this->actingAs($this->priya)->post(route('automations.effects.undo', [$automation, $effect]))->assertNotFound();
            $this->actingAs($this->jane)->post(route('automations.effects.undo', [$automation, $effect]))->assertRedirect();
        }),
    ], [$this->jane, $this->priya, $this->shared, $this->open, $this->secret], function (): void {
        app()->forgetInstance(AppService::class);
        askGitHubWhoOpensRepositories();
    });
});

it('waits until Yak has read who can open the repository of a run', function () {
    accessAreaScenarios([
        'waits with a run and a follow-up until Yak has read who can open the repository' => function (): void {
            $this->open->update(['people_read_at' => null]);
            $this->secret->update(['people_read_at' => null]);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open'], 'next_run_at' => now()->subMinute()]);
            $all = ($this->automation)($this->priya, ['name' => 'Everywhere', 'repository_mode' => RepositoryMode::All, 'next_run_at' => now()->subMinute()]);
            $followUp = AutomationFollowUp::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open', 'due_at' => now()->subMinute()]);
            $work = function (): void {
                app()->forgetScopedInstances();
                $this->artisan('yak:run-automations')->assertSuccessful();
                app(AutomationFollowUps::class)->startDue();
            };

            $work();
            expect(AutomationRun::query()->count())->toBe(0)->and($followUp->fresh()->started_at)->toBeNull();

            $this->open->update(['people_read_at' => now()]);
            $work();

            // The second repository is read any minute now, and its run would be lost.
            expect($all->runs()->count())->toBe(0)->and($automation->runs()->count())->toBeGreaterThan(0);

            ($this->failToRead)($this->secret);
            $work();

            // GitHub does not let Yak read it, so it holds nobody back who can work in the first.
            expect($all->runs()->pluck('repository')->all())->toBe(['acme/open'])
                ->and($automation->runs()->pluck('repository')->unique()->all())->toBe(['acme/open'])
                ->and(AutomationRun::query()->where('state', AutomationRunState::Skipped)->where('headline', 'like', '%GitHub%')->count())->toBe(0);
        },
        'waits for a listed repository that is read any minute, so that its run is not lost' => function (): void {
            $this->secret->update(['people_read_at' => null]);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open', 'acme/secret'], 'next_run_at' => now()->subMinute()]);

            $this->artisan('yak:run-automations')->assertSuccessful();
            expect($automation->runs()->count())->toBe(0);

            letOpen($this->secret, RepositoryPermission::Read, $this->priya);
            app()->forgetScopedInstances();
            $this->artisan('yak:run-automations')->assertSuccessful();

            expect($automation->runs()->orderBy('repository')->pluck('repository')->all())->toBe(['acme/open', 'acme/secret']);
        },
        'does not wait for a repository whose read the queue stopped' => function (): void {
            $this->secret->update(['people_read_at' => null]);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All]);
            expect(app(AutomationRunner::class)->waitsForGitHub($automation))->toBeTrue();

            (new SyncRepositoryPeopleJob($this->secret->id))->failed(new TimeoutExceededException);

            expect(app(AutomationRunner::class)->waitsForGitHub($automation))->toBeFalse();
        },
        'asks once which repositories are unread, however many the person cannot open' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All]);
            $queries = function () use ($automation): int {
                app(RepositoryPeople::class)->forget();
                DB::flushQueryLog();
                DB::enableQueryLog();
                app(AutomationRunner::class)->waitsForGitHub($automation);
                DB::disableQueryLog();

                return count(DB::getQueryLog());
            };
            $queries();
            $few = $queries();
            Repository::factory()->count(5)->create(['people_read_at' => now()]);

            expect($queries())->toBe($few);
        },
        'keeps a follow-up in an unread repository while its automation can work in another one' => function (): void {
            $this->secret->update(['people_read_at' => null]);
            ($this->failToRead)($this->secret);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open', 'acme/secret']]);
            $followUp = AutomationFollowUp::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/secret', 'due_at' => now()->subMinute()]);

            app(AutomationFollowUps::class)->startDue();

            expect($followUp->fresh()->started_at)->toBeNull()->and($automation->runs()->count())->toBe(0);
        },
        'starts in the listed repositories that its maker can open, whatever GitHub does not let Yak read' => function (): void {
            $this->secret->update(['people_read_at' => null]);
            ($this->failToRead)($this->secret);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open', 'acme/secret'], 'next_run_at' => now()->subMinute()]);

            $this->artisan('yak:run-automations')->assertSuccessful();

            expect($automation->runs()->where('state', '!=', AutomationRunState::Skipped)->pluck('repository')->all())->toBe(['acme/open'])
                ->and($automation->runs()->where('state', AutomationRunState::Skipped)->sole()->headline)->toBe('Yak could not read on GitHub yet which repositories the person it acts for can open.');
        },
        'asks a caller to try again while Yak has not read who can open the repository' => function (): void {
            $this->open->update(['people_read_at' => null]);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open'], 'trigger' => AutomationTrigger::Call, 'call_token_hash' => hash('sha256', 'the-token')]);

            $this->postJson(route('webhooks.automations', 'the-token'))->assertStatus(503)->assertHeader('Retry-After', '60');
            expect($automation->runs()->count())->toBe(0);

            // GitHub does not let Yak read it: the owner finds the reason in the runs.
            ($this->failToRead)($this->open);
            $this->postJson(route('webhooks.automations', 'the-token'))->assertStatus(202)->assertJson(['state' => 'skipped']);
            expect($automation->runs()->sole()->headline)->toBe('Yak could not read on GitHub yet which repositories the person it acts for can open.');

            $this->open->update(['people_read_at' => now()]);
            app()->forgetScopedInstances();
            $this->postJson(route('webhooks.automations', 'the-token'))->assertStatus(202);
        },
        'gives a follow-up up after a day without an answer from GitHub' => function (): void {
            $this->open->update(['people_read_at' => null]);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open']]);
            $followUp = AutomationFollowUp::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open', 'due_at' => now()]);

            $this->travel(23)->hours();
            app(AutomationFollowUps::class)->startDue();
            expect($followUp->fresh()->started_at)->toBeNull();

            $this->travel(2)->hours();
            app(AutomationFollowUps::class)->startDue();
            expect($followUp->fresh()->started_at)->not->toBeNull()
                ->and($automation->runs()->sole()->state)->toBe(AutomationRunState::Skipped);
        },
    ], [$this->jane, $this->priya, $this->shared, $this->open, $this->secret], function (): void {
        app()->forgetInstance(AppService::class);
        askGitHubWhoOpensRepositories();
    });
});

it('keeps private threads, events and conversations from the people who cannot open them', function () {
    accessAreaScenarios([
        'names a private thread that a run started only to people who can see it' => function (): void {
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::All]);
            $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open']);
            $private = Thread::factory()->private($this->jane)->create(['repo' => 'acme/open']);
            AutomationEffect::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $run->id, 'subject_type' => 'thread', 'subject_ref' => $private->public_id, 'detail' => ['summary' => 'Private words']]);
            $effect = fn (User $viewer): array => $this->actingAs($viewer)->get(route('automations.show', $automation))->assertOk()->inertiaProps('effects.0');

            expect($effect($this->jane))->subject->toBe($private->public_id)->summary->toBe('Private words')
                ->and($effect($this->priya))->subject->toBeNull()->summary->toBeNull();
        },
        'hides what a run in a private thread wrote about a version' => function (): void {
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::All]);
            $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open', 'thread_id' => Thread::factory()->private($this->jane)->create(['repo' => 'acme/open'])->id]);
            AutomationVersion::factory()->create(['automation_id' => $automation->id, 'number' => 50, 'note' => 'From a private thread', 'source_run_id' => $run->id]);
            $notes = fn (User $viewer): array => array_column($this->actingAs($viewer)->getJson(route('automations.versions.index', $automation))->assertOk()->json('versions'), 'note');

            expect($notes($this->jane))->toContain('From a private thread')
                ->and($notes($this->priya))->not->toContain('From a private thread');
        },
        'checks the effects of an automation with the same queries, however many there are' => function (): void {
            $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::All]);
            $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open']);
            $add = fn (int $count) => AutomationEffect::factory()->count($count)->sequence(fn ($sequence): array => ['subject_ref' => "https://github.com/acme/open/pull/{$sequence->index}"])->create(['automation_id' => $automation->id, 'automation_run_id' => $run->id, 'subject_type' => 'pull_request']);
            $queries = function () use ($automation): int {
                $effects = $automation->effects()->get();
                DB::flushQueryLog();
                DB::enableQueryLog();
                expect(app(AutomationAccess::class)->openEffects($this->jane, $effects))->toHaveCount($effects->count());
                DB::disableQueryLog();

                return count(DB::getQueryLog());
            };
            $add(1);
            $queries();
            $few = $queries();
            $add(8);

            expect($queries())->toBe($few);
        },
        'does not wait for GitHub for ever, and says why it did not run' => function (): void {
            $this->open->update(['people_read_at' => null]);
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open'], 'next_run_at' => now()->subHours(2)]);

            $this->artisan('yak:run-automations')->assertSuccessful();

            expect($automation->runs()->sole())->state->toBe(AutomationRunState::Skipped)
                ->headline->toBe('Yak could not read on GitHub yet which repositories the person it acts for can open.');
        },
        'does not say that a person can open nothing when one repository is closed' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All]);

            expect(app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Time, repository: 'acme/secret')[0]->headline)->toBe('The person it acts for cannot open the repository of this run on GitHub.');
        },
        'starts no thread in a repository that the maker of the automation cannot open' => function (): void {
            $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All]);
            $thread = Thread::factory()->create(['repo' => 'acme/open']);
            $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open', 'acts_for_user_id' => $this->priya->id, 'thread_id' => $thread->id]);

            $refused = app(AutomationHandOff::class)->start($run, $thread, ['title' => 'Look there', 'what' => 'Look.', 'kind' => 'fix', 'key' => 'look', 'repo' => 'acme/secret']);

            expect($refused->isError)->toBeTrue()
                ->and($refused->content)->toBe('The person this automation acts for cannot open acme/secret on GitHub.')
                ->and(Thread::query()->withoutGlobalScopes()->where('repo', 'acme/secret')->count())->toBe(0);
        },
        'hears no events of a closed repository, and keeps those of one that Yak has not read yet' => function (): void {
            app(Guardrails::class)->saveTeam(['event_batch' => 'each'], []);
            $unread = Repository::factory()->create(['slug' => 'acme/unread', 'people_read_at' => null]);
            $automation = Automation::factory()->active()->event()->create(['created_by_user_id' => $this->priya->id, 'repository_mode' => RepositoryMode::All, 'claude_account_id' => $this->shared->id, 'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'each']]);
            $hears = fn (string $repository): bool => app(AutomationEvents::class)->matches($automation, AutomationEventKind::PullRequestMerged, $repository, []);

            expect($hears('acme/open'))->toBeTrue()->and($hears('acme/secret'))->toBeFalse()->and($hears('acme/unread'))->toBeTrue();

            foreach (['acme/secret', 'acme/unread'] as $repository) {
                AutomationEvent::factory()->create(['automation_id' => $automation->id, 'repository' => $repository, 'payload' => ['number' => 1]]);
            }

            app(AutomationEventDrain::class)->drain();

            expect(AutomationEvent::query()->pluck('repository')->all())->toBe(['acme/unread'])
                ->and(AutomationRun::query()->count())->toBe(0);

            letOpen($unread, RepositoryPermission::Read, $this->priya);
            app()->forgetScopedInstances();
            app(AutomationEventDrain::class)->drain();

            expect(AutomationEvent::query()->count())->toBe(0)->and(AutomationRun::query()->sole()->repository)->toBe('acme/unread');
        },
        'names in a handed over conversation only the repositories that everybody who reads it can open' => function (): void {
            ($this->automation)($this->jane, ['name' => 'Watch the closed one', 'repository_mode' => RepositoryMode::List, 'repositories' => ['acme/secret']]);
            $thread = Thread::factory()->create(['repo' => 'acme/open', 'owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, 'is_automation_setup' => true]);
            $run = TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/open', 'author_user_id' => $this->jane->id])->id, 'thread_id' => $thread->id]);
            ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'sent', 'text' => 'Go on.', 'source' => 'thread', 'author_user_id' => $this->jane->id]);
            $answer = fn (): string => app(AutomationInventoryHandler::class)->handle($thread->refresh(), [])->content;

            expect($answer())->toContain('acme/secret')->toContain('Watch the closed one');

            // A teammate who never owned the thread and can open no repository takes none away.
            User::factory()->create();
            $thread->update(['former_owner_ids' => []]);

            expect(array_column(json_decode($answer(), true)['repositories'], 'slug'))->toContain('acme/secret')
                ->and(app(ProposeAutomationHandler::class)->handle($thread, ['name' => 'Weekly', 'what' => 'Look.', 'trigger' => 'call', 'repos' => ['mode' => 'list', 'slugs' => ['acme/secret']]])->isError)->toBeFalse();

            $thread->update(['former_owner_ids' => [$this->priya->id]]);

            expect($answer())->toContain('acme/open')->not->toContain('acme/secret')->not->toContain('Watch the closed one');
        },
        'names in a conversation only the repositories that everyone who asked there can open' => function (): void {
            ($this->automation)($this->jane, ['name' => 'Watch the closed one', 'repository_mode' => RepositoryMode::List, 'repositories' => ['acme/secret']]);
            $thread = Thread::factory()->create(['repo' => 'acme/open', 'owner_user_id' => $this->jane->id, 'created_by_user_id' => $this->jane->id, 'is_automation_setup' => true]);
            $ask = function (User $person) use ($thread): void {
                $run = TaskRun::factory()->create(['yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/open', 'author_user_id' => $person->id])->id, 'thread_id' => $thread->id]);
                ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'sent', 'text' => 'Go on.', 'source' => 'thread', 'author_user_id' => $person->id]);
            };
            $propose = fn (array $more): string => app(ProposeAutomationHandler::class)->handle($thread, ['name' => 'Weekly', 'what' => 'Look.', 'trigger' => 'call', ...$more])->content;
            $answers = fn (): array => [
                app(AutomationInventoryHandler::class)->handle($thread, [])->content,
                $propose(['repo' => 'acme/unknown']),
                $propose(['repos' => ['mode' => 'list', 'slugs' => ['acme/unknown']]]),
            ];

            $ask($this->jane);

            expect($answers())->each->toContain('acme/secret');

            $ask($this->priya);

            expect($answers())->each->not->toContain('acme/secret')
                ->and($answers()[0])->toContain('acme/open')->not->toContain('Watch the closed one')
                ->and($propose(['repo' => 'acme/secret']))->toBe('acme/secret is not an active repository. The active ones are: acme/open.');
        },
        'tries the first repository when its maker can open none' => function (): void {
            $automation = ($this->automation)(User::factory()->create(), ['repository_mode' => RepositoryMode::All]);

            expect(app(AutomationRunner::class)->tryRepository($automation))->toBe('acme/open');
        },
    ], [$this->jane, $this->priya, $this->shared, $this->open, $this->secret], function (): void {
        app()->forgetInstance(AppService::class);
        askGitHubWhoOpensRepositories();
    });
});
