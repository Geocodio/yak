<?php

use App\Jobs\RefreshRemoteReadJob;
use App\Models\User;
use App\Services\Remote\RemoteRead;
use App\Services\SkillsCatalog;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

/** Opens the Skills page with the catalog already read. */
function restOpenSkillsPage(array $available = [], array $installed = [], array $query = [], array $rest = []): TestResponse
{
    $row = static fn (array $plugin): array => $plugin + ['marketplace' => 'acme', 'description' => "{$plugin['name']} description", 'category' => null, 'link' => null];
    $rows = array_map(static fn (array $plugin): array => $row($plugin), $available);

    RemoteRead::put(SkillsCatalog::CACHE_KEY, [
        'installed' => array_map(static fn (array $plugin): array => $plugin + [
            'marketplace' => 'acme', 'key' => "{$plugin['name']}@" . ($plugin['marketplace'] ?? 'acme'), 'version' => '1',
            'enabled' => true, 'installedAt' => now()->subDays(2)->toIso8601String(), 'lastUpdatedAt' => null,
        ], $installed),
        'bundled' => [],
        'available' => array_map(static fn (array $plugin): array => $plugin + ['key' => "{$plugin['name']}@{$plugin['marketplace']}"], $rows),
        'marketplaces' => [],
        ...$rest,
    ]);

    return test()->actingAs(User::factory()->create())->get(route('skills', $query))->assertOk();
}

/** @return list<array{name: string, category: ?string}> */
function restPluginsByCategory(array $categories): array
{
    $plugins = [];

    foreach ($categories as $name => $category) {
        $plugins[] = ['name' => $name, 'category' => $category];
    }

    return $plugins;
}

it('shows the catalog as loading, with no command line call, and reads it in a job', function () {
    Process::fake();
    Queue::fake();

    $this->actingAs(User::factory()->create())->get(route('skills'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Skills/Index')
        ->where('catalog.state', 'loading')
        ->where('catalog.data', null)
        ->where('filters', ['search' => '', 'filter' => 'all', 'category' => '']));

    Process::assertNothingRan();
    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('lists installed, bundled and marketplace rows as the page shows them', function () {
    restOpenSkillsPage(
        installed: [['name' => 'code-review', 'version' => '0120fb83da5d', 'enabled' => false, 'lastUpdatedAt' => now()->subHour()->toIso8601String()]],
        rest: [
            'bundled' => [['name' => 'write', 'description' => 'Writes copy'], ['name' => 'ship', 'description' => 'Opens a PR']],
            'marketplaces' => [['name' => 'acme', 'source' => 'github:acme/plugins', 'lastUpdatedAt' => now()->subDay()->toIso8601String()]],
        ],
        query: ['category' => 'testing'],
    )->assertInertia(fn (Assert $page) => $page
        ->where('catalog.data.installed', [['key' => 'code-review@acme', 'name' => 'code-review', 'marketplace' => 'acme', 'version' => '0120fb8', 'enabled' => false, 'installedAgo' => '2 days ago', 'lastUpdatedAgo' => '1 hour ago']])
        ->has('catalog.data.bundled', 2)
        ->where('catalog.data.marketplaces', [['name' => 'acme', 'source' => 'github:acme/plugins', 'lastUpdatedAgo' => '1 day ago']])
        ->where('filters.category', 'testing'));
});

it('searches installed names, and the names and descriptions of bundled and available plugins, in any case', function () {
    restOpenSkillsPage(
        available: [['name' => 'linter', 'description' => 'Checks the FRONTEND'], ['name' => 'frontend-kit'], ['name' => 'other-thing']],
        installed: [['name' => 'code-review'], ['name' => 'Frontend-design']],
        rest: ['bundled' => [['name' => 'write', 'description' => 'frontend copy'], ['name' => 'ship', 'description' => 'Opens a PR']]],
        query: ['search' => 'frontEND'],
    )->assertInertia(fn (Assert $page) => $page
        ->has('catalog.data.installed', 1)
        ->where('catalog.data.installed.0.name', 'Frontend-design')
        ->has('catalog.data.bundled', 1)
        ->where('catalog.data.bundled.0.name', 'write')
        ->where('catalog.data.available.total', 2)
        ->where('catalog.data.recommended', []));
});

it('sorts available plugins by category then name, without installed ones, and counts the categories', function () {
    restOpenSkillsPage(
        available: restPluginsByCategory([
            'zeta-bravo' => 'Zeta', 'null-bravo' => null, 'alpha-bravo' => 'alpha', 'zeta-alpha' => 'zeta', 'zeta-charlie' => 'zeta',
            'alpha-alpha' => 'Alpha', 'null-alpha' => null, 'beta-one' => 'beta', 'taken' => 'alpha',
        ]),
        installed: [['name' => 'taken']],
    )->assertInertia(fn (Assert $page) => $page
        ->where('catalog.data.available.items', fn ($items) => collect($items)->pluck('name')->all() === ['alpha-alpha', 'alpha-bravo', 'beta-one', 'zeta-alpha', 'zeta-bravo', 'zeta-charlie', 'null-alpha', 'null-bravo'])
        ->where('catalog.data.categories', [
            ['value' => 'zeta', 'label' => 'Zeta', 'count' => 3],
            ['value' => 'alpha', 'label' => 'Alpha', 'count' => 2],
            ['value' => 'beta', 'label' => 'Beta', 'count' => 1],
            ['value' => 'other', 'label' => 'Other', 'count' => 2],
        ]));
});

it('filters by category, with other for none, and keeps every category in the list', function () {
    $available = restPluginsByCategory(['b' => 'Alpha', 'a' => 'alpha', 'z' => 'zeta', 'n' => null]);

    foreach (['alpha' => ['a', 'b'], 'other' => ['n']] as $category => $names) {
        restOpenSkillsPage(available: $available, query: ['category' => $category])->assertInertia(fn (Assert $page) => $page
            ->where('catalog.data.available.items', fn ($items) => collect($items)->pluck('name')->all() === $names)
            ->where('catalog.data.available.total', count($names))
            ->has('catalog.data.categories', 3));
    }
});

it('pages the available plugins by 24 and clamps the page', function () {
    $available = array_map(static fn (int $i): array => ['name' => sprintf('plugin-%02d', $i)], range(1, 30));

    foreach ([[-3, 1, 24], [2, 2, 6], [99, 2, 6]] as [$asked, $page, $shown]) {
        restOpenSkillsPage(available: $available, query: ['page' => $asked])->assertInertia(fn (Assert $assert) => $assert
            ->has('catalog.data.available.items', $shown)
            ->where('catalog.data.available.page', $page)
            ->where('catalog.data.available.lastPage', 2)
            ->where('catalog.data.available.total', 30)
            ->where('catalog.data.available.perPage', 24));
    }
});

it('recommends the configured popular plugins first, then those of an installed category, six at most', function () {
    config()->set('yak.recommended_plugins', ['context7', 'code-review', 'installed-popular']);
    $available = restPluginsByCategory([
        'mine' => 'Productivity', 'code-review' => null, 'context7' => null, 'sibling-c' => 'productivity', 'sibling-a' => 'PRODUCTIVITY',
        'sibling-b' => 'productivity', 'sibling-d' => 'productivity', 'sibling-e' => 'productivity', 'unrelated' => 'testing',
    ]);
    $available[] = ['name' => 'code-review', 'marketplace' => 'mirror'];
    $available[] = ['name' => 'installed-popular', 'marketplace' => 'mirror'];

    restOpenSkillsPage(available: $available, installed: [['name' => 'mine'], ['name' => 'installed-popular']])
        ->assertInertia(fn (Assert $page) => $page->where('catalog.data.recommended', fn ($rows) => collect($rows)->map(fn ($row) => "{$row['name']}@{$row['marketplace']} {$row['recommendedReason']}")->all() === [
            'context7@acme popular', 'code-review@acme popular', 'sibling-a@acme similar', 'sibling-b@acme similar', 'sibling-c@acme similar', 'sibling-d@acme similar',
        ]));
});

it('recommends the default popular plugins only on the all and available tabs, and never in a search', function () {
    foreach ([[[], 2], [['filter' => 'available'], 2], [['filter' => 'installed'], 0], [['search' => 'code'], 0]] as [$query, $count]) {
        restOpenSkillsPage(available: [['name' => 'code-review'], ['name' => 'context7']], query: $query)
            ->assertInertia(fn (Assert $page) => $page->has('catalog.data.recommended', $count));
    }
});

it('reads the catalog from the plugin, marketplace and skill folders', function () {
    $root = sys_get_temp_dir() . '/yak-catalog-' . uniqid();
    File::ensureDirectoryExists("{$root}/marketplaces/acme/.claude-plugin");
    File::ensureDirectoryExists("{$root}/bundled/write");
    File::ensureDirectoryExists("{$root}/bundled/no-skill-file");
    config()->set('yak.plugins_dir', $root);
    config()->set('yak.skills_dir', "{$root}/bundled");
    File::put("{$root}/bundled/write/SKILL.md", "---\nname: write\ndescription: \"Writes copy\"\n---\nBody");
    File::put("{$root}/installed_plugins.json", json_encode(['version' => 2, 'plugins' => [
        'on@acme' => [['installPath' => '/x', 'version' => '1', 'installedAt' => '2026-01-01T00:00:00Z', 'lastUpdated' => '2026-02-01T00:00:00Z']],
        'off@acme' => [['installPath' => '/y', 'version' => '2', 'installedAt' => '2026-01-01T00:00:00Z']],
    ]]));
    File::put("{$root}/config.json", json_encode(['disabledPlugins' => ['off@acme']]));
    File::put("{$root}/known_marketplaces.json", json_encode([
        'acme' => ['source' => ['repo' => 'github:acme/plugins'], 'installLocation' => "{$root}/marketplaces/acme", 'lastUpdated' => '2026-04-14T00:00:00Z'],
        'gone' => ['source' => 'https://example.com/plugins', 'installLocation' => "{$root}/marketplaces/gone"],
    ]));
    File::put("{$root}/marketplaces/acme/.claude-plugin/marketplace.json", json_encode(['plugins' => [
        ['name' => 'home', 'description' => 'Has a homepage', 'category' => 'docs', 'homepage' => 'https://example.com/home', 'source' => ['source' => 'url', 'url' => 'https://example.com/source']],
        ['name' => 'url', 'source' => ['source' => 'url', 'url' => 'https://example.com/source']],
        ['name' => 'subdir', 'source' => ['source' => 'git-subdir', 'url' => 'acme/mono', 'path' => '/plugins/subdir', 'ref' => 'v2']],
        ['name' => 'full', 'source' => ['source' => 'git-subdir', 'url' => 'https://git.example.com/mono/', 'path' => 'p']],
        ['name' => 'local', 'source' => './plugins/local'],
    ]]));

    $catalog = app(SkillsCatalog::class)->read();

    // The first visit queues the read, which runs at once here; the second shows what it stored.
    $this->actingAs(User::factory()->create())->get(route('skills'));
    $this->get(route('skills'))->assertInertia(fn (Assert $page) => $page
        ->has('catalog.data.installed', 2)
        ->has('catalog.data.available.items', 5));
    File::deleteDirectory($root);

    expect($catalog['installed'])->toBe([
        ['key' => 'on@acme', 'name' => 'on', 'marketplace' => 'acme', 'version' => '1', 'enabled' => true, 'installedAt' => '2026-01-01T00:00:00+00:00', 'lastUpdatedAt' => '2026-02-01T00:00:00+00:00'],
        ['key' => 'off@acme', 'name' => 'off', 'marketplace' => 'acme', 'version' => '2', 'enabled' => false, 'installedAt' => '2026-01-01T00:00:00+00:00', 'lastUpdatedAt' => null],
    ])
        ->and($catalog['bundled'])->toBe([['name' => 'write', 'description' => 'Writes copy']])
        ->and($catalog['marketplaces'])->toBe([
            ['name' => 'acme', 'source' => 'github:acme/plugins', 'lastUpdatedAt' => '2026-04-14T00:00:00+00:00'],
            ['name' => 'gone', 'source' => 'https://example.com/plugins', 'lastUpdatedAt' => null],
        ])
        ->and($catalog['available'][0])->toBe(['key' => 'home@acme', 'name' => 'home', 'description' => 'Has a homepage', 'marketplace' => 'acme', 'category' => 'docs', 'link' => 'https://example.com/home'])
        ->and(array_column($catalog['available'], 'link', 'name'))->toBe([
            'home' => 'https://example.com/home',
            'url' => 'https://example.com/source',
            'subdir' => 'https://github.com/acme/mono/tree/v2/plugins/subdir',
            'full' => 'https://git.example.com/mono/tree/main/p',
            'local' => null,
        ]);
});
