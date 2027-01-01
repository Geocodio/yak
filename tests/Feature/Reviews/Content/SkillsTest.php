<?php

use App\DataTransferObjects\InstalledPlugin;
use App\Exceptions\ClaudeCliException;
use App\Services\MarketplaceReader;
use App\Services\SkillManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    $this->tmp = sys_get_temp_dir() . '/yak-skills-' . bin2hex(random_bytes(6));
    File::makeDirectory($this->tmp, recursive: true);
    config()->set('yak.plugins_dir', $this->tmp);
    config()->set('yak.skills_dir', $this->tmp . '/bundled');
});

afterEach(function (): void {
    File::deleteDirectory($this->tmp);
});

function reviewsG5Json(string $path, array $data): void
{
    File::ensureDirectoryExists(dirname($path));
    File::put($path, json_encode($data));
}

it('lists nothing while no file or folder is there', function (): void {
    $manager = app(SkillManager::class);

    expect($manager->listInstalled())->toHaveCount(0)
        ->and($manager->listBundledSkills())->toHaveCount(0)
        ->and($manager->listMarketplaces())->toHaveCount(0)
        ->and(app(MarketplaceReader::class)->listAll())->toHaveCount(0);
});

it('lists installed plugins, marks the disabled ones and reads the bundled skills', function (): void {
    $install = ['scope' => 'user', 'installPath' => '/x', 'version' => 'abc123', 'installedAt' => '2026-03-01T12:00:00Z', 'lastUpdated' => '2026-04-10T12:00:00Z', 'gitCommitSha' => 'abc123def4567890'];
    reviewsG5Json($this->tmp . '/installed_plugins.json', ['version' => 2, 'plugins' => ['code-review@official' => [$install], 'polish@official' => [$install]]]);
    reviewsG5Json($this->tmp . '/config.json', ['disabledPlugins' => ['polish@official']]);
    File::ensureDirectoryExists($this->tmp . '/bundled/agent-browser');
    File::put($this->tmp . '/bundled/agent-browser/SKILL.md', "---\nname: agent-browser\ndescription: \"Browser automation CLI.\"\n---\n\nBody\n");
    File::ensureDirectoryExists($this->tmp . '/bundled/no-skill-file');

    $plugins = app(SkillManager::class)->listInstalled();

    expect($plugins)->toHaveCount(2)
        ->and($plugins[0])->toBeInstanceOf(InstalledPlugin::class)
        ->and([$plugins[0]->name, $plugins[0]->marketplace, $plugins[0]->scope, $plugins[0]->version, $plugins[0]->gitCommitSha, $plugins[0]->enabled])
        ->toBe(['code-review', 'official', 'user', 'abc123', 'abc123def4567890', true])
        ->and($plugins[0]->lastUpdated->toIso8601String())->toBe('2026-04-10T12:00:00+00:00')
        ->and($plugins[1]->enabled)->toBeFalse()
        ->and(app(SkillManager::class)->listBundledSkills()->map(fn ($skill): array => [$skill->name, $skill->description])->all())
        ->toBe([['agent-browser', 'Browser automation CLI.']]);
});

it('lists the known marketplaces and the plugins of their manifests, whatever shape the source has', function (): void {
    reviewsG5Json($this->tmp . '/known_marketplaces.json', [
        'acme' => ['source' => ['source' => 'github', 'repo' => 'acme/plugins'], 'installLocation' => $this->tmp . '/marketplaces/acme', 'lastUpdated' => '2026-04-12T10:00:00Z'],
        'orphan' => ['installLocation' => $this->tmp . '/does-not-exist'],
    ]);
    reviewsG5Json($this->tmp . '/marketplaces/acme/.claude-plugin/marketplace.json', ['name' => 'acme', 'owner' => ['name' => 'Acme Inc'], 'plugins' => [
        ['name' => 'inline', 'source' => './plugins/inline', 'homepage' => 'https://acme.test/inline', 'category' => 'dev'],
        ['name' => 'url', 'source' => ['source' => 'url', 'url' => 'https://github.com/acme/url-plugin.git'], 'author' => ['name' => 'Someone']],
        ['name' => 'subdir', 'source' => ['source' => 'git-subdir', 'url' => 'acme/toolkit', 'path' => 'plugins/sub', 'ref' => 'main'], 'homepage' => 'https://acme.test/subdir'],
    ]]);

    $marketplaces = app(SkillManager::class)->listMarketplaces();
    $plugins = app(MarketplaceReader::class)->listAll();

    expect($marketplaces)->toHaveCount(2)
        ->and([$marketplaces[0]->name, $marketplaces[0]->source, $marketplaces[0]->lastUpdated?->toIso8601String()])->toBe(['acme', 'acme/plugins', '2026-04-12T10:00:00+00:00'])
        ->and($plugins->map(fn ($plugin): array => [$plugin->name, $plugin->marketplace, $plugin->category, $plugin->author, $plugin->sourceUrl, $plugin->link()])->all())->toBe([
            ['inline', 'acme', 'dev', 'Acme Inc', null, 'https://acme.test/inline'],
            ['url', 'acme', null, 'Someone', 'https://github.com/acme/url-plugin.git', 'https://github.com/acme/url-plugin.git'],
            ['subdir', 'acme', null, 'Acme Inc', 'https://github.com/acme/toolkit/tree/main/plugins/sub', 'https://acme.test/subdir'],
        ]);
});

it('runs one command line call for each change, with the argument escaped', function (): void {
    Process::fake(['*' => Process::result(output: 'ok')]);
    $manager = app(SkillManager::class);

    $calls = [
        "plugins marketplace add 'github:acme/plugins'" => fn () => $manager->addMarketplace('github:acme/plugins'),
        "plugins marketplace remove 'acme'" => fn () => $manager->removeMarketplace('acme'),
        'plugins marketplace update' => fn () => $manager->refreshMarketplaces(),
        "plugins install 'code-review@official'" => fn () => $manager->install('code-review', 'official'),
        "plugins install 'code-review'" => fn () => $manager->install('code-review'),
        "plugins install 'https://github.com/acme/plugin.git'" => fn () => $manager->installFromUrl('https://github.com/acme/plugin.git'),
        "plugins uninstall 'code-review'" => fn () => $manager->uninstall('code-review'),
        "plugins enable 'code-review'" => fn () => $manager->enable('code-review'),
        "plugins disable 'code-review'" => fn () => $manager->disable('code-review'),
        "plugins update 'code-review' --yes" => fn () => $manager->update('code-review'),
    ];

    foreach ($calls as $command => $call) {
        $call();
        Process::assertRan(fn ($process): bool => str_contains($process->command, $command));
    }
});

it('throws with what the command line printed when it exits with an error', function (): void {
    Process::fake(['*' => Process::result(errorOutput: 'boom', exitCode: 1)]);

    expect(fn () => app(SkillManager::class)->addMarketplace('bad'))->toThrow(ClaudeCliException::class, 'boom');
});
