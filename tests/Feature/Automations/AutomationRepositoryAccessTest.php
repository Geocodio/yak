<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\RepositoryMode;
use App\Enums\RepositoryPermission;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationVersions;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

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
    $this->namesOf = function (User $viewer): array {
        $names = [];
        $this->actingAs($viewer)->get(route('automations.index'))->assertInertia(function (Assert $page) use (&$names): Assert {
            $names = array_column($page->toArray()['props']['automations'], 'name');

            return $page;
        });

        return $names;
    };
});

it('hides an automation that names a repository the person cannot open, except from its maker', function () {
    $automation = ($this->automation)($this->jane, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open', 'acme/secret']]);

    expect(($this->namesOf)($this->jane))->toBe(['Weekly report'])
        ->and(($this->namesOf)($this->priya))->toBe([]);

    $this->actingAs($this->priya)->get(route('automations.show', $automation))->assertNotFound();
    $this->actingAs($this->priya)->getJson(route('automations.runs', $automation))->assertNotFound();
    $this->actingAs($this->priya)->patch(route('automations.update', $automation), ['name' => 'Mine'])->assertForbidden();
    $this->actingAs($this->priya)->post(route('automations.toggle', $automation), ['on' => false])->assertForbidden();
    $this->actingAs($this->jane)->get(route('automations.show', $automation))->assertOk();
});

it('keeps an automation for all repositories visible and leaves out what the viewer cannot open', function () {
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

    expect(json_encode($page->inertiaProps('memory')))->not->toContain('acme/secret')->not->toContain('secret notes');
    $this->actingAs($this->priya)->getJson(route('automations.memory.show', [$automation, 'acme/secret']))->assertNotFound();
});

it('refuses to save a card that names a repository the editor cannot open', function () {
    $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/open']]);

    $this->actingAs($this->priya)->patch(route('automations.update', $automation), ['repository_mode' => 'list', 'repositories' => ['acme/open', 'acme/secret']])->assertSessionHasErrors('repositories');
    $this->actingAs($this->priya)->patch(route('automations.update', $automation), ['repository' => 'acme/secret'])->assertSessionHasErrors('repository');

    expect($automation->refresh()->repositories)->toBe(['acme/open']);
});

it('runs with the access of the person it acts for', function () {
    $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::List, 'repositories' => ['acme/secret', 'acme/open']]);

    $runs = app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Time);

    // A repository that the card names is not left out silently: its run says why it did not start.
    expect(array_map(fn (AutomationRun $run): array => [$run->repository, $run->state === AutomationRunState::Skipped], $runs))->toBe([[null, true], ['acme/open', false]])
        ->and($runs[0]->headline)->toBe('The person it acts for cannot open acme/secret on GitHub.');

    $skipped = app(AutomationRunner::class)->start($automation, AutomationRunReason::Time, repository: 'acme/secret');

    expect($skipped->state)->toBe(AutomationRunState::Skipped)->and($skipped->headline)->toContain('acme/secret');
});

it('starts every repository of the person for an automation on all repositories, and keeps built-ins whole', function () {
    $all = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All]);
    $builtIn = Automation::factory()->active()->time()->create(['created_by_user_id' => null, 'repository_mode' => RepositoryMode::All, 'claude_account_id' => $this->shared->id]);

    $own = app(AutomationRunner::class)->startFor($all, AutomationRunReason::Time);

    expect(array_map(fn (AutomationRun $run): ?string => $run->repository, $own))->toBe(['acme/open'])
        ->and(app(AutomationAccess::class)->actorCanOpen($builtIn, 'acme/secret'))->toBeTrue();
});

it('names only the repositories and runs that the person of the digest can open', function () {
    $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All, 'tell_user_ids' => [$this->priya->id]]);
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/open', 'state' => AutomationRunState::Failed, 'headline' => 'open failed', 'created_at' => now()]);
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/secret', 'state' => AutomationRunState::Failed, 'headline' => 'secret failed', 'created_at' => now()]);

    $digest = json_encode(app(AutomationDigest::class)->build($this->priya, now()->subDay()));

    expect($digest)->not->toContain('secret');
});

it('keeps closed repositories out of the versions of an automation', function () {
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
});

it('tries an automation for all repositories in one that its maker can open', function () {
    // The first one by name is closed for the maker.
    Repository::factory()->create(['slug' => 'acme/aaa']);
    $automation = ($this->automation)($this->priya, ['repository_mode' => RepositoryMode::All]);

    expect(app(AutomationRunner::class)->tryRepository($automation))->toBe('acme/open');
});

it('records one skipped run when the maker can open no repository', function () {
    $sam = User::factory()->create();
    $automation = ($this->automation)($sam, ['repository_mode' => RepositoryMode::All]);

    $runs = app(AutomationRunner::class)->startFor($automation, AutomationRunReason::Check, incidentKey: 'check', reading: 5.0);

    expect($runs)->toHaveCount(1)
        ->and($runs[0]->state)->toBe(AutomationRunState::Skipped)
        ->and($runs[0]->headline)->toBe('The person it acts for can open no repository on GitHub.')
        ->and($runs[0]->repository)->toBeNull();
});
