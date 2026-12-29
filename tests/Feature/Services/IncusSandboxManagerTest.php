<?php

use App\Enums\DeploymentStatus;
use App\Enums\GitHubVisibility;
use App\Enums\TaskStatus;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\BranchDeployment;
use App\Models\Connection;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\SandboxTemplateCopy;
use App\Models\User;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\TemplateCopies;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Process\ProcessResult;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config()->set('yak.sandbox.base_version', 2);
});

/**
 * Pull the ordered list of commands recorded by Process::fake(), so tests
 * can assert one command ran before another rather than merely that both ran.
 *
 * @return array<int, string>
 */
function recordedCommands(): array
{
    $factory = Process::getFacadeRoot();

    $reflection = new ReflectionProperty($factory, 'recorded');
    $reflection->setAccessible(true);

    return array_map(
        fn (array $pair) => (string) $pair[0]->command,
        $reflection->getValue($factory),
    );
}

/**
 * Find the index of the first recorded command containing the given needle.
 */
function firstCommandIndexContaining(string $needle): int
{
    foreach (recordedCommands() as $index => $command) {
        if (str_contains($command, $needle)) {
            return $index;
        }
    }

    return -1;
}

it('reports containerExists based on incus info exit code', function () {
    Process::fake([
        'incus info *alive*' => Process::result(exitCode: 0),
        'incus info *dead*' => Process::result(exitCode: 1),
    ]);

    $manager = app(IncusSandboxManager::class);

    expect($manager->containerExists('alive'))->toBeTrue();
    expect($manager->containerExists('dead'))->toBeFalse();
});

it('reclaims a stale container before creating a new one', function () {
    $repo = Repository::factory()->create([
        'slug' => 'demo',
        'sandbox_snapshot' => 'yak-tpl-demo/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'demo']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 0),
        "incus delete {$container} --force 2>/dev/null" => Process::result(exitCode: 0),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertRan("incus delete {$container} --force 2>/dev/null");
});

it('gives the sandbox no claude config mount and no credentials', function () {
    $repo = Repository::factory()->create([
        'slug' => 'demo',
        'sandbox_snapshot' => 'yak-tpl-demo/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'demo']);
    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertDidntRun(fn ($p) => str_contains($p->command, 'raw.idmap'));
    Process::assertDidntRun(fn ($p) => str_contains($p->command, 'device add') && str_contains($p->command, ' claude disk'));
    Process::assertDidntRun(fn ($p) => str_contains($p->command, '.credentials.json'));
});

it('skips reclaim when no stale container is present', function () {
    $repo = Repository::factory()->create([
        'slug' => 'clean',
        'sandbox_snapshot' => 'yak-tpl-clean/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'clean']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertNotRan("incus delete {$container} --force 2>/dev/null");
});

it('normalizes /workspace ownership to yak when creating a sandbox', function () {
    $repo = Repository::factory()->create([
        'slug' => 'chown-fix',
        'sandbox_snapshot' => 'yak-tpl-chown-fix/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'chown-fix']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertRan(fn ($process) => str_contains($process->command, "incus exec '{$container}' -- bash -c 'chown -R yak:yak '\\''/workspace'\\'''")
        && ! str_contains($process->command, 'sudo -u yak'));
});

it('installs a global gitignore that excludes .yak-artifacts from every sandbox commit', function () {
    $repo = Repository::factory()->create([
        'slug' => 'gitignore-fix',
        'sandbox_snapshot' => 'yak-tpl-gitignore-fix/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'gitignore-fix']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    // The command is double-shell-escaped: the inner payload's single quotes
    // become '\'' once wrapped again by buildExecCommand.
    Process::assertRan(fn ($process) => str_contains($process->command, "mkdir -p '\\''/home/yak/.config/git'\\''")
        && str_contains($process->command, "'\\''.yak-artifacts/'\\''")
        && str_contains($process->command, "> '\\''/home/yak/.config/git/ignore'\\''")
        && str_contains($process->command, 'sudo -u yak'));
});

it('runs sandbox commands as the yak user by default', function () {
    Process::fake(['*' => Process::result(exitCode: 0)]);

    app(IncusSandboxManager::class)->run('box', 'git status');

    Process::assertRan(fn ($process) => str_contains($process->command, "incus exec 'box' -- sudo -u yak -H bash -c 'git status'"));
});

it('passes the environment as incus exec flags and preserves it through sudo', function () {
    Process::fake(['*' => Process::result(exitCode: 0)]);

    app(IncusSandboxManager::class)->run('box', 'bash setup.sh', env: ['NPM_TOKEN' => 'tok en']);

    Process::assertRan(fn ($process) => str_contains($process->command, "incus exec 'box' --env 'NPM_TOKEN=tok en' -- sudo -u yak --preserve-env='NPM_TOKEN'")
        && ! str_contains($process->command, "bash -c 'bash setup.sh' tok"));
});

it('runs sandbox commands as root when asRoot is set', function () {
    Process::fake(['*' => Process::result(exitCode: 0)]);

    app(IncusSandboxManager::class)->run('box', 'chown -R yak:yak /home/yak/.claude', asRoot: true);

    Process::assertRan(fn ($process) => str_contains($process->command, "incus exec 'box' -- bash -c 'chown -R yak:yak /home/yak/.claude'")
        && ! str_contains($process->command, 'sudo -u yak'));
});

it('considers a template up to date when stored version matches config', function () {
    $repo = Repository::factory()->create(['sandbox_base_version' => 2]);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repo))->toBeTrue();
});

it('considers a repo up to date when it has no template at all', function () {
    $repo = Repository::factory()->pendingSetup()->create();

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repo))->toBeTrue();
});

it('flags legacy templates (null version, snapshot set) as drifted', function () {
    $repo = Repository::factory()->create([
        'sandbox_snapshot' => 'yak-tpl-legacy/ready',
        'sandbox_base_version' => null,
    ]);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repo))->toBeFalse();
});

it('flags a template as outdated when the stored version is behind config', function () {
    $repo = Repository::factory()->create(['sandbox_base_version' => 1]);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repo))->toBeFalse();
});

it('keeps a template built before extras existed current when the installation has no extras', function () {
    $repo = Repository::factory()->create(['sandbox_base_version' => 2, 'sandbox_base_extras_hash' => null]);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repo))->toBeTrue();
});

it('flags a template as outdated when the installation extras changed', function () {
    config()->set('yak.sandbox.base_extras_hash', 'newhash00000');
    $repo = Repository::factory()->create(['sandbox_base_version' => 2, 'sandbox_base_extras_hash' => 'oldhash00000']);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repo))->toBeFalse();
});

it('flags a template as outdated when the installation added extras', function () {
    config()->set('yak.sandbox.base_extras_hash', 'newhash00000');
    $repo = Repository::factory()->create(['sandbox_base_version' => 2, 'sandbox_base_extras_hash' => null]);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repo))->toBeFalse();
});

it('destroys the template and resets repo state when invalidateTemplate is called', function () {
    $repo = Repository::factory()->create([
        'slug' => 'to-invalidate',
        'setup_status' => 'ready',
        'sandbox_snapshot' => 'yak-tpl-to-invalidate/ready',
        'sandbox_base_version' => 1,
    ]);

    Process::fake([
        'incus delete yak-tpl-to-invalidate --force 2>/dev/null' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->invalidateTemplate($repo);

    Process::assertRan('incus delete yak-tpl-to-invalidate --force 2>/dev/null');

    $repo->refresh();
    expect($repo->sandbox_snapshot)->toBeNull();
    expect($repo->sandbox_base_version)->toBeNull();
    expect($repo->sandbox_base_extras_hash)->toBeNull();
    expect($repo->setup_status)->toBe('pending');
});

it('wraps non-root sandbox commands with --preserve-env so passthrough vars survive sudo', function () {
    config()->set('yak.agent_passthrough_env', 'NODE_AUTH_TOKEN,NPM_TOKEN');

    Process::fake([
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->run('task-1', 'echo hello');

    Process::assertRan(function ($p) {
        return str_contains($p->command, "sudo -u yak --preserve-env='NODE_AUTH_TOKEN,NPM_TOKEN' -H bash -c");
    });
});

it('omits --preserve-env when agent_passthrough_env is empty', function () {
    config()->set('yak.agent_passthrough_env', '');

    Process::fake([
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->run('task-1', 'echo hello');

    Process::assertRan(function ($p) {
        return str_contains($p->command, 'sudo -u yak -H bash -c');
    });
});

it('runs root commands without a sudo wrapper so container env pass through untouched', function () {
    config()->set('yak.agent_passthrough_env', 'NODE_AUTH_TOKEN');

    Process::fake([
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->run('task-1', 'chown -R yak:yak /workspace', asRoot: true);

    Process::assertRan(function ($p) {
        return str_contains($p->command, "incus exec 'task-1' -- bash -c")
            && ! str_contains($p->command, 'sudo -u yak');
    });
});

it('forwards agent_passthrough_env vars into the container via incus config set environment.*', function () {
    config()->set('yak.agent_passthrough_env', 'NODE_AUTH_TOKEN,NPM_TOKEN');
    putenv('NODE_AUTH_TOKEN=ghp_test');
    putenv('NPM_TOKEN=npm_secret');

    $repo = Repository::factory()->create([
        'slug' => 'envrepo',
        'sandbox_snapshot' => 'yak-tpl-envrepo/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'envrepo']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertRan(fn ($p) => str_contains($p->command, "incus config set '{$container}' 'environment.NODE_AUTH_TOKEN'='ghp_test'"));
    Process::assertRan(fn ($p) => str_contains($p->command, "incus config set '{$container}' 'environment.NPM_TOKEN'='npm_secret'"));

    putenv('NODE_AUTH_TOKEN');
    putenv('NPM_TOKEN');
});

it('skips passthrough env when agent_passthrough_env is empty', function () {
    config()->set('yak.agent_passthrough_env', '');

    $repo = Repository::factory()->create([
        'slug' => 'noenv',
        'sandbox_snapshot' => 'yak-tpl-noenv/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'noenv']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertNotRan(fn ($p) => str_contains($p->command, 'environment.'));
});

it('skips passthrough entries whose env var is not defined on the host', function () {
    config()->set('yak.agent_passthrough_env', 'DEFINED_VAR,MISSING_VAR');
    putenv('DEFINED_VAR=hello');
    putenv('MISSING_VAR');  // ensure unset

    $repo = Repository::factory()->create([
        'slug' => 'partial',
        'sandbox_snapshot' => 'yak-tpl-partial/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'partial']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertRan(fn ($p) => str_contains($p->command, 'environment.DEFINED_VAR'));
    Process::assertNotRan(fn ($p) => str_contains($p->command, 'environment.MISSING_VAR'));

    putenv('DEFINED_VAR');
});

it('pushes the host yak-browser bundle and makes it executable when creating a sandbox', function () {
    $bundlePath = base_path('sandbox-tools/yak-browser/dist/yak-browser.js');
    @mkdir(dirname($bundlePath), 0755, true);
    file_put_contents($bundlePath, "#!/usr/bin/env node\nconsole.log('test');\n");

    $repo = Repository::factory()->create([
        'slug' => 'browser-push',
        'sandbox_snapshot' => 'yak-tpl-browser-push/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'browser-push']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertRan(fn ($p) => str_contains($p->command, 'incus file push')
        && str_contains($p->command, 'yak-browser.js')
        && str_contains($p->command, "{$container}/usr/local/bin/yak-browser"));

    Process::assertRan(fn ($p) => str_contains($p->command, "incus exec '{$container}' -- bash -c 'chmod +x /usr/local/bin/yak-browser'")
        && ! str_contains($p->command, 'sudo -u yak'));
});

it('logs a warning and continues creating the sandbox when the yak-browser bundle is missing', function () {
    $bundlePath = base_path('sandbox-tools/yak-browser/dist/yak-browser.js');
    $backup = null;
    if (file_exists($bundlePath)) {
        $backup = $bundlePath . '.bak-' . uniqid();
        rename($bundlePath, $backup);
    }

    try {
        $repo = Repository::factory()->create([
            'slug' => 'browser-missing',
            'sandbox_snapshot' => 'yak-tpl-browser-missing/ready',
            'sandbox_base_version' => 2,
        ]);
        $task = YakTask::factory()->create(['repo' => 'browser-missing']);

        $container = "task-{$task->id}";

        Log::shouldReceive('channel')->with('yak')->andReturnSelf();
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'yak-browser bundle missing'))
            ->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        Process::fake([
            "incus info *{$container}*" => Process::result(exitCode: 1),
            'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
            'incus copy *' => Process::result(exitCode: 0),
            'incus config *' => Process::result(exitCode: 0),
            'incus start *' => Process::result(exitCode: 0),
            "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
            "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
            'incus exec *' => Process::result(exitCode: 0),
            'incus file *' => Process::result(exitCode: 0),
            '*' => Process::result(exitCode: 0),
        ]);

        $result = app(IncusSandboxManager::class)->create($task, $repo);

        expect($result)->toBe($container);

        // No file push for yak-browser should have happened.
        Process::assertNotRan(fn ($p) => str_contains($p->command, 'yak-browser.js'));
        Process::assertNotRan(fn ($p) => str_contains($p->command, 'chmod +x /usr/local/bin/yak-browser'));
    } finally {
        if ($backup !== null) {
            rename($backup, $bundlePath);
        }
    }
});

it('logs a warning and continues when pushing the yak-browser bundle fails', function () {
    $bundlePath = base_path('sandbox-tools/yak-browser/dist/yak-browser.js');
    @mkdir(dirname($bundlePath), 0755, true);
    if (! file_exists($bundlePath)) {
        file_put_contents($bundlePath, "#!/usr/bin/env node\nconsole.log('test');\n");
    }

    $repo = Repository::factory()->create([
        'slug' => 'browser-pushfail',
        'sandbox_snapshot' => 'yak-tpl-browser-pushfail/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'browser-pushfail']);

    $container = "task-{$task->id}";

    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('info')->zeroOrMoreTimes();
    Log::shouldReceive('warning')
        ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'yak-browser hot-update failed'))
        ->atLeast()->once();
    Log::shouldReceive('warning')->zeroOrMoreTimes();

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus file push *yak-browser.js*' => Process::result(exitCode: 1, errorOutput: 'network blip'),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    $result = app(IncusSandboxManager::class)->create($task, $repo);

    // create() should still return a container name despite the push failing.
    expect($result)->toBe($container);
});

it('pushes the host docker config.json into the sandbox and tightens permissions when present', function () {
    $dockerConfig = tempnam(sys_get_temp_dir(), 'yak-docker-');
    file_put_contents($dockerConfig, '{"auths":{"ghcr.io":{"auth":"dGVzdDp0ZXN0"}}}');
    config()->set('yak.sandbox.docker_config_source', $dockerConfig);

    $repo = Repository::factory()->create([
        'slug' => 'docker-auth',
        'sandbox_snapshot' => 'yak-tpl-docker-auth/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'docker-auth']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    try {
        app(IncusSandboxManager::class)->create($task, $repo);

        // mkdir runs as root so the push into /home/yak/.docker doesn't fail.
        Process::assertRan(fn ($p) => str_contains($p->command, "incus exec '{$container}' -- bash -c 'mkdir -p /home/yak/.docker'")
            && ! str_contains($p->command, 'sudo -u yak'));

        Process::assertRan(fn ($p) => str_contains($p->command, 'incus file push')
            && str_contains($p->command, escapeshellarg($dockerConfig))
            && str_contains($p->command, "'{$container}'/home/yak/.docker/config.json"));

        Process::assertRan(fn ($p) => str_contains($p->command, 'chown -R yak:yak /home/yak/.docker')
            && str_contains($p->command, 'chmod 600 /home/yak/.docker/config.json'));
    } finally {
        @unlink($dockerConfig);
    }
});

it('skips pushing the docker config when the host source file is missing', function () {
    $missing = sys_get_temp_dir() . '/yak-docker-missing-' . uniqid() . '.json';
    config()->set('yak.sandbox.docker_config_source', $missing);

    $repo = Repository::factory()->create([
        'slug' => 'no-docker-auth',
        'sandbox_snapshot' => 'yak-tpl-no-docker-auth/ready',
        'sandbox_base_version' => 2,
    ]);
    $task = YakTask::factory()->create(['repo' => 'no-docker-auth']);

    $container = "task-{$task->id}";

    Process::fake([
        "incus info *{$container}*" => Process::result(exitCode: 1),
        'incus snapshot list *' => Process::result(output: 'ready,', exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus config *' => Process::result(exitCode: 0),
        'incus start *' => Process::result(exitCode: 0),
        "incus exec {$container} -- systemctl is-system-running 2>/dev/null" => Process::result(output: 'running', exitCode: 0),
        "incus exec {$container} -- docker info 2>/dev/null" => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
        'incus file *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->create($task, $repo);

    Process::assertNotRan(fn ($p) => str_contains($p->command, '/home/yak/.docker/config.json'));
    Process::assertNotRan(fn ($p) => str_contains($p->command, 'mkdir -p /home/yak/.docker'));
});

it('stamps the current base_version on the repo when promoting to a template', function () {
    config()->set('yak.sandbox.base_extras_hash', 'abc123def456');
    $repo = Repository::factory()->create([
        'slug' => 'promote',
        'sandbox_snapshot' => null,
        'sandbox_base_version' => null,
        'current_template_version' => 0,
    ]);
    $task = YakTask::factory()->create(['repo' => 'promote']);

    Process::fake([
        'incus delete yak-tpl-promote --force 2>/dev/null' => Process::result(exitCode: 0),
        'incus stop *' => Process::result(exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus snapshot create *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    $ref = app(IncusSandboxManager::class)->promoteToTemplate("task-{$task->id}", $repo);

    expect($ref)->toBe('yak-tpl-promote/ready-v1');

    $repo->refresh();
    expect($repo->sandbox_base_version)->toBe(2);
    expect($repo->sandbox_base_extras_hash)->toBe('abc123def456');
    expect($repo->current_template_version)->toBe(1);
    expect($repo->sandbox_snapshot)->toBe('yak-tpl-promote/ready-v1');
});

it('strips the claude device and idmap from the source container before promoting it to a template', function () {
    $container = 'task-promote-strip';

    $repo = Repository::factory()->create([
        'slug' => 'promote-strip',
        'sandbox_snapshot' => null,
        'sandbox_base_version' => null,
        'current_template_version' => 0,
    ]);

    Process::fake([
        'incus delete yak-tpl-promote-strip --force 2>/dev/null' => Process::result(exitCode: 0),
        'incus stop *' => Process::result(exitCode: 0),
        'incus copy *' => Process::result(exitCode: 0),
        'incus snapshot create *' => Process::result(exitCode: 0),
        '*' => Process::result(exitCode: 0),
    ]);

    app(IncusSandboxManager::class)->promoteToTemplate($container, $repo);

    Process::assertRan(fn ($p) => str_contains($p->command, "incus config device remove {$container} claude")
        && str_contains($p->command, '2>/dev/null'));

    Process::assertRan(fn ($p) => str_contains($p->command, "incus config unset {$container} raw.idmap")
        && str_contains($p->command, '2>/dev/null'));

    $removeDeviceIndex = firstCommandIndexContaining("incus config device remove {$container} claude");
    $unsetIdmapIndex = firstCommandIndexContaining("incus config unset {$container} raw.idmap");
    $copyIndex = firstCommandIndexContaining("incus copy {$container} yak-tpl-promote-strip");

    expect($removeDeviceIndex)->toBeGreaterThanOrEqual(0);
    expect($unsetIdmapIndex)->toBeGreaterThanOrEqual(0);
    expect($copyIndex)->toBeGreaterThan($removeDeviceIndex);
    expect($copyIndex)->toBeGreaterThan($unsetIdmapIndex);
});

it('builds streamExec argv with no shell wrapper so proc_terminate reaches incus directly', function () {
    config()->set('yak.agent_passthrough_env', 'NODE_AUTH_TOKEN,NPM_TOKEN');

    $manager = app(IncusSandboxManager::class);
    $reflection = new ReflectionClass($manager);
    $method = $reflection->getMethod('buildExecArgv');
    $method->setAccessible(true);

    $argv = $method->invoke($manager, 'task-42', 'echo hi', false);

    // Argv is executed directly (proc_open array form). The first token
    // must be `incus` — not `sh` / `bash` — so PHP's child pid IS the
    // incus process and proc_terminate signals hit it.
    expect($argv[0])->toBe('incus');
    expect($argv)->toContain('task-42');
    expect($argv)->toContain('sudo', '-u', 'yak', '-H', 'bash', '-c', 'echo hi');
    expect($argv)->toContain('--preserve-env=NODE_AUTH_TOKEN,NPM_TOKEN');
});

it('builds streamExec argv without sudo when run as root', function () {
    $manager = app(IncusSandboxManager::class);
    $reflection = new ReflectionClass($manager);
    $method = $reflection->getMethod('buildExecArgv');
    $method->setAccessible(true);

    $argv = $method->invoke($manager, 'task-42', 'echo hi', true);

    expect($argv)->toBe(['incus', 'exec', 'task-42', '--', 'bash', '-c', 'echo hi']);
});

it('cleanupStale deletes deploy-* containers with no branch_deployments row', function () {
    $listOutput = "deploy-orphan,STOPPED\ndeploy-orphan-running,RUNNING\n";

    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result(exitCode: 0, output: $listOutput),
        'incus delete *' => Process::result(exitCode: 0),
    ]);

    $deleted = app(IncusSandboxManager::class)->cleanupStale();

    expect($deleted)->toBe(2);
    Process::assertRan(fn ($p) => str_contains($p->command, 'incus delete deploy-orphan --force'));
    Process::assertRan(fn ($p) => str_contains($p->command, 'incus delete deploy-orphan-running --force'));
});

it('cleanupStale deletes deploy-* containers whose row is Destroyed', function () {
    $repo = Repository::factory()->create();
    BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-dead',
        'status' => DeploymentStatus::Destroyed,
    ]);

    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result(exitCode: 0, output: "deploy-dead,STOPPED\n"),
        'incus delete *' => Process::result(exitCode: 0),
    ]);

    $deleted = app(IncusSandboxManager::class)->cleanupStale();

    expect($deleted)->toBe(1);
    Process::assertRan(fn ($p) => str_contains($p->command, 'incus delete deploy-dead --force'));
});

it('cleanupStale deletes script-* containers made more than 15 minutes ago and keeps newer ones', function () {
    $old = 'script-' . now()->subMinutes(16)->getTimestamp() . '-abcd1234';
    $new = 'script-' . now()->subMinutes(5)->getTimestamp() . '-efgh5678';

    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result(exitCode: 0, output: "{$old},RUNNING\n{$new},RUNNING\n"),
        'incus delete *' => Process::result(exitCode: 0),
    ]);

    $deleted = app(IncusSandboxManager::class)->cleanupStale();

    expect($deleted)->toBe(1);
    Process::assertRan(fn ($p) => str_contains($p->command, "incus delete {$old} --force"));
    Process::assertNotRan(fn ($p) => str_contains($p->command, "incus delete {$new}"));
});

it('cleanupStale leaves active deploy-* containers alone', function () {
    $repo = Repository::factory()->create();

    foreach ([
        'deploy-running' => DeploymentStatus::Running,
        'deploy-hibernated' => DeploymentStatus::Hibernated,
        'deploy-starting' => DeploymentStatus::Starting,
        'deploy-failed' => DeploymentStatus::Failed,
    ] as $name => $status) {
        BranchDeployment::factory()->for($repo)->create([
            'container_name' => $name,
            'status' => $status,
        ]);
    }

    $listOutput = "deploy-running,RUNNING\ndeploy-hibernated,STOPPED\ndeploy-starting,RUNNING\ndeploy-failed,STOPPED\n";

    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result(exitCode: 0, output: $listOutput),
        'incus delete *' => Process::result(exitCode: 0),
    ]);

    $deleted = app(IncusSandboxManager::class)->cleanupStale();

    expect($deleted)->toBe(0);
    Process::assertDidntRun(fn ($p) => str_contains($p->command, 'incus delete deploy-'));
});

/**
 * Push the MCP config with a fake Process and return the JSON that would
 * land in the sandbox, read while the pushed file still exists.
 *
 * @return array<string, mixed>
 */
function pushedMcpConfig(array $hostConfig): array
{
    $hostPath = (string) tempnam(sys_get_temp_dir(), 'host-mcp-');
    file_put_contents($hostPath, json_encode($hostConfig));
    config()->set('yak.mcp_config_path', $hostPath);

    $pushed = null;
    Process::fake(function (PendingProcess $process) use (&$pushed) {
        if (preg_match("/incus file push '([^']+)'/", (string) $process->command, $matches) === 1) {
            $pushed = json_decode((string) file_get_contents($matches[1]), true);
        }

        return Process::result();
    });

    app(IncusSandboxManager::class)->pushMcpConfig('yak-task-1');
    unlink($hostPath);

    return $pushed;
}

it('does not write Linear into the sandbox file, because the connection serves it', function () {
    LinearOauthConnection::factory()->create(['access_token' => 'lin_app_token']);

    $config = pushedMcpConfig(['mcpServers' => ['context7' => ['command' => 'npx']]]);

    expect($config)->toBe(['mcpServers' => ['context7' => ['command' => 'npx']]])
        ->and(json_encode($config))->not->toContain('lin_app_token');
});

it('leaves out a server with the same name as an active connection', function () {
    Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics']);
    Connection::factory()->create(['name' => 'Docs', 'slug' => 'docs', 'is_active' => false]);

    $config = pushedMcpConfig(['mcpServers' => ['analytics' => ['type' => 'http', 'url' => 'https://a.test'], 'docs' => ['command' => 'npx'], 'context7' => ['command' => 'npx']]]);

    expect(array_keys($config['mcpServers']))->toBe(['docs', 'context7']);
});

it('leaves out a server whose connection has not read its tools yet', function () {
    Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics', 'tools' => null, 'tools_checked_at' => null]);

    $config = pushedMcpConfig(['mcpServers' => ['analytics' => ['type' => 'http', 'url' => 'https://a.test']]]);

    expect($config['mcpServers'])->toBe([]);
});

it('never writes the token of a server whose connection has rules, also when that connection is off, unread or removed', function (array $rules, array $state) {
    $connection = Connection::factory()->create(['name' => 'Google Analytics', 'slug' => 'google-analytics', 'tools' => null, 'tools_checked_at' => null, ...$rules, 'is_active' => $state['is_active']]);

    if ($state['is_removed']) {
        $this->actingAs(User::factory()->admin()->create())->delete(route('connections.destroy', $connection))->assertRedirect();
    }

    $config = pushedMcpConfig(['mcpServers' => ['google_analytics' => ['type' => 'http', 'url' => 'https://a.test', 'headers' => ['Authorization' => 'Bearer host-token']], 'context7' => ['command' => 'npx']]]);

    expect(array_keys($config['mcpServers']))->toBe(['context7'])->and(json_encode($config))->not->toContain('host-token');
})->with([
    'sensitive' => [['is_sensitive' => true]],
    'for chosen people' => [['access' => 'chosen']],
    'with personal accounts' => [['account_mode' => 'personal']],
    'with a list of allowed tools' => [['allowed_tools' => ['read_*']]],
])->with([
    'on, tools not read' => [['is_active' => true, 'is_removed' => false]],
    'off' => [['is_active' => false, 'is_removed' => false]],
    'removed' => [['is_active' => true, 'is_removed' => true]],
]);

it('pushes the host MCP config unchanged when Linear is not connected', function () {
    $config = pushedMcpConfig(['mcpServers' => ['context7' => ['command' => 'npx']]]);

    expect($config)->toBe(['mcpServers' => ['context7' => ['command' => 'npx']]]);
});

it('hands the pushed MCP config to the yak user', function () {
    pushedMcpConfig(['mcpServers' => []]);

    Process::assertRan(fn (PendingProcess $process) => str_contains((string) $process->command, 'chown yak:yak /home/yak/mcp-config.json'));
});

it('keeps a linear server of the host MCP config only until the open Linear connection has read its tools', function () {
    LinearOauthConnection::factory()->create();
    $host = ['mcpServers' => ['linear' => ['type' => 'http', 'url' => 'https://example.test']]];

    expect(pushedMcpConfig($host)['mcpServers'])->toHaveKey('linear');

    $linear = Connection::query()->sole();
    $linear->update(['is_sensitive' => true]);
    expect(pushedMcpConfig($host)['mcpServers'])->toBe([]);

    $linear->update(['is_sensitive' => false, 'tools' => [['name' => 'list_issues', 'description' => '', 'inputSchema' => []]]]);
    expect(pushedMcpConfig($host)['mcpServers'])->toBe([]);
});

it('keeps a linear server of the host MCP config while Linear is not connected', function () {
    $config = pushedMcpConfig(['mcpServers' => ['linear' => ['type' => 'http', 'url' => 'https://example.test']]]);

    expect($config['mcpServers']['linear'])->toBe(['type' => 'http', 'url' => 'https://example.test']);
});

it('copies the sandbox of a task to its server, saves the server and returns the joined name', function () {
    [$task, $repo] = taskWithCopyOnRunner();
    fakeSandboxStart();

    $name = app(IncusSandboxManager::class)->create($task, $repo, false, 'runner-1');

    expect($name)->toBe("runner-1:task-{$task->id}")
        ->and($task->fresh()->sandbox_host)->toBe('runner-1');
});

it('copies the sandbox of a task on the main server with the command it always had', function () {
    $repo = Repository::factory()->create(['slug' => 'demo', 'sandbox_snapshot' => 'yak-tpl-demo/ready', 'sandbox_base_version' => 2]);
    $task = YakTask::factory()->create(['repo' => 'demo']);
    Process::fake(['incus info *' => Process::result(exitCode: 1), '*systemctl is-system-running*' => Process::result(output: 'running'), '*' => Process::result()]);

    $name = app(IncusSandboxManager::class)->create($task, $repo, false);

    expect($name)->toBe("task-{$task->id}")
        ->and($task->fresh()->sandbox_host)->toBe('local')
        ->and(recordedCommands())->toContain("incus copy yak-tpl-demo/ready task-{$task->id}");
});

it('starts no command for a sandbox on a server that does not answer', function () {
    $repo = Repository::factory()->create(['slug' => 'demo', 'sandbox_snapshot' => 'yak-tpl-demo/ready']);
    $task = YakTask::factory()->create(['repo' => 'demo']);
    Process::fake();
    $manager = app(IncusSandboxManager::class);

    expect(fn () => $manager->create($task, $repo, false, 'runner-9'))->toThrow(SandboxServerUnreachable::class)
        ->and($manager->containerExists('runner-9:task-1'))->toBeFalse();

    $manager->destroy('runner-9:task-1');

    Process::assertNothingRan();
    expect($task->fresh()->sandbox_host)->toBeNull();
});

it('names the sandbox of a task with the server it runs on', function () {
    $manager = app(IncusSandboxManager::class);

    expect($manager->containerName(YakTask::factory()->create(['id' => 55, 'sandbox_host' => 'runner-1'])))->toBe('runner-1:task-55')
        ->and($manager->containerName(YakTask::factory()->create(['id' => 56, 'sandbox_host' => null])))->toBe('task-56');
});

it('destroys a sandbox on the server that holds it', function () {
    reachableServer('runner-1');
    Process::fake();

    app(IncusSandboxManager::class)->destroy('runner-1:task-55');

    Process::assertRan('incus delete runner-1:task-55 --force 2>/dev/null');
});

it('cleanupStale deletes stopped and orphaned task containers of a reachable runner by their joined name', function () {
    reachableServer('runner-1');
    config()->set('yak.sandbox.servers', 'runner-1,runner-2');
    YakTask::factory()->create(['id' => 8, 'status' => TaskStatus::Running, 'sandbox_host' => 'runner-1']);
    YakTask::factory()->create(['id' => 7, 'status' => TaskStatus::Failed, 'sandbox_host' => 'runner-1']);
    YakTask::factory()->create(['id' => 6, 'status' => TaskStatus::Cancelled, 'sandbox_host' => 'runner-1']);
    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result(''),
        "'incus' 'list' 'runner-1:' *" => Process::result("task-9,STOPPED\ntask-8,RUNNING\ntask-7,RUNNING\ntask-6,RUNNING\ndeploy-1,STOPPED\nyak-thread-3,STOPPED\n"),
        '*' => Process::result(),
    ]);

    $deleted = app(IncusSandboxManager::class)->cleanupStale();

    expect($deleted)->toBe(3);
    Process::assertRan(['incus', 'delete', 'runner-1:task-9', '--force']);
    Process::assertRan(['incus', 'delete', 'runner-1:task-7', '--force']);
    Process::assertRan(['incus', 'delete', 'runner-1:task-6', '--force']);
    Process::assertNotRan(['incus', 'delete', 'runner-1:task-8', '--force']);
    Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'deploy-1') && str_contains(implode(' ', (array) $process->command), 'delete'));
    Process::assertNotRan(fn ($process) => str_contains(implode(' ', (array) $process->command), 'runner-2'));
});

it('cleanupStale goes on with the next server when a listing fails', function () {
    reachableServer('runner-1');
    reachableServer('runner-2');
    config()->set('yak.sandbox.servers', 'runner-1,runner-2');
    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result(exitCode: 1),
        "'incus' 'list' 'runner-1:' *" => Process::result(exitCode: 1),
        "'incus' 'list' 'runner-2:' *" => Process::result("task-9,STOPPED\n"),
        '*' => Process::result(),
    ]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(1);
    Process::assertRan(['incus', 'delete', 'runner-2:task-9', '--force']);
});

it('cleanupStale deletes nothing of a runner whose names are not exact task names', function () {
    reachableServer('runner-1');
    config()->set('yak.sandbox.servers', 'runner-1');
    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result(''),
        "'incus' 'list' 'runner-1:' *" => Process::result("task-9; touch /tmp/x,STOPPED\ntask-9\$(id),STOPPED\ntask-9\n,STOPPED\n"),
        '*' => Process::result(),
    ]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(0);
    Process::assertNotRan(fn ($process) => in_array('delete', (array) $process->command, true));
});

it('cleanupStale leaves a server whose delete times out and goes on with the next one', function () {
    Exceptions::fake();
    reachableServer('runner-1');
    reachableServer('runner-2');
    config()->set('yak.sandbox.servers', 'runner-1,runner-2');
    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result(''),
        "'incus' 'list' 'runner-1:' *" => Process::result("task-8,STOPPED\ntask-9,STOPPED\n"),
        "'incus' 'list' 'runner-2:' *" => Process::result("task-9,STOPPED\n"),
        "'incus' 'delete' 'runner-1:task-8' *" => fn () => throw new ProcessTimedOutException(
            new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1),
            new ProcessResult(new Symfony\Component\Process\Process(['x'])),
        ),
        '*' => Process::result(),
    ]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(1);
    Process::assertNotRan(['incus', 'delete', 'runner-1:task-9', '--force']);
    Process::assertRan(['incus', 'delete', 'runner-2:task-9', '--force']);
    Exceptions::assertReportedCount(1);
});

it('cleanupStale deletes the sandbox of a task that moved to another server and keeps the current one', function (?string $current, string|array $leftover, string|array $kept) {
    reachableServer('runner-1');
    config()->set('yak.sandbox.servers', 'runner-1');
    YakTask::factory()->create(['id' => 8, 'status' => TaskStatus::Running, 'sandbox_host' => $current]);
    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result("task-8,RUNNING\n"),
        "'incus' 'list' 'runner-1:' *" => Process::result("task-8,RUNNING\n"),
        '*' => Process::result(),
    ]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(1);
    Process::assertRan($leftover);
    Process::assertNotRan($kept);
})->with([
    'moved to the main server' => ['local', ['incus', 'delete', 'runner-1:task-8', '--force'], 'incus delete task-8 --force'],
    'an empty server is the main server' => [null, ['incus', 'delete', 'runner-1:task-8', '--force'], 'incus delete task-8 --force'],
    'moved to a runner' => ['runner-1', 'incus delete task-8 --force', ['incus', 'delete', 'runner-1:task-8', '--force']],
]);

it('cleanupStale keeps a stopped sandbox that a task still makes on that server', function (string $server) {
    reachableServer('runner-1');
    config()->set('yak.sandbox.servers', 'runner-1');
    YakTask::factory()->create(['id' => 8, 'status' => TaskStatus::Running, 'sandbox_host' => $server]);
    Process::fake([
        'incus list --format csv -c n,s 2>/dev/null' => Process::result($server === 'local' ? "task-8,STOPPED\n" : ''),
        "'incus' 'list' 'runner-1:' *" => Process::result($server === 'runner-1' ? "task-8,STOPPED\n" : ''),
        '*' => Process::result(),
    ]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(0);
})->with(['local', 'runner-1']);

/** @return array{YakTask, Repository} a task and a repository with a template that runner-1 holds */
function taskWithCopyOnRunner(): array
{
    reachableServer('runner-1');
    config()->set('yak.sandbox.base_extras_hash', '');
    config()->set('yak.agent_passthrough_env', 'YAK_TEST_TOKEN');
    putenv('YAK_TEST_TOKEN=secret');

    $repository = Repository::factory()->create(['slug' => 'demo', 'sandbox_snapshot' => 'yak-tpl-demo/ready-v1', 'sandbox_base_version' => 2]);
    SandboxTemplateCopy::factory()->ready()->create([
        'repository_id' => $repository->id,
        'source' => 'yak-tpl-demo/ready-v1',
        'container' => "yak-tpl-demo-r{$repository->id}-v1",
    ]);

    return [YakTask::factory()->create(['repo' => 'demo']), $repository];
}

function fakeSandboxStart(?Closure $onCopy = null): void
{
    Process::fake(function (PendingProcess $process) use ($onCopy) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        if (str_starts_with($command, 'incus copy') && $onCopy !== null) {
            return $onCopy();
        }

        return match (true) {
            str_starts_with($command, 'incus info') => Process::result(exitCode: 1),
            str_contains($command, 'is-system-running') => Process::result(output: 'running'),
            default => Process::result(output: str_contains($command, 'snapshot list') ? 'ready,' : ''),
        };
    });
}

/** @return list<string> */
function commandsAsText(): array
{
    return array_values(array_map(
        fn (string $command): string => str_replace("'", '', $command),
        recordedCommands(),
    ));
}

afterEach(fn () => putenv('YAK_TEST_TOKEN'));

it('runs the same commands for the main server as without additional servers', function () {
    [$task, $repository] = taskWithCopyOnRunner();
    config()->set('yak.sandbox.docker_config_source', '/nonexistent');
    config()->set('yak.mcp_config_path', null);
    fakeSandboxStart();

    app(IncusSandboxManager::class)->create($task, $repository, false);

    $name = "task-{$task->id}";
    $sudo = "incus exec {$name} -- sudo -u yak --preserve-env=YAK_TEST_TOKEN -H bash -c";
    $bundle = base_path('sandbox-tools/yak-browser/dist/yak-browser.js');

    expect(commandsAsText())->toBe([
        "incus info {$name}",
        "incus copy yak-tpl-demo/ready-v1 {$name}",
        "incus config set {$name} limits.cpu=4 limits.memory=8GB",
        "incus config device set {$name} root size=30GB 2>/dev/null",
        "incus config set {$name} environment.YAK_TEST_TOKEN=secret",
        "incus start {$name}",
        "incus exec {$name} -- systemctl is-system-running 2>/dev/null",
        "incus exec {$name} -- docker info 2>/dev/null",
        // The bundle is built, not committed.
        ...(file_exists($bundle) ? [
            "{$sudo} sha256sum /usr/local/bin/yak-browser 2>/dev/null",
            "incus file push {$bundle} {$name}/usr/local/bin/yak-browser",
            "incus exec {$name} -- bash -c chmod +x /usr/local/bin/yak-browser",
        ] : []),
        "incus exec {$name} -- bash -c chown -R yak:yak \\/workspace\\",
        "{$sudo} mkdir -p \\/home/yak/.config/git\\ && printf \\%s\n\\ \\# Managed by Yak - do not edit.\\ \\# Yak collects these out-of-band and attaches them to the PR.\\ \\.yak-artifacts/\\ > \\/home/yak/.config/git/ignore\\",
    ]);
});

it('clones from the copy of a runner and names the sandbox there in every command', function () {
    [$task, $repository] = taskWithCopyOnRunner();
    fakeSandboxStart();

    app(IncusSandboxManager::class)->create($task, $repository, false, 'runner-1');

    $name = "runner-1:task-{$task->id}";
    $commands = commandsAsText();

    expect($commands)->toContain("incus copy runner-1:yak-tpl-demo-r{$repository->id}-v1/ready {$name}", "incus start {$name}");

    foreach ($commands as $command) {
        expect($command)->toContain($name);
    }
});

it('copies nothing to a runner without a usable copy', function () {
    [$task, $repository] = taskWithCopyOnRunner();
    SandboxTemplateCopy::query()->delete();
    fakeSandboxStart();

    expect(fn () => app(IncusSandboxManager::class)->create($task, $repository, false, 'runner-1'))
        ->toThrow(SandboxCommandFailed::class, 'No template copy of demo is ready on runner-1.');

    Process::assertDidntRun(fn ($process) => str_contains((string) $process->command, 'incus copy'));
});

it('destroys the sandbox when its copy is revoked while Incus clones it', function () {
    [$task, $repository] = taskWithCopyOnRunner();
    fakeSandboxStart(onCopy: function () use ($repository) {
        app(TemplateCopies::class)->revoke($repository);

        return Process::result();
    });

    expect(fn () => app(IncusSandboxManager::class)->create($task, $repository, false, 'runner-1'))
        ->toThrow(SandboxCommandFailed::class);

    Process::assertRan("incus delete runner-1:task-{$task->id} --force 2>/dev/null");
    Process::assertDidntRun(fn ($process) => is_string($process->command)
        && (str_contains($process->command, 'incus start') || str_contains($process->command, 'environment.')));
});

it('keeps what Incus wrote on a runner out of the error', function (string $failing) {
    [$task, $repository] = taskWithCopyOnRunner();
    Process::fake(fn (PendingProcess $process) => str_starts_with(is_array($process->command) ? implode(' ', $process->command) : $process->command, $failing)
        ? Process::result(errorOutput: 'text from the runner', exitCode: 1)
        : Process::result(exitCode: str_starts_with((string) (is_array($process->command) ? '' : $process->command), 'incus info') ? 1 : 0));

    expect(fn () => app(IncusSandboxManager::class)->create($task, $repository, false, 'runner-1'))
        ->toThrow(function (SandboxCommandFailed $exception): void {
            expect($exception->getMessage())->toBe('The sandbox could not be made on runner-1.')
                ->and($exception->getPrevious()?->getMessage())->toContain('text from the runner');
        });
})->with(['incus copy', 'incus start']);

/** The text of an exception and of everything it chains. */
function chainText(Throwable $exception): string
{
    $text = '';

    for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
        $text .= $current->getMessage() . "\n";
    }

    return $text;
}

/** @param array<string, Closure> $failures keyed by a part of the command */
function fakeFailingSandboxStart(array $failures): void
{
    Process::fake(function (PendingProcess $process) use ($failures) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        foreach ($failures as $part => $failure) {
            if (str_contains($command, $part)) {
                return $failure($process);
            }
        }

        return match (true) {
            str_starts_with($command, 'incus info') => Process::result(exitCode: 1),
            str_contains($command, 'is-system-running') => Process::result(output: 'running'),
            default => Process::result(),
        };
    });
}

function hangs(): Closure
{
    return fn (PendingProcess $process) => throw new ProcessTimedOutException(
        new Symfony\Component\Process\Exception\ProcessTimedOutException(
            Symfony\Component\Process\Process::fromShellCommandline((string) (is_array($process->command) ? implode(' ', $process->command) : $process->command))->setTimeout(1),
            Symfony\Component\Process\Exception\ProcessTimedOutException::TYPE_GENERAL,
        ),
        new ProcessResult(Symfony\Component\Process\Process::fromShellCommandline('true')),
    );
}

function fails(): Closure
{
    return fn () => Process::result(errorOutput: 'bad value secret', exitCode: 1);
}

function creationError(Repository $repository, YakTask $task, string $server, bool $isLimited = false): Throwable
{
    try {
        app(IncusSandboxManager::class)->create($task, $repository, $isLimited, $server);
    } catch (Throwable $exception) {
        return $exception;
    }

    throw new RuntimeException('The sandbox was made.');
}

it('names only the variable and the place when setting it fails or hangs', function (string $server, Closure $failure, bool $isTimeout) {
    [$task, $repository] = taskWithCopyOnRunner();
    $logged = [];
    Log::listen(function ($message) use (&$logged): void {
        $logged[] = $message->message . json_encode($message->context);
    });
    fakeFailingSandboxStart(['environment.YAK_TEST_TOKEN' => $failure]);

    $exception = creationError($repository, $task, $server);

    expect($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->isTimeout)->toBe($isTimeout)
        ->and($exception->isServerFault)->toBeTrue()
        ->and(chainText($exception))->toContain('YAK_TEST_TOKEN', $server === 'local' ? "task-{$task->id}" : $server)
        ->not->toContain('secret', 'config set')
        ->and(implode("\n", $logged))->not->toContain('secret');
})->with(['local', 'runner-1'])->with([
    'failing' => [fails(), false],
    'hanging' => [hangs(), true],
]);

it('wraps a hang and sends no delete to a server that hangs', function (string $part) {
    [$task, $repository] = taskWithCopyOnRunner();
    fakeFailingSandboxStart([$part => hangs()]);

    $exception = creationError($repository, $task, 'runner-1');

    expect($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->isTimeout)->toBeTrue();
    Process::assertDidntRun(fn ($process) => str_contains((string) (is_string($process->command) ? $process->command : ''), 'incus delete'));
})->with(['incus info', 'incus copy', 'environment.YAK_TEST_TOKEN', 'incus start']);

it('removes the half copy a failed copy left on a runner, and keeps the error when that delete hangs', function (string $part) {
    [$task, $repository] = taskWithCopyOnRunner();
    $deletes = [];
    fakeFailingSandboxStart([$part => fails(), 'incus delete' => function (PendingProcess $process) use (&$deletes) {
        $deletes[] = $process->command;

        return hangs()($process);
    }]);

    $exception = creationError($repository, $task, 'runner-1');

    expect($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->isTimeout)->toBeFalse()
        ->and($exception->getPrevious()?->getMessage())->toContain("Incus command failed: {$part}");
    expect($deletes)->toBe(["incus delete runner-1:task-{$task->id} --force 2>/dev/null"]);
})->with(['incus copy', 'incus start']);

it('cuts what a runner wrote', function () {
    [$task, $repository] = taskWithCopyOnRunner();
    fakeFailingSandboxStart(['incus start' => fn () => Process::result(errorOutput: str_repeat('x', 50_000), exitCode: 1)]);

    $exception = creationError($repository, $task, 'runner-1');

    expect(strlen((string) $exception->getPrevious()?->getMessage()))->toBeLessThan(11_000);
});

it('destroys the sandbox when another copy is usable after the clone', function () {
    [$task, $repository] = taskWithCopyOnRunner();
    fakeSandboxStart(onCopy: function () use ($repository) {
        $repository->newQuery()->whereKey($repository->id)->update(['sandbox_snapshot' => 'yak-tpl-demo/ready-v2']);
        SandboxTemplateCopy::factory()->ready()->create([
            'repository_id' => $repository->id,
            'source' => 'yak-tpl-demo/ready-v2',
            'container' => "yak-tpl-demo-r{$repository->id}-v2",
        ]);

        return Process::result();
    });

    $exception = creationError($repository, $task, 'runner-1');

    expect($exception->getMessage())->toBe('The template copy on runner-1 changed during the clone.')
        ->and($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->isServerFault)->toBeFalse();
    Process::assertRan("incus delete runner-1:task-{$task->id} --force 2>/dev/null");
});

it('gives no private access on a runner to a repository that is public now', function (bool $duringCopy) {
    [$task, $repository] = taskWithCopyOnRunner();
    $publish = fn () => Repository::query()->whereKey($repository->id)->update(['github_visibility' => GitHubVisibility::Public, 'sandbox_built_limited' => true]);
    $duringCopy || $publish();
    fakeSandboxStart(onCopy: $duringCopy ? function () use ($publish) {
        $publish();

        return Process::result();
    } : null);

    $exception = creationError($repository, $task, 'runner-1');

    expect($exception->getMessage())->toBe('demo is public now, so it gets no sandbox with private access.')
        ->and($exception)->toBeInstanceOf(SandboxNotCreated::class)
        ->and($exception->isServerFault)->toBeFalse();
    Process::assertDidntRun(fn ($process) => is_string($process->command)
        && (str_contains($process->command, 'incus start') || str_contains($process->command, 'environment.')));
})->with(['before the copy' => false, 'during the copy' => true]);

it('sweeps the finished sandboxes of the main server without a server prefix', function () {
    config()->set('yak.sandbox.servers', '');
    $stopped = YakTask::factory()->create(['status' => TaskStatus::Success, 'sandbox_host' => 'local']);
    $running = YakTask::factory()->create(['status' => TaskStatus::Failed, 'sandbox_host' => null]);
    $live = YakTask::factory()->create(['status' => TaskStatus::Running, 'sandbox_host' => null]);
    Process::fake(['incus list *' => Process::result(output: "task-{$stopped->id},STOPPED\ntask-{$running->id},RUNNING\ntask-{$live->id},RUNNING\n"), '*' => Process::result()]);

    expect(app(IncusSandboxManager::class)->cleanupStale())->toBe(2)
        ->and(recordedCommands())->toBe([
            'incus list --format csv -c n,s 2>/dev/null',
            "incus delete task-{$stopped->id} --force",
            "incus delete task-{$running->id} --force",
        ]);
});
