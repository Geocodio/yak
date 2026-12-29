<?php

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

beforeEach(function () {
    config(['app.url' => 'https://yak.example.com/', 'yak.teleport.marketplace' => 'Acme/yak-fork']);
    $this->sandbox = sys_get_temp_dir() . '/yak-install-' . bin2hex(random_bytes(4));
    File::ensureDirectoryExists($this->sandbox . '/fakes');
    File::ensureDirectoryExists($this->sandbox . '/home');
});

afterEach(function () {
    File::deleteDirectory($this->sandbox);
});

function writeInstallExecutable(string $path, string $contents): void
{
    File::ensureDirectoryExists(dirname($path));
    File::put($path, $contents);
    chmod($path, 0755);
}

/**
 * Runs a command that sees only the fakes and links to the system tools the scripts need, never the programs or the
 * Claude Code settings of this machine.
 *
 * @param  list<string>  $command
 * @param  array<string, string>  $environment
 * @param  list<string>  $without  system tools to leave out
 */
function runInInstallSandbox(string $sandbox, array $command, array $environment = [], array $without = []): ProcessResult
{
    File::deleteDirectory($sandbox . '/tools');
    File::ensureDirectoryExists($sandbox . '/tools');
    $tools = ['cat', 'chmod', 'cp', 'cut', 'dirname', 'head', 'ls', 'mkdir', 'mktemp', 'mv', 'readlink', 'rm', 'sed', 'sha256sum', 'shasum', 'uname'];
    foreach (array_diff($tools, $without) as $tool) {
        $path = (new ExecutableFinder)->find($tool);
        if ($path !== null) {
            symlink($path, "{$sandbox}/tools/{$tool}");
        }
    }

    return Process::env([
        'PATH' => "{$sandbox}/fakes:{$sandbox}/tools",
        'HOME' => $sandbox . '/home',
        'CLAUDE_CONFIG_DIR' => false,
        'CLAUDE_CODE_PLUGIN_CACHE_DIR' => false,
        'FAKE_SANDBOX' => $sandbox,
        ...$environment,
    ])->run($command);
}

/** @param  array<string, string>  $environment */
function runInstallScript(string $sandbox, array $environment = []): ProcessResult
{
    File::put($sandbox . '/install.sh', test()->get(route('install'))->getContent());

    return runInInstallSandbox($sandbox, ['/bin/sh', $sandbox . '/install.sh'], $environment);
}

/** A claude that logs its calls and, on install, puts a plugin with its own logging yak where Claude Code would. */
function fakeClaude(string $sandbox): void
{
    writeInstallExecutable($sandbox . '/fakes/claude', <<<'SH'
#!/bin/sh
echo "claude $*" >> "$FAKE_SANDBOX/calls.log"
if [ "$1 $2" = "plugin install" ]; then
  root=${CLAUDE_CODE_PLUGIN_CACHE_DIR:-${CLAUDE_CONFIG_DIR:-$HOME/.claude}/plugins}
  mkdir -p "$root/cache/yak/yak/0.1.0/bin"
  printf '#!/bin/sh\necho "yak $*" >> "$FAKE_SANDBOX/calls.log"\n' > "$root/cache/yak/yak/0.1.0/bin/yak"
  chmod +x "$root/cache/yak/yak/0.1.0/bin/yak"
fi
SH);
}

it('serves a plain shell script to guests', function () {
    $response = $this->get(route('install'))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertDontSee('&#039;', false)
        ->assertDontSee('&quot;', false)
        ->assertDontSee('&amp;', false);

    expect($response->getContent())->toStartWith('#!/bin/sh');

    File::put($this->sandbox . '/install.sh', $response->getContent());
    expect(Process::run(['/bin/sh', '-n', $this->sandbox . '/install.sh'])->successful())->toBeTrue();
});

it('runs configured values as literal text', function () {
    $marketplace = "x'; echo pwned > '{$this->sandbox}/pwned'; '";
    $url = 'https://yak.example.com/$(echo sub)';
    config(['yak.teleport.marketplace' => $marketplace, 'app.url' => $url . '/']);
    fakeClaude($this->sandbox);

    runInstallScript($this->sandbox);

    expect(file_exists($this->sandbox . '/pwned'))->toBeFalse()
        ->and(File::get($this->sandbox . '/calls.log'))
        ->toContain("claude plugin marketplace add {$marketplace}\n")
        ->toContain("yak login --url {$url}\n");
});

it('adds the marketplace, installs the plugin, links yak and logs in', function (bool $isOnPath) {
    fakeClaude($this->sandbox);
    $path = "{$this->sandbox}/fakes:{$this->sandbox}/tools" . ($isOnPath ? ":{$this->sandbox}/home/.local/bin" : '');

    $result = runInstallScript($this->sandbox, ['PATH' => $path]);

    expect($result->successful())->toBeTrue($result->output() . $result->errorOutput())
        ->and(File::get($this->sandbox . '/calls.log'))->toBe(implode("\n", [
            'claude plugin marketplace add Acme/yak-fork',
            'claude plugin install yak@yak',
            'yak login --url https://yak.example.com',
        ]) . "\n")
        ->and(is_executable($this->sandbox . '/home/.local/bin/yak'))->toBeTrue()
        ->and(str_contains($result->output(), 'export PATH='))->toBe(! $isOnPath);
})->with(['not on the path yet' => false, 'already on the path' => true]);

it('looks for the plugin where Claude Code keeps it', function (array $environment, string $directory) {
    $environment = array_map(fn (string $value): string => $this->sandbox . $value, $environment);
    fakeClaude($this->sandbox);

    $result = runInstallScript($this->sandbox, $environment);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(file_exists($this->sandbox . $directory . '/cache/yak/yak/0.1.0/bin/yak'))->toBeTrue()
        ->and(File::get($this->sandbox . '/calls.log'))->toEndWith("yak login --url https://yak.example.com\n");
})->with([
    'default' => [[], '/home/.claude/plugins'],
    'config directory with a quote' => [['CLAUDE_CONFIG_DIR' => "/it's here"], "/it's here/plugins"],
    'plugin cache directory wins' => [['CLAUDE_CONFIG_DIR' => '/config', 'CLAUDE_CODE_PLUGIN_CACHE_DIR' => '/plugins'], '/plugins'],
]);

it('runs the newest plugin version that is still in use', function () {
    writeInstallExecutable($this->sandbox . '/fakes/claude', "#!/bin/sh\nexit 0\n");
    $cache = $this->sandbox . '/home/.claude/plugins/cache/yak/yak';
    foreach (['0.1.0' => 'old', '0.2.0' => 'new', '0.3.0' => 'orphaned'] as $version => $label) {
        writeInstallExecutable("{$cache}/{$version}/bin/yak", "#!/bin/sh\necho {$label}\n");
    }
    File::put("{$cache}/0.3.0/.orphaned_at", '');
    foreach (['0.1.0' => 100, '0.2.0' => 200, '0.3.0' => 300] as $version => $modified) {
        touch("{$cache}/{$version}", $modified);
    }
    runInstallScript($this->sandbox);
    $yak = [$this->sandbox . '/home/.local/bin/yak'];

    expect(trim(runInInstallSandbox($this->sandbox, $yak)->output()))->toBe('new');

    File::deleteDirectory($cache);
    $result = runInInstallSandbox($this->sandbox, $yak);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('The Yak plugin is not installed. Run: claude plugin install yak@yak');
});

it('stops before changing anything when claude is not installed', function () {
    $result = runInstallScript($this->sandbox);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('Claude Code is not installed. Install it first: https://code.claude.com/docs/en/setup')
        ->and(File::allFiles($this->sandbox . '/home', true))->toBe([])
        ->and(File::directories($this->sandbox . '/home'))->toBe([]);
});

it('stops when the plugin cannot be installed', function () {
    writeInstallExecutable($this->sandbox . '/fakes/claude', "#!/bin/sh\n[ \"\$2\" = install ] && exit 3\nexit 0\n");

    $result = runInstallScript($this->sandbox);

    expect($result->exitCode())->toBe(3)
        ->and(file_exists($this->sandbox . '/home/.local'))->toBeFalse()
        ->and($result->output())->not->toContain('Signing in');
});

/**
 * A plugin directory with the real launcher, a fixed platform, and a fake curl that serves a known binary.
 */
function launcherSandbox(string $sandbox, string $manifest = '{"name": "yak", "version": "9.9.9"}', string $system = 'Linux', string $machine = 'x86_64'): string
{
    $binary = "#!/bin/sh\necho downloaded \"\$@\"\n";
    writeInstallExecutable($sandbox . '/plugin/bin/yak', File::get(base_path('plugin/bin/yak')));
    File::ensureDirectoryExists($sandbox . '/plugin/.claude-plugin');
    File::put($sandbox . '/plugin/.claude-plugin/plugin.json', $manifest);
    File::put($sandbox . '/binary', $binary);
    File::put($sandbox . '/sums', hash('sha256', $binary) . "  yak-linux-x86_64\n" . hash('sha256', $binary) . "  yak-darwin-arm64\n");
    writeInstallExecutable($sandbox . '/fakes/uname', "#!/bin/sh\n[ \"\$1\" = -s ] && echo {$system} || echo {$machine}\n");
    writeInstallExecutable($sandbox . '/fakes/curl', <<<'SH'
#!/bin/sh
out=""; url=""
while [ $# -gt 0 ]; do
  case $1 in -o) out=$2; shift 2 ;; -*) shift ;; *) url=$1; shift ;; esac
done
echo "$url" >> "$FAKE_SANDBOX/curl.log"
case $url in
  */SHA256SUMS) cp "$FAKE_SANDBOX/sums" "$out" ;;
  *) cp "$FAKE_SANDBOX/binary" "$out" ;;
esac
SH);

    return $sandbox . '/plugin/bin/yak';
}

it('downloads the platform binary once, verifies it and runs it', function (string $system, string $machine, string $name) {
    $launcher = launcherSandbox($this->sandbox, system: $system, machine: $machine);
    symlink('plugin/bin/yak', $this->sandbox . '/link');

    foreach ([$this->sandbox . '/link', $launcher] as $path) {
        $result = runInInstallSandbox($this->sandbox, [$path, 'hello', 'two words']);

        expect($result->successful())->toBeTrue($result->errorOutput())
            ->and(trim($result->output()))->toBe('downloaded hello two words');
    }

    $release = 'https://github.com/Geocodio/yak/releases/download/cli-v9.9.9';
    expect(File::get($this->sandbox . '/curl.log'))->toBe("{$release}/{$name}\n{$release}/SHA256SUMS\n")
        ->and(glob($this->sandbox . '/plugin/bin/{,.}yak*', GLOB_BRACE))->toBe([$launcher, $this->sandbox . "/plugin/bin/{$name}"]);
})->with([
    ['Linux', 'amd64', 'yak-linux-x86_64'],
    ['Darwin', 'aarch64', 'yak-darwin-arm64'],
]);

it('discards a download it cannot trust', function (Closure $sabotage, string $message) {
    $launcher = launcherSandbox($this->sandbox);
    $sabotage($this->sandbox);

    $result = runInInstallSandbox($this->sandbox, [$launcher, 'hello']);

    expect($result->exitCode())->toBe(1)
        ->and($result->output())->toBe('')
        ->and($result->errorOutput())->toContain($message)
        ->and(array_values(array_diff(scandir($this->sandbox . '/plugin/bin'), ['.', '..'])))->toBe(['yak']);
})->with([
    'wrong checksum' => [fn (string $sandbox) => File::put($sandbox . '/sums', str_repeat('0', 64) . "  yak-linux-x86_64\n"), 'failed its checksum check'],
    'no checksum listed' => [fn (string $sandbox) => File::put($sandbox . '/sums', ''), 'failed its checksum check'],
    'failed download' => [fn (string $sandbox) => File::delete($sandbox . '/binary'), 'Could not download yak 9.9.9 from https://github.com/Geocodio/yak/releases/download/cli-v9.9.9.'],
]);

it('refuses a platform without a binary', function () {
    $launcher = launcherSandbox($this->sandbox, system: 'SunOS', machine: 'sparc');

    $result = runInInstallSandbox($this->sandbox, [$launcher]);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('yak does not support SunOS/sparc')
        ->and(file_exists($this->sandbox . '/curl.log'))->toBeFalse();
});

it('reads the release place from the plugin manifest', function () {
    $launcher = launcherSandbox($this->sandbox, '{"version": "1.2.3", "repository": "https://github.com/Acme/yak-fork"}');

    expect(runInInstallSandbox($this->sandbox, [$launcher])->successful())->toBeTrue()
        ->and(File::get($this->sandbox . '/curl.log'))->toStartWith('https://github.com/Acme/yak-fork/releases/download/cli-v1.2.3/yak-linux-x86_64');

    File::delete([$this->sandbox . '/curl.log', $this->sandbox . '/plugin/bin/yak-linux-x86_64']);
    File::put($this->sandbox . '/plugin/.claude-plugin/plugin.json', '{}');
    $result = runInInstallSandbox($this->sandbox, [$launcher]);

    expect($result->exitCode())->toBe(1)
        ->and($result->errorOutput())->toContain('Cannot read the plugin version from')
        ->and(file_exists($this->sandbox . '/curl.log'))->toBeFalse();
});

it('checks the download with shasum where sha256sum is missing', function () {
    $launcher = launcherSandbox($this->sandbox);
    $hash = hash_file('sha256', $this->sandbox . '/binary');
    writeInstallExecutable($this->sandbox . '/fakes/shasum', "#!/bin/sh\n[ \"\$1 \$2\" = '-a 256' ] && echo \"{$hash}  \$3\"\n");

    $result = runInInstallSandbox($this->sandbox, [$launcher, 'ok'], without: ['sha256sum', 'shasum']);

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and(trim($result->output()))->toBe('downloaded ok');
});
