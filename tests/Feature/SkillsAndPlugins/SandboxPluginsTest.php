<?php

use App\DataTransferObjects\AgentRunRequest;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Plugins\SandboxPluginBundle;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\OneShotRuns;
use App\Services\Threads\ThreadCommands;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->plugins = restUsePluginFolder();
});

afterEach(function () {
    File::deleteDirectory($this->plugins);
});

/** A plugin folder and a storage folder of this test's own: the bundle deletes stale archives, also those of a test that runs beside it. */
function restUsePluginFolder(): string
{
    $root = sys_get_temp_dir() . '/yak-plugins-' . uniqid();
    File::ensureDirectoryExists("{$root}/claude/plugins");
    File::ensureDirectoryExists("{$root}/storage");
    app()->useStoragePath("{$root}/storage");
    config()->set('yak.plugins_dir', "{$root}/claude/plugins");

    return $root;
}

/** Returns the install folder, which holds a hooks file and a file that names the version. */
function restInstallPlugin(string $root, string $key, string $version = '1.0.0', string $scope = 'user'): string
{
    $path = "{$root}/cache/{$key}/{$version}";
    File::ensureDirectoryExists("{$path}/hooks");
    File::put("{$path}/hooks/hooks.json", '{}');
    File::put("{$path}/version-{$version}", '');

    $list = "{$root}/claude/plugins/installed_plugins.json";
    $plugins = File::exists($list) ? json_decode(File::get($list), true)['plugins'] : [];
    $plugins[$key][] = ['scope' => $scope, 'installPath' => $path, 'version' => $version, 'installedAt' => '2026-01-01T00:00:00Z'];
    File::put($list, json_encode(['version' => 2, 'plugins' => $plugins]));

    return $path;
}

function restExtractPluginBundle(string $root): string
{
    $extracted = "{$root}/extracted";
    File::ensureDirectoryExists($extracted);
    Process::run(['tar', '-xzf', app(SandboxPluginBundle::class)->archivePath(), '-C', $extracted])->throw();

    return $extracted;
}

/**
 * Builds the archive with the real tools, then fakes every command of the sandbox.
 *
 * @param  ?string  $installed  the hash the sandbox holds
 * @return ArrayObject<int, string> the commands that ran
 */
function restFakeSandboxWithPlugins(?string $installed, bool $failExtract = false): ArrayObject
{
    app(SandboxPluginBundle::class)->archivePath();
    $ran = new ArrayObject;

    Process::fake(function ($process) use ($installed, $failExtract, $ran) {
        $command = implode(' ', (array) $process->command);
        $ran->append($command);

        return match (true) {
            str_contains($command, 'tar -xzf') => $failExtract ? Process::result('', 'no space', 1) : Process::result(),
            str_contains($command, '/opt/yak-plugins/.hash 2>/dev/null') => $installed === null ? Process::result('', '', 1) : Process::result($installed),
            str_contains($command, 'incus info') => Process::result(exitCode: 1),
            str_contains($command, 'incus snapshot list') => Process::result('ready,'),
            str_contains($command, 'is-system-running') => Process::result('running'),
            default => Process::result(),
        };
    });

    return $ran;
}

function restPushedPluginArchives(ArrayObject $ran): int
{
    return count(preg_grep('~incus file push.*/tmp/yak-plugins-\w+\.tar\.gz~', $ran->getArrayCopy()) ?: []);
}

function restStartThreadRunner(): array
{
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'opus']);
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph-test');
    app()->instance(AuthProxyPlaceholders::class, $placeholders);
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    app(ThreadCommands::class)->startRunner($thread, ClaudeAccount::factory()->create(), null, 'x');

    return last(app(BrokerStreams::class)->commands('threads:' . $thread->id))['start'];
}

it('has no hash, archive or paths without enabled plugins', function () {
    restInstallPlugin($this->plugins, 'off@acme');
    restInstallPlugin($this->plugins, 'gone@acme');
    File::deleteDirectory("{$this->plugins}/cache/gone@acme");
    File::put("{$this->plugins}/claude/plugins/config.json", json_encode(['disabledPlugins' => ['off@acme']]));
    $bundle = app(SandboxPluginBundle::class);

    expect($bundle->hash())->toBeNull()->and($bundle->archivePath())->toBeNull()->and($bundle->pluginPaths())->toBe([]);
});

it('bundles the enabled installed plugins only, each under its short name, or with the marketplace when two share it', function () {
    foreach (['security-guidance@acme', 'review@acme', 'off@acme', 'lint@acme', 'lint@other'] as $key) {
        restInstallPlugin($this->plugins, $key);
    }
    // The user install wins over a project install of the same plugin.
    restInstallPlugin($this->plugins, 'security-guidance@acme', '9.0.0', 'project');
    File::put("{$this->plugins}/claude/plugins/config.json", json_encode(['disabledPlugins' => ['off@acme']]));
    File::put("{$this->plugins}/claude/settings.json", json_encode(['enabledPlugins' => ['review@acme' => false, 'lint@acme' => true]]));
    $bundle = app(SandboxPluginBundle::class);

    expect(array_column($bundle->pluginPaths(), 'path'))->toBe(['/opt/yak-plugins/lint-acme', '/opt/yak-plugins/lint-other', '/opt/yak-plugins/security-guidance'])
        ->and($bundle->pluginPaths()[0]['type'])->toBe('local');

    $listing = Process::run(['tar', '-tzf', $bundle->archivePath()])->output();
    expect($listing)->toContain('lint-acme/hooks/hooks.json')
        ->toContain('security-guidance/version-1.0.0')
        ->not->toContain('version-9.0.0')
        ->not->toContain('review/')
        ->not->toContain('off/');
});

it('keeps the hash and the archive until a version changes, then drops the old archive', function () {
    restInstallPlugin($this->plugins, 'a@acme');
    $first = app(SandboxPluginBundle::class)->archivePath();

    expect(app(SandboxPluginBundle::class)->archivePath())->toBe($first);

    File::put("{$this->plugins}/claude/plugins/installed_plugins.json", json_encode(['version' => 2, 'plugins' => []]));
    restInstallPlugin($this->plugins, 'a@acme', '2.0.0');
    $second = app(SandboxPluginBundle::class)->archivePath();

    expect($second)->not->toBe($first)
        ->and(glob(storage_path('app/sandbox-plugins/*')))->toBe([$second]);
});

it('keeps a symlink inside a plugin as a link, never copying what it points at', function () {
    $path = restInstallPlugin($this->plugins, 'leaky@acme');
    File::put("{$this->plugins}/host-secret.env", 'APP_KEY=secret');
    symlink("{$this->plugins}/host-secret.env", "{$path}/hooks/secret.env");

    $extracted = restExtractPluginBundle($this->plugins);

    expect(is_link("{$extracted}/leaky/hooks/secret.env"))->toBeTrue()
        ->and(Process::run(['tar', '-xzOf', app(SandboxPluginBundle::class)->archivePath()])->output())->not->toContain('APP_KEY=secret');
});

it('hands every command hook the placeholder in the bundle only, never touching the install or a symlink', function () {
    $hook = static fn (string $command): array => ['type' => 'command', 'command' => $command];
    $stop = static fn (string $command): array => ['hooks' => ['Stop' => [['hooks' => [$hook($command)]]]]];
    $prefix = SandboxPluginBundle::HOOK_CREDENTIAL_PREFIX;

    $path = restInstallPlugin($this->plugins, 'guard@acme');
    $original = json_encode(['hooks' => ['PostToolUse' => [['matcher' => 'Edit', 'hooks' => [$hook('bash run.sh'), ['type' => 'prompt', 'prompt' => 'p'], $hook($prefix . 'done.sh')]]]]]);
    $emptyHooks = "{\"hooks\": {}, \"note\": {}}\n";
    File::put("{$path}/hooks/hooks.json", $original);
    File::put("{$path}/hooks/extra.json", json_encode([...$stop('python3 stop.py'), 'meta' => new stdClass]));
    File::put("{$path}/hooks/band.json", $emptyHooks);
    File::put("{$this->plugins}/outside.json", json_encode($stop('outside')));
    symlink("{$this->plugins}/outside.json", "{$path}/hooks/linked.json");
    File::ensureDirectoryExists("{$path}/.claude-plugin");
    File::put("{$path}/.claude-plugin/plugin.json", json_encode(['name' => 'guard', 'hooks' => ['./hooks/extra.json', './hooks/band.json', './hooks/linked.json', '../../../../../outside.json']]));

    $linkdir = restInstallPlugin($this->plugins, 'linkdir@acme');
    File::ensureDirectoryExists("{$this->plugins}/outside-hooks");
    File::put("{$this->plugins}/outside-hooks/hooks.json", json_encode($stop('outside')));
    File::deleteDirectory("{$linkdir}/hooks");
    symlink("{$this->plugins}/outside-hooks", "{$linkdir}/hooks");

    $inline = restInstallPlugin($this->plugins, 'inline@acme');
    File::ensureDirectoryExists("{$inline}/.claude-plugin");
    File::put("{$inline}/.claude-plugin/plugin.json", json_encode(['name' => 'inline', ...$stop('start.sh')]));

    $single = restInstallPlugin($this->plugins, 'single@acme');
    File::ensureDirectoryExists("{$single}/.claude-plugin");
    File::put("{$single}/hooks/only.json", json_encode($stop('only.sh')));
    File::put("{$single}/.claude-plugin/plugin.json", json_encode(['name' => 'single', 'hooks' => 'hooks/only.json']));

    $extracted = restExtractPluginBundle($this->plugins);
    $read = static fn (string $file): array => json_decode(File::get("{$extracted}/{$file}"), true);

    expect($read('guard/hooks/hooks.json')['hooks']['PostToolUse'][0]['hooks'])->toBe([$hook($prefix . 'bash run.sh'), ['type' => 'prompt', 'prompt' => 'p'], $hook($prefix . 'done.sh')])
        ->and($read('guard/hooks/extra.json')['hooks'])->toBe($stop($prefix . 'python3 stop.py')['hooks'])
        ->and(File::get("{$extracted}/guard/hooks/extra.json"))->toContain('"meta": {}')
        ->and(File::get("{$extracted}/guard/hooks/band.json"))->toBe($emptyHooks)
        ->and(is_link("{$extracted}/guard/hooks/linked.json"))->toBeTrue()
        ->and(File::get("{$this->plugins}/outside.json"))->not->toContain('YAK_PLUGIN_AUTH_TOKEN')
        ->and(File::get("{$this->plugins}/outside-hooks/hooks.json"))->not->toContain('YAK_PLUGIN_AUTH_TOKEN')
        ->and($read('inline/.claude-plugin/plugin.json')['hooks'])->toBe($stop($prefix . 'start.sh')['hooks'])
        ->and($read('single/hooks/only.json')['hooks'])->toBe($stop($prefix . 'only.sh')['hooks'])
        ->and(File::get("{$path}/hooks/hooks.json"))->toBe($original);
});

it('pushes the archive and unpacks it as root, read-only', function () {
    restInstallPlugin($this->plugins, 'a@acme');
    $ran = restFakeSandboxWithPlugins(null);

    expect(app(IncusSandboxManager::class)->pushPlugins('box-1'))->toBeTrue();

    expect(implode("\n", $ran->getArrayCopy()))->toMatch('~incus file push .+box-1/tmp/yak-plugins-\w+\.tar\.gz~')
        ->toMatch('~chown -R root:root /opt/yak-plugins\.new-\w+~')
        ->toMatch('~chmod -R u=rwX,go=rX /opt/yak-plugins\.new-\w+~')
        ->toMatch('~mv -T /opt/yak-plugins\.new-\w+ /opt/yak-plugins~')
        ->toContain(app(SandboxPluginBundle::class)->hash());
});

it('pushes nothing without plugins', function () {
    restFakeSandboxWithPlugins(null);

    expect(app(IncusSandboxManager::class)->pushPlugins('box-1'))->toBeFalse();
    Process::assertNothingRan();
});

it('pushes nothing when the sandbox holds the current hash', function () {
    restInstallPlugin($this->plugins, 'a@acme');
    $ran = restFakeSandboxWithPlugins(app(SandboxPluginBundle::class)->hash());

    expect(app(IncusSandboxManager::class)->pushPlugins('box-1'))->toBeTrue()
        ->and(restPushedPluginArchives($ran))->toBe(0);
});

it('logs a failed push and carries on', function () {
    restInstallPlugin($this->plugins, 'a@acme');
    restFakeSandboxWithPlugins('stale', failExtract: true);
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'Pushing plugins'));

    expect(app(IncusSandboxManager::class)->pushPlugins('box-1'))->toBeFalse();
});

it('pushes plugins when a thread adopts a warm container, also a limited one, and when a task sandbox is created', function () {
    restInstallPlugin($this->plugins, 'a@acme');
    $ran = restFakeSandboxWithPlugins(null);
    $manager = new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class));
    $public = Repository::factory()->public()->create(['slug' => 'acme/open']);

    foreach (['warm-1' => [], 'warm-2' => ['repo' => $public->slug]] as $container => $attributes) {
        $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'stopped', ...$attributes]);
        $manager->adoptWarm($thread, $container);
    }

    $repository = Repository::factory()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);
    app(IncusSandboxManager::class)->create(YakTask::factory()->create(['repo' => $repository->slug]), $repository);

    expect(restPushedPluginArchives($ran))->toBe(3);
});

it('puts plugins in the thread runner start, pushing them again only when the hash differs', function (?string $installed, int $pushes) {
    restInstallPlugin($this->plugins, 'a@acme');
    $ran = restFakeSandboxWithPlugins($installed ?? app(SandboxPluginBundle::class)->hash());

    expect(restStartThreadRunner()['plugins'])->toBe([['type' => 'local', 'path' => '/opt/yak-plugins/a']])
        ->and(restPushedPluginArchives($ran))->toBe($pushes);
})->with([[null, 0], ['stale', 1]]);

it('leaves plugins out of the thread runner start without any', function () {
    expect(restStartThreadRunner())->not->toHaveKey('plugins');
});

it('puts plugins in the one-shot run start only when there are some', function (bool $withPlugin) {
    $withPlugin && restInstallPlugin($this->plugins, 'a@acme');
    restFakeSandboxWithPlugins(null);
    $request = new AgentRunRequest(prompt: 'p', systemPrompt: 's', containerName: 'yak-review-1', timeoutSeconds: 60, maxBudgetUsd: 5.0, maxTurns: 5, model: 'sonnet', task: YakTask::factory()->create(), account: ClaudeAccount::factory()->create());

    $start = (new ReflectionMethod(OneShotRuns::class, 'startRunner'))->invoke(app(OneShotRuns::class), $request, 'yakph-test')['start'];

    expect($start['permissionMode'])->toBe('bypassPermissions')
        ->and($start['plugins'] ?? null)->toBe($withPlugin ? [['type' => 'local', 'path' => '/opt/yak-plugins/a']] : null);
})->with([true, false]);
