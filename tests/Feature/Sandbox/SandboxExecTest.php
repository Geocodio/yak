<?php

use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\Process as SymfonyProcess;

it('runs a command in the sandbox as yak, or as root when asked', function (string $passthrough, bool $asRoot, array $env, string $expected) {
    config(['yak.agent_passthrough_env' => $passthrough]);
    Process::fake();

    app(IncusSandboxManager::class)->run('box', 'git status', asRoot: $asRoot, env: $env);

    Process::assertRan(fn ($process): bool => $process->command === $expected && $process->timeout === 600);
})->with([
    'as yak' => ['', false, [], "incus exec 'box' -- sudo -u yak -H bash -c 'git status'"],
    'as root' => ['NPM_TOKEN', true, [], "incus exec 'box' -- bash -c 'git status'"],
    'keeps the passthrough variables through sudo' => ['NODE_AUTH_TOKEN, NPM_TOKEN', false, [], "incus exec 'box' -- sudo -u yak --preserve-env='NODE_AUTH_TOKEN,NPM_TOKEN' -H bash -c 'git status'"],
    'with variables of the call' => ['A', false, ['B' => 'tok en'], "incus exec 'box' --env 'B=tok en' -- sudo -u yak --preserve-env='A,B' -H bash -c 'git status'"],
]);

it('passes the input and the time limit of the caller', function () {
    Process::fake();

    app(IncusSandboxManager::class)->run('box', 'cat', timeout: 7, input: 'hello');

    Process::assertRan(fn ($process): bool => $process->timeout === 7 && $process->input === 'hello');
});

it('builds the streaming command without a shell, so a stop reaches incus itself', function (string $passthrough, bool $asRoot, array $expected) {
    config(['yak.agent_passthrough_env' => $passthrough]);
    $manager = app(IncusSandboxManager::class);

    $argv = (new ReflectionMethod($manager, 'buildExecArgv'))->invoke($manager, 'task-42', 'echo hi', $asRoot);

    expect($argv)->toBe($expected);
})->with([
    'as yak' => ['NODE_AUTH_TOKEN, NPM_TOKEN', false, ['incus', 'exec', 'task-42', '--', 'sudo', '-u', 'yak', '--preserve-env=NODE_AUTH_TOKEN,NPM_TOKEN', '-H', 'bash', '-c', 'echo hi']],
    'as yak without variables' => [' , ', false, ['incus', 'exec', 'task-42', '--', 'sudo', '-u', 'yak', '-H', 'bash', '-c', 'echo hi']],
    'as root' => ['NPM_TOKEN', true, ['incus', 'exec', 'task-42', '--', 'bash', '-c', 'echo hi']],
]);

it('returns a failed result when the incus client is killed by a signal', function () {
    // A real process that dies of SIGTERM, as `incus exec` did when a stop reached it mid-command.
    Process::fake(['incus exec *' => fn () => (new SymfonyProcess(['sh', '-c', 'echo partial; kill -TERM $$']))->run()]);

    $result = app(IncusSandboxManager::class)->run('deploy-42', 'git fetch', timeout: 10);

    expect($result->failed())->toBeTrue()
        ->and($result->exitCode())->toBe(143)
        ->and($result->output())->toContain('partial');
});

it('says a container exists only when incus knows it', function (int $exitCode, bool $exists) {
    Process::fake(['incus info *' => Process::result(exitCode: $exitCode)]);

    expect(app(IncusSandboxManager::class)->containerExists('box'))->toBe($exists);
    Process::assertRan("incus info 'box'");
})->with([[0, true], [1, false]]);

it('names containers after the task and the repository, with the server of the task', function () {
    $manager = app(IncusSandboxManager::class);

    expect($manager->containerName(YakTask::factory()->create(['id' => 55, 'sandbox_host' => 'runner-1'])))->toBe('runner-1:task-55')
        ->and($manager->containerName(YakTask::factory()->create(['id' => 56, 'sandbox_host' => null])))->toBe('task-56')
        ->and($manager->templateName(Repository::factory()->make(['slug' => 'Example_Org//App.'])))->toBe('yak-tpl-example-org-app');
});
