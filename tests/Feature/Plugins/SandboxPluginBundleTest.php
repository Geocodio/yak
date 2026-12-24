<?php

use App\DataTransferObjects\AgentRunRequest;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\IncusSandboxManager;
use App\Services\Plugins\SandboxPluginBundle;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Threads\AuthProxyPlaceholders;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\OneShotRuns;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\ThreadCommands;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->root = sys_get_temp_dir() . '/yak-plugins-' . uniqid();
    File::ensureDirectoryExists($this->root . '/claude/plugins');
    config()->set('yak.plugins_dir', $this->root . '/claude/plugins');
    $this->installs = [];
    $this->disabled = [];

    $this->install = function (string $key, string $version = '1.0.0', string $scope = 'user') {
        [$name] = explode('@', $key);
        $path = "{$this->root}/cache/{$key}/{$version}";
        File::ensureDirectoryExists("{$path}/hooks");
        file_put_contents("{$path}/hooks/hooks.json", "{\"name\":\"{$name}\"}");
        $this->installs[$key][] = ['scope' => $scope, 'installPath' => $path, 'version' => $version, 'installedAt' => '2026-01-01T00:00:00Z'];
        ($this->save)();
    };
    $this->save = function () {
        file_put_contents($this->root . '/claude/plugins/installed_plugins.json', json_encode(['version' => 2, 'plugins' => $this->installs]));
        file_put_contents($this->root . '/claude/plugins/config.json', json_encode(['disabledPlugins' => $this->disabled]));
    };
});

afterEach(function () {
    File::deleteDirectory($this->root);
    File::deleteDirectory(storage_path('app/sandbox-plugins'));
});

it('has no hash, archive or paths without enabled plugins', function () {
    ($this->install)('off@acme');
    $this->disabled = ['off@acme'];
    ($this->save)();
    $bundle = app(SandboxPluginBundle::class);

    expect($bundle->hash())->toBeNull()->and($bundle->archivePath())->toBeNull()->and($bundle->pluginPaths())->toBe([]);
});

it('bundles enabled installed plugins only, each under its short name', function () {
    ($this->install)('security-guidance@acme');
    ($this->install)('review@acme');
    ($this->install)('off@acme');
    $this->disabled = ['off@acme'];
    ($this->save)();
    file_put_contents($this->root . '/claude/settings.json', json_encode(['enabledPlugins' => ['review@acme' => false]]));
    $bundle = app(SandboxPluginBundle::class);

    expect($bundle->pluginPaths())->toBe([['type' => 'local', 'path' => '/opt/yak-plugins/security-guidance']]);

    $listing = Process::run(['tar', '-tzf', $bundle->archivePath()])->output();
    expect($listing)->toContain('security-guidance/hooks/hooks.json')->not->toContain('review/')->not->toContain('off/');
});

it('keeps a symlink inside a plugin as a link, never copying what it points at', function () {
    ($this->install)('leaky@acme');
    file_put_contents($this->root . '/host-secret.env', 'APP_KEY=secret');
    symlink($this->root . '/host-secret.env', $this->installs['leaky@acme'][0]['installPath'] . '/hooks/secret.env');
    $archive = app(SandboxPluginBundle::class)->archivePath();

    $extracted = $this->root . '/extracted';
    File::ensureDirectoryExists($extracted);
    Process::run(['tar', '-xzf', $archive, '-C', $extracted])->throw();

    expect(is_link("{$extracted}/leaky/hooks/secret.env"))->toBeTrue()
        ->and(Process::run(['tar', '-xzOf', $archive])->output())->not->toContain('APP_KEY=secret');
});

it('hands every command hook the placeholder in the bundle only, never touching the install or a symlink', function () {
    ($this->install)('guard@acme');
    $path = $this->installs['guard@acme'][0]['installPath'];
    $hook = fn (string $command): array => ['type' => 'command', 'command' => $command];
    $original = json_encode(['hooks' => ['PostToolUse' => [['matcher' => 'Edit', 'hooks' => [$hook('bash run.sh'), ['type' => 'prompt', 'prompt' => 'p']]]]]]);
    file_put_contents("{$path}/hooks/hooks.json", $original);
    file_put_contents("{$path}/hooks/extra.json", json_encode(['hooks' => ['Stop' => [['hooks' => [$hook('python3 stop.py')]]]]]));
    file_put_contents($this->root . '/outside.json', json_encode(['hooks' => ['Stop' => [['hooks' => [$hook('outside')]]]]]));
    symlink($this->root . '/outside.json', "{$path}/hooks/linked.json");
    File::ensureDirectoryExists("{$path}/.claude-plugin");
    $emptyHooks = "{\"hooks\": {}, \"note\": {}}\n";
    file_put_contents("{$path}/hooks/band.json", $emptyHooks);
    file_put_contents("{$path}/hooks/extra.json", json_encode(['hooks' => ['Stop' => [['hooks' => [$hook('python3 stop.py')]]]], 'meta' => new stdClass]));
    file_put_contents("{$path}/.claude-plugin/plugin.json", json_encode(['name' => 'guard', 'hooks' => ['./hooks/extra.json', './hooks/band.json', './hooks/linked.json', '../outside.json']]));

    ($this->install)('linkdir@acme');
    $linkdirPath = $this->installs['linkdir@acme'][0]['installPath'];
    File::ensureDirectoryExists($this->root . '/outside-hooks');
    file_put_contents($this->root . '/outside-hooks/hooks.json', json_encode(['hooks' => ['Stop' => [['hooks' => [$hook('outside')]]]]]));
    File::deleteDirectory("{$linkdirPath}/hooks");
    symlink($this->root . '/outside-hooks', "{$linkdirPath}/hooks");

    ($this->install)('inline@acme');
    $inlinePath = $this->installs['inline@acme'][0]['installPath'];
    File::ensureDirectoryExists("{$inlinePath}/.claude-plugin");
    file_put_contents("{$inlinePath}/.claude-plugin/plugin.json", json_encode(['name' => 'inline', 'hooks' => ['SessionStart' => [['hooks' => [$hook('start.sh')]]]]]));

    $archive = app(SandboxPluginBundle::class)->archivePath();
    $extracted = $this->root . '/extracted';
    File::ensureDirectoryExists($extracted);
    Process::run(['tar', '-xzf', $archive, '-C', $extracted])->throw();
    $read = fn (string $file): array => json_decode((string) file_get_contents("{$extracted}/{$file}"), true);
    $prefix = SandboxPluginBundle::HOOK_CREDENTIAL_PREFIX;

    expect($read('guard/hooks/hooks.json')['hooks']['PostToolUse'][0]['hooks'])->toBe([$hook($prefix . 'bash run.sh'), ['type' => 'prompt', 'prompt' => 'p']])
        ->and($read('guard/hooks/extra.json')['hooks']['Stop'][0]['hooks'][0]['command'])->toBe($prefix . 'python3 stop.py')
        ->and(file_get_contents("{$extracted}/guard/hooks/extra.json"))->toContain('"meta": {}')
        ->and(file_get_contents("{$extracted}/guard/hooks/band.json"))->toBe($emptyHooks)
        ->and(is_link("{$extracted}/guard/hooks/linked.json"))->toBeTrue()
        ->and(file_get_contents($this->root . '/outside.json'))->not->toContain('YAK_PLUGIN_AUTH_TOKEN')
        ->and(file_get_contents($this->root . '/outside-hooks/hooks.json'))->not->toContain('YAK_PLUGIN_AUTH_TOKEN')
        ->and($read('inline/.claude-plugin/plugin.json')['hooks']['SessionStart'][0]['hooks'][0]['command'])->toBe($prefix . 'start.sh')
        ->and(file_get_contents("{$path}/hooks/hooks.json"))->toBe($original);
});

it('keeps the hash stable and changes it with a version', function () {
    ($this->install)('a@acme');
    $first = app(SandboxPluginBundle::class)->hash();

    expect(app(SandboxPluginBundle::class)->hash())->toBe($first);

    $this->installs = [];
    ($this->install)('a@acme', '2.0.0');
    $archive = app(SandboxPluginBundle::class)->archivePath();

    expect(app(SandboxPluginBundle::class)->hash())->not->toBe($first)
        ->and(glob(storage_path('app/sandbox-plugins/*.tar.gz')))->toBe([$archive]);
});

it('suffixes the marketplace when two enabled plugins share a short name', function () {
    ($this->install)('lint@acme');
    ($this->install)('lint@other');

    expect(array_column(app(SandboxPluginBundle::class)->pluginPaths(), 'path'))->toBe(['/opt/yak-plugins/lint-acme', '/opt/yak-plugins/lint-other']);
});

function fakePluginSandbox(?string $installedHash, bool $failExtract = false): void
{
    app(SandboxPluginBundle::class)->archivePath();
    Process::fake(function ($process) use ($installedHash, $failExtract) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($command, 'tar -xzf') => $failExtract ? Process::result('', 'no space', 1) : Process::result(),
            str_contains($command, '/opt/yak-plugins/.hash 2>/dev/null') => $installedHash === null ? Process::result('', '', 1) : Process::result($installedHash),
            default => Process::result(),
        };
    });
}

function pluginCommands(): array
{
    $factory = Process::getFacadeRoot();
    $recorded = (new ReflectionProperty($factory, 'recorded'))->getValue($factory);

    return array_map(fn (array $pair): string => is_array($pair[0]->command) ? implode(' ', $pair[0]->command) : (string) $pair[0]->command, $recorded);
}

it('pushes the archive and unpacks it as root, read-only', function () {
    ($this->install)('a@acme');
    fakePluginSandbox(null);

    expect(app(IncusSandboxManager::class)->pushPlugins('box-1'))->toBeTrue();

    $commands = implode("\n", pluginCommands());
    expect($commands)->toContain('incus file push')->toMatch('~box-1/tmp/yak-plugins-\w+\.tar\.gz~')
        ->toMatch('~chown -R root:root /opt/yak-plugins\.new-\w+~')->toMatch('~chmod -R u=rwX,go=rX /opt/yak-plugins\.new-\w+~')
        ->toMatch('~mv -T /opt/yak-plugins\.new-\w+ /opt/yak-plugins~')->toContain(app(SandboxPluginBundle::class)->hash());
});

it('pushes nothing when there are no plugins', function () {
    fakePluginSandbox(null);

    expect(app(IncusSandboxManager::class)->pushPlugins('box-1'))->toBeFalse();
    Process::assertNothingRan();
});

it('pushes nothing when the sandbox holds the current hash', function () {
    ($this->install)('a@acme');
    fakePluginSandbox(app(SandboxPluginBundle::class)->hash());

    expect(app(IncusSandboxManager::class)->pushPlugins('box-1'))->toBeTrue();
    Process::assertNotRan(fn ($process) => str_contains(is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, 'incus file push'));
});

it('logs a failed push and carries on', function () {
    ($this->install)('a@acme');
    fakePluginSandbox('stale', failExtract: true);
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once()->withArgs(fn (string $message) => str_contains($message, 'Pushing plugins'));

    expect(app(IncusSandboxManager::class)->pushPlugins('box-1'))->toBeFalse();
});

it('pushes plugins when a thread sandbox starts or adopts a warm container, also a limited one', function (bool $limited) {
    ($this->install)('a@acme');
    fakePluginSandbox(null);
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'stopped']);
    $thread->forceFill($limited ? ['repo' => Repository::factory()->public()->create(['slug' => 'acme/web'])->slug] : [])->save();
    $manager = new IncusThreadSandboxManager(app(IncusSandboxManager::class), app(SandboxServers::class));

    $manager->adoptWarm($thread->fresh(), 'warm-1');

    expect(implode("\n", pluginCommands()))->toMatch('~warm-1/tmp/yak-plugins-\w+\.tar\.gz~');
})->with([false, true]);

it('pushes plugins into a task sandbox when it is created', function () {
    ($this->install)('a@acme');
    $repository = Repository::factory()->create(['slug' => 'acme/web', 'sandbox_snapshot' => 'yak-tpl-acme-web/ready']);
    $task = YakTask::factory()->create(['repo' => $repository->slug]);
    app(SandboxPluginBundle::class)->archivePath();
    Process::fake([
        'incus info *' => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,'),
        '*systemctl is-system-running*' => Process::result(output: 'running'),
        '*/opt/yak-plugins/.hash*' => Process::result('', '', 1),
        '*' => Process::result(),
    ]);

    app(IncusSandboxManager::class)->create($task, $repository);

    expect(implode("\n", pluginCommands()))->toMatch('~tmp/yak-plugins-\w+\.tar\.gz~');
});

it('puts plugins in the thread runner start, re-pushing only when the hash differs', function () {
    ($this->install)('a@acme');
    $hash = app(SandboxPluginBundle::class)->hash();
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'opus']);
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph-test');
    $commands = new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class));

    foreach ([$hash, 'stale'] as $installed) {
        fakePluginSandbox($installed);
        app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));
        $commands->startRunner($thread, ClaudeAccount::factory()->create(), null, 'x');
        $pushed = str_contains(implode("\n", pluginCommands()), 'incus file push');

        expect($pushed)->toBe($installed === 'stale');
    }

    $starts = array_column(app(BrokerStreams::class)->commands('threads:' . $thread->id), 'start');
    expect($starts[0]['plugins'])->toBe([['type' => 'local', 'path' => '/opt/yak-plugins/a']]);
});

it('leaves plugins out of the thread runner start without any', function () {
    $thread = Thread::factory()->create(['sandbox_container' => 'thread-1', 'sandbox_state' => 'running', 'model' => 'opus']);
    $placeholders = Mockery::mock(AuthProxyPlaceholders::class);
    $placeholders->shouldReceive('issue')->andReturn('yakph-test');
    app(SandboxManager::class)->queueExecResult(Process::result("2: eth0    inet 10.100.0.7/24 scope global eth0\n"));

    (new ThreadCommands(app(BrokerStreams::class), app(SandboxManager::class), $placeholders, app(ClaudeModelCatalog::class), app(RunnerDelivery::class)))
        ->startRunner($thread, ClaudeAccount::factory()->create(), null, 'x');

    expect(app(BrokerStreams::class)->commands('threads:' . $thread->id)[0]['start'])->not->toHaveKey('plugins');
});

it('puts plugins in the one-shot run start only when there are some', function (bool $withPlugin) {
    $withPlugin && ($this->install)('a@acme');
    fakePluginSandbox(null);
    $request = new AgentRunRequest(prompt: 'p', systemPrompt: 's', containerName: 'yak-review-1', timeoutSeconds: 60, maxBudgetUsd: 5.0, maxTurns: 5, model: 'sonnet', task: YakTask::factory()->create(), account: ClaudeAccount::factory()->create());

    $method = new ReflectionMethod(OneShotRuns::class, 'startRunner');
    $line = $method->invoke(app(OneShotRuns::class), $request, 'yakph-test');

    expect($line['start']['permissionMode'])->toBe('bypassPermissions');
    expect(array_key_exists('plugins', $line['start']))->toBe($withPlugin);
    $withPlugin && expect($line['start']['plugins'])->toBe([['type' => 'local', 'path' => '/opt/yak-plugins/a']]);
})->with([true, false]);
