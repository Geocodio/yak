<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Settings\RunSkillActionJob;
use App\Models\ActionRun;
use App\Models\User;
use App\Services\SkillManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    $this->tmp = sys_get_temp_dir() . '/yak-skills-controller-' . uniqid();
    File::makeDirectory($this->tmp, recursive: true);
    File::makeDirectory($this->tmp . '/bundled', recursive: true);
    config()->set('yak.plugins_dir', $this->tmp);
    config()->set('yak.skills_dir', $this->tmp . '/bundled');
});

afterEach(function () {
    File::deleteDirectory($this->tmp);
});

/** The first visit queues the read of the catalog; the second shows what it stored. */
function visitSkills(mixed $test, array $query = []): TestResponse
{
    $test->get(route('skills', $query));

    return $test->get(route('skills', $query));
}

function lastRun(): ActionRun
{
    return ActionRun::query()->latest('id')->firstOrFail();
}

/**
 * Writes a `known_marketplaces.json` + marketplace manifest fixture with the
 * given plugin entries (each: name, description, category).
 *
 * @param  array<int, array{name: string, description?: string, category?: ?string}>  $plugins
 */
function writeMarketplaceFixture(string $tmp, string $marketplace, array $plugins): void
{
    File::makeDirectory("{$tmp}/marketplaces/{$marketplace}/.claude-plugin", recursive: true);

    File::put("{$tmp}/known_marketplaces.json", json_encode([
        $marketplace => [
            'source' => ['repo' => "github:acme/{$marketplace}"],
            'installLocation' => "{$tmp}/marketplaces/{$marketplace}",
            'lastUpdated' => '2026-04-14T00:00:00Z',
        ],
    ]));

    File::put(
        "{$tmp}/marketplaces/{$marketplace}/.claude-plugin/marketplace.json",
        json_encode([
            'owner' => ['name' => 'acme'],
            'plugins' => array_map(fn (array $p) => [
                'name' => $p['name'],
                'description' => $p['description'] ?? "{$p['name']} description",
                'category' => array_key_exists('category', $p) ? $p['category'] : 'general',
            ], $plugins),
        ]),
    );
}

/**
 * @param  array<int, array{scope?: string, version?: string}>  $overrides  keyed by plugin key (name@marketplace)
 */
function writeInstalledPluginsFixture(string $tmp, array $keys): void
{
    $plugins = [];
    foreach ($keys as $key) {
        $plugins[$key] = [[
            'scope' => 'user', 'installPath' => '/x', 'version' => '1', 'installedAt' => '2026-01-01T00:00:00Z',
        ]];
    }

    File::put("{$tmp}/installed_plugins.json", json_encode(['version' => 2, 'plugins' => $plugins]));
}

it('renders the page', function () {
    visitSkills($this)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Skills/Index')
            ->has('catalog.data.installed')
            ->has('catalog.data.bundled')
            ->has('catalog.data.available')
            ->has('catalog.data.available.items')
            ->has('catalog.data.available.page')
            ->has('catalog.data.available.lastPage')
            ->has('catalog.data.available.total')
            ->has('catalog.data.available.perPage')
            ->has('catalog.data.categories')
            ->has('catalog.data.recommended')
            ->has('catalog.data.marketplaces')
            ->where('filters.search', '')
            ->where('filters.filter', 'all')
            ->where('filters.category', ''));
});

it('installs a plugin from a marketplace', function () {
    Process::fake(['*' => Process::result(output: 'ok', exitCode: 0)]);

    $this->post(route('skills.install'), [
        'name' => 'code-review',
        'marketplace' => 'claude-plugins-official',
    ])
        ->assertRedirect();

    expect(lastRun()->status)->toBe('done')->and(lastRun()->result['message'])->toBe('Installed code-review.');

    Process::assertRan(fn ($p) => str_contains($p->command, 'plugins install')
        && str_contains($p->command, 'code-review@claude-plugins-official'));
});

it('installs a plugin from a url', function () {
    Process::fake(['*' => Process::result(output: 'ok', exitCode: 0)]);

    $this->post(route('skills.install'), [
        'url' => 'https://github.com/owner/plugin.git',
    ])
        ->assertRedirect();

    expect(lastRun()->status)->toBe('done')->and(lastRun()->result['message'])->toBe('Plugin installed.');

    Process::assertRan(fn ($p) => str_contains($p->command, 'plugins install')
        && str_contains($p->command, 'https://github.com/owner/plugin.git'));
});

it('validates the install request requires a url or a name', function () {
    $this->post(route('skills.install'), [])
        ->assertSessionHasErrors(['url', 'name']);
});

it('surfaces a claude cli failure verbatim as an error flash', function () {
    Process::fake(['*' => Process::result(output: '', errorOutput: 'boom', exitCode: 1)]);

    $this->post(route('skills.install'), [
        'name' => 'code-review',
        'marketplace' => 'claude-plugins-official',
    ])
        ->assertRedirect();

    expect(lastRun()->status)->toBe('failed')->and(lastRun()->message)->toBe('claude plugins install \'code-review@claude-plugins-official\' failed: boom');
});

it('filters installed plugins by search', function () {
    File::put($this->tmp . '/installed_plugins.json', json_encode([
        'version' => 2,
        'plugins' => [
            'code-review@official' => [[
                'scope' => 'user', 'installPath' => '/x', 'version' => '1', 'installedAt' => '2026-01-01T00:00:00Z',
            ]],
            'frontend-design@official' => [[
                'scope' => 'user', 'installPath' => '/x', 'version' => '1', 'installedAt' => '2026-01-01T00:00:00Z',
            ]],
        ],
    ]));

    visitSkills($this, ['search' => 'frontend'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('catalog.data.installed', 1, fn (Assert $row) => $row
                ->where('name', 'frontend-design')
                ->etc()));
});

it('toggles a plugin enabled/disabled', function () {
    Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

    $this->patch(route('skills.update', 'code-review@official'), ['enabled' => false])
        ->assertRedirect();

    expect(lastRun()->status)->toBe('done')->and(lastRun()->result['message'])->toBe('Disabled code-review@official.');

    Process::assertRan(fn ($p) => str_contains($p->command, 'plugins disable')
        && str_contains($p->command, 'code-review@official'));
});

it('uninstalls a plugin', function () {
    Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

    $this->delete(route('skills.destroy', 'code-review@official'))
        ->assertRedirect();

    expect(lastRun()->status)->toBe('done')->and(lastRun()->result['message'])->toBe('Uninstalled code-review@official.');

    Process::assertRan(fn ($p) => str_contains($p->command, 'plugins uninstall')
        && str_contains($p->command, 'code-review@official'));
});

it('updates a plugin and reports the new version', function () {
    Process::fake(['*' => Process::result(
        output: "Checking for updates for plugin \"code-review@official\" at user scope…\n✔ Updated code-review to version (2.1.0).\n",
        exitCode: 0,
    )]);

    $this->post(route('skills.upgrade', 'code-review@official'))
        ->assertRedirect();

    expect(lastRun()->status)->toBe('done')->and(lastRun()->result['message'])->toBe('Updated code-review@official (2.1.0).');

    Process::assertRan(fn ($p) => str_contains($p->command, 'plugins update')
        && str_contains($p->command, 'code-review@official')
        && str_contains($p->command, '--yes'));
});

it('says so when a plugin is already at the latest version', function () {
    Process::fake(['*' => Process::result(
        output: "Checking for updates for plugin \"code-review@official\" at user scope…\n✔ code-review is already at the latest version (0120fb83da5d).\n",
        exitCode: 0,
    )]);

    $this->post(route('skills.upgrade', 'code-review@official'))
        ->assertRedirect();

    expect(lastRun()->status)->toBe('done')->and(lastRun()->result['message'])->toBe('code-review@official is already at the latest version (0120fb83da5d).');
});

it('paginates available plugins', function () {
    writeMarketplaceFixture($this->tmp, 'acme', array_map(
        fn (int $i) => ['name' => sprintf('plugin-%02d', $i)],
        range(1, 30),
    ));

    visitSkills($this)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('catalog.data.available.items', 24)
            ->where('catalog.data.available.page', 1)
            ->where('catalog.data.available.lastPage', 2)
            ->where('catalog.data.available.total', 30)
            ->where('catalog.data.available.perPage', 24));

    visitSkills($this, ['page' => 2])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('catalog.data.available.items', 6)
            ->where('catalog.data.available.page', 2));

    visitSkills($this, ['page' => 99])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('catalog.data.available.page', 2)
            ->has('catalog.data.available.items', 6));
});

it('sorts available plugins by category then name and computes category counts', function () {
    writeMarketplaceFixture($this->tmp, 'acme', [
        ['name' => 'alpha-charlie', 'category' => 'alpha'],
        ['name' => 'alpha-alpha', 'category' => 'alpha'],
        ['name' => 'alpha-bravo', 'category' => 'alpha'],
        ['name' => 'zeta-bravo', 'category' => 'zeta'],
        ['name' => 'zeta-alpha', 'category' => 'zeta'],
        ['name' => 'null-bravo', 'category' => null],
        ['name' => 'null-alpha', 'category' => null],
    ]);

    visitSkills($this)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('catalog.data.available.items', 7, fn (Assert $row) => $row->where('name', 'alpha-alpha')->etc())
            ->where('catalog.data.available.items.1.name', 'alpha-bravo')
            ->where('catalog.data.available.items.2.name', 'alpha-charlie')
            ->where('catalog.data.available.items.3.name', 'zeta-alpha')
            ->where('catalog.data.available.items.4.name', 'zeta-bravo')
            ->where('catalog.data.available.items.5.name', 'null-alpha')
            ->where('catalog.data.available.items.6.name', 'null-bravo')
            ->where('catalog.data.categories', [
                ['value' => 'alpha', 'label' => 'Alpha', 'count' => 3],
                ['value' => 'zeta', 'label' => 'Zeta', 'count' => 2],
                ['value' => 'other', 'label' => 'Other', 'count' => 2],
            ]));
});

it('filters available plugins by category, including other for null category', function () {
    writeMarketplaceFixture($this->tmp, 'acme', [
        ['name' => 'alpha-charlie', 'category' => 'alpha'],
        ['name' => 'alpha-alpha', 'category' => 'alpha'],
        ['name' => 'alpha-bravo', 'category' => 'alpha'],
        ['name' => 'zeta-bravo', 'category' => 'zeta'],
        ['name' => 'zeta-alpha', 'category' => 'zeta'],
        ['name' => 'null-bravo', 'category' => null],
        ['name' => 'null-alpha', 'category' => null],
    ]);

    visitSkills($this, ['category' => 'alpha'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('catalog.data.available.items', 3)
            ->where('catalog.data.available.total', 3)
            ->where('catalog.data.available.items.0.name', 'alpha-alpha')
            ->where('catalog.data.categories', [
                ['value' => 'alpha', 'label' => 'Alpha', 'count' => 3],
                ['value' => 'zeta', 'label' => 'Zeta', 'count' => 2],
                ['value' => 'other', 'label' => 'Other', 'count' => 2],
            ]));

    visitSkills($this, ['category' => 'other'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('catalog.data.available.items', 2)
            ->where('catalog.data.available.total', 2)
            ->where('catalog.data.available.items.0.name', 'null-alpha')
            ->where('catalog.data.available.items.1.name', 'null-bravo'));
});

it('recommends configured popular plugins first, then plugins sharing an installed category', function () {
    writeMarketplaceFixture($this->tmp, 'acme', [
        ['name' => 'my-installed', 'category' => 'productivity'],
        ['name' => 'code-review', 'category' => null],
        ['name' => 'context7', 'category' => null],
        ['name' => 'sibling-c', 'category' => 'productivity'],
        ['name' => 'sibling-a', 'category' => 'productivity'],
        ['name' => 'sibling-b', 'category' => 'productivity'],
        ['name' => 'unrelated', 'category' => 'testing'],
    ]);

    writeInstalledPluginsFixture($this->tmp, ['my-installed@acme']);

    visitSkills($this)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('catalog.data.recommended', 5)
            ->where('catalog.data.recommended.0.name', 'code-review')
            ->where('catalog.data.recommended.0.recommendedReason', 'popular')
            ->where('catalog.data.recommended.1.name', 'context7')
            ->where('catalog.data.recommended.1.recommendedReason', 'popular')
            ->where('catalog.data.recommended.2.name', 'sibling-a')
            ->where('catalog.data.recommended.2.recommendedReason', 'similar')
            ->where('catalog.data.recommended.3.name', 'sibling-b')
            ->where('catalog.data.recommended.3.recommendedReason', 'similar')
            ->where('catalog.data.recommended.4.name', 'sibling-c')
            ->where('catalog.data.recommended.4.recommendedReason', 'similar'));

    visitSkills($this, ['search' => 'code'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('catalog.data.recommended', []));
});

it('echoes the selected category back in filters', function () {
    visitSkills($this, ['category' => 'testing'])
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('filters.category', 'testing'));
});

it('dedupes recommendations by name across marketplaces and skips installed names', function () {
    foreach (['official', 'mirror'] as $marketplace) {
        File::makeDirectory("{$this->tmp}/marketplaces/{$marketplace}/.claude-plugin", recursive: true);
        File::put("{$this->tmp}/marketplaces/{$marketplace}/.claude-plugin/marketplace.json", json_encode([
            'owner' => ['name' => 'acme'],
            'plugins' => [
                ['name' => 'code-review', 'description' => "Review from {$marketplace}", 'category' => 'development'],
                ['name' => 'security-guidance', 'description' => "Security from {$marketplace}", 'category' => 'security'],
            ],
        ]));
    }

    File::put("{$this->tmp}/known_marketplaces.json", json_encode([
        'official' => ['source' => ['repo' => 'github:acme/official'], 'installLocation' => "{$this->tmp}/marketplaces/official"],
        'mirror' => ['source' => ['repo' => 'github:acme/mirror'], 'installLocation' => "{$this->tmp}/marketplaces/mirror"],
    ]));
    writeInstalledPluginsFixture($this->tmp, ['security-guidance@official']);

    visitSkills($this)
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('catalog.data.recommended', 1, fn (Assert $row) => $row
                ->where('name', 'code-review')
                ->where('marketplace', 'official')
                ->etc()));
});

it('makes no command line call in the request and queues the job for each change', function () {
    Process::fake();
    Queue::fake();

    $this->post(route('skills.install'), ['name' => 'code-review', 'marketplace' => 'official'])->assertRedirect();
    $this->patch(route('skills.update', 'code-review@official'), ['enabled' => true])->assertRedirect();
    $this->post(route('skills.upgrade', 'code-review@official'))->assertRedirect();
    $this->delete(route('skills.destroy', 'code-review@official'))->assertRedirect();
    $this->post(route('marketplaces.refresh'))->assertRedirect();
    $this->delete(route('mcp.destroy', 'old-server'))->assertRedirect();

    Process::assertNothingRan();
    Queue::assertPushed(RunSkillActionJob::class, 6);
    expect(ActionRun::query()->where('status', 'pending')->count())->toBe(5); // The uninstall cancels the install.
});

it('shows the catalog as loading and reads it in a job', function () {
    Process::fake();
    Queue::fake();

    $this->get(route('skills'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('catalog.state', 'loading')->where('catalog.data', null));

    Process::assertNothingRan();
    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('joins a second install click to the run already pending', function () {
    Queue::fake();

    $this->post(route('skills.install'), ['name' => 'code-review', 'marketplace' => 'official']);
    $this->post(route('skills.install'), ['name' => 'code-review', 'marketplace' => 'official']);

    expect(ActionRun::query()->where('kind', 'skills.install:code-review@official')->count())->toBe(1);
});

it('cancels a running install when the plugin is removed', function () {
    Queue::fake();

    $this->post(route('skills.install'), ['name' => 'code-review', 'marketplace' => 'official']);
    $this->delete(route('skills.destroy', 'code-review@official'))->assertRedirect();

    $install = ActionRun::query()->where('kind', 'skills.install:code-review@official')->firstOrFail();
    expect($install->status)->toBe('failed')->and($install->message)->toBe('Cancelled');
    Queue::assertPushed(RunSkillActionJob::class, fn ($job) => $job->action === 'uninstall' && $job->isQuiet);
});

it('does not let a cancelled install report done', function () {
    Process::fake(['*' => Process::result(output: 'ok', exitCode: 0)]);
    $run = ActionRun::factory()->create(['kind' => 'skills.install:code-review@official', 'status' => 'failed', 'message' => 'Cancelled']);

    (new RunSkillActionJob('install', ['name' => 'code-review', 'marketplace' => 'official'], $run->id))->handle(app(SkillManager::class));

    Process::assertNothingRan();
    expect($run->fresh()->status)->toBe('failed');
});
