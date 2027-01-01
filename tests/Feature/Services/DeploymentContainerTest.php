<?php

use App\Channels\GitHub\AppService;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\PreviewCommandFailed;
use App\Exceptions\PreviewStartTooSlow;
use App\Exceptions\TemplateUnavailable;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Services\DeploymentContainerManager;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process as SystemProcess;

/**
 * @param  array<string, mixed>  $manifest
 * @param  array<string, mixed>  $repository
 */
function containerDeployment(array $manifest = [], array $repository = [], string $container = 'deploy-42'): BranchDeployment
{
    return BranchDeployment::factory()->for(Repository::factory()->create(['preview_manifest' => $manifest, ...$repository]))
        ->create(['container_name' => $container, 'template_version' => 3]);
}

function containerManager(): DeploymentContainerManager
{
    return app(DeploymentContainerManager::class);
}

/**
 * Incus answers every command, without a repo hook unless the given fakes say otherwise.
 *
 * @param  array<string, mixed>  $first
 */
function fakeContainer(array $first = []): void
{
    Process::fake($first + [
        'incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result(exitCode: 1),
        'incus list *' => Process::result('deploy-42,"172.17.0.1 (docker0)' . "\n" . '10.0.0.42 (eth0)"'),
        '*' => Process::result(),
    ]);
}

it('clones the template version the deployment was made for and takes the shared claude login off the copy', function () {
    Process::fake();
    $deployment = containerDeployment(repository: ['slug' => 'example-repo', 'current_template_version' => 9]);

    containerManager()->createFromTemplate($deployment);

    Process::assertRan('incus copy yak-tpl-example-repo/ready-v3 deploy-42');
    Process::assertRan('incus config device remove deploy-42 claude 2>/dev/null');
    Process::assertRan('incus config unset deploy-42 raw.idmap 2>/dev/null');
});

it('fails when the template cannot be cloned', function () {
    Process::fake(['incus copy *' => Process::result(errorOutput: 'no space', exitCode: 1)]);

    expect(fn () => containerManager()->createFromTemplate(containerDeployment()))
        ->toThrow(RuntimeException::class, 'Failed to clone template snapshot: no space');
});

it('refuses to clone while setup rebuilds the template, without reporting it', function (string $setupStatus, string $reason) {
    Process::fake();
    $repository = Repository::factory()->pendingSetup()->create(['setup_status' => $setupStatus]);
    $deployment = BranchDeployment::factory()->for($repository)->create();

    expect(fn () => containerManager()->createFromTemplate($deployment))->toThrow(TemplateUnavailable::class, $reason);

    expect(new TemplateUnavailable)->toBeInstanceOf(ShouldntReport::class);
    Process::assertNothingRan();
})->with([
    'setup running' => ['running', 'being set up again'],
    'setup failed' => ['failed', 'setup of this repo failed'],
]);

it('starts the container, runs the cold start and probes the port of the preview file', function () {
    fakeYakFiles(['preview.yml' => "port: 8080\nhealth_probe_path: /up\ncold_start: docker compose up -d\n"]);
    fakeContainer();
    Http::fake(['10.0.0.42:8080/up' => Http::response('ok')]);
    $deployment = containerDeployment(['port' => 3000, 'health_probe_path' => '/health']);

    expect(containerManager()->start($deployment))->toBe('10.0.0.42');

    Process::assertRan('incus start deploy-42');
    Process::assertRan(fn ($process) => str_contains($process->command, 'docker compose up -d'));
    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'git checkout'));
    Http::assertSentCount(1);
    expect($deployment->logs()->where('phase', 'health_probe')->value('message'))->toBe('GET /up')
        ->and($deployment->fresh()->preview_manifest['port'])->toBe(8080);
});

it('keeps probing until the app answers with success', function (bool $isRefused) {
    fakeContainer(['incus start *' => Process::result(errorOutput: 'Error: The instance is already running', exitCode: 1)]);
    Http::fake(['10.0.0.42:81/' => Http::sequence()
        ->pushResponse($isRefused ? Http::failedConnection('cURL error 7') : Http::response('boot', 503))
        ->push('ok')]);

    expect(containerManager()->start(containerDeployment(['port' => 81, 'health_probe_path' => '/', 'health_probe_timeout_seconds' => 5])))->toBe('10.0.0.42');

    Http::assertSentCount(2);
})->with(['the connection is refused' => true, 'the app answers 503' => false]);

it('gives up on the health probe at the deadline of the start', function () {
    fakeContainer();
    Http::fake(['10.0.0.42:81/up' => Http::response('ok')]);
    $deployment = containerDeployment(['port' => 81, 'health_probe_path' => '/up', 'health_probe_timeout_seconds' => 1]);

    expect(fn () => containerManager()->start($deployment, deadline: now()->getTimestamp()))
        ->toThrow(DeploymentStartTimeoutException::class, 'Health probe never returned 2xx at http://10.0.0.42:81/up');

    Http::assertNothingSent();
});

it('fails when the container does not start', function () {
    fakeContainer(['incus start *' => Process::result(errorOutput: 'no such pool', exitCode: 1)]);

    expect(fn () => containerManager()->start(containerDeployment()))
        ->toThrow(RuntimeException::class, 'Failed to start container: no such pool');
});

it('starts nothing while another change holds the container', function () {
    config()->set('yak.deployments.container_lock_wait_seconds', 15);
    config()->set('yak.deployments.container_lock_budget_seconds', 100);
    fakeContainer(['incus list *' => Process::result('STOPPED')]);
    $deployment = containerDeployment();
    Cache::lock("deployment-container:{$deployment->id}", 1500)->get();
    $startedAt = now()->getTimestamp();

    expect(fn () => containerManager()->start($deployment))
        ->toThrow(RuntimeException::class, 'The container deploy-42 is busy with another change; it did not become free within 100 seconds.');

    // It waited as long as the budget allows, and not past it.
    expect(now()->getTimestamp() - $startedAt)->toBeGreaterThanOrEqual(45)->toBeLessThanOrEqual(100);
    Process::assertDidntRun('incus start deploy-42');
});

it('refreshes to the given commit before it probes', function () {
    $isRefreshed = false;
    fakeContainer(['*recreate-on-new-port*' => function () use (&$isRefreshed) {
        $isRefreshed = true;

        return Process::result();
    }]);
    Http::fake(['10.0.0.42:8090/up' => function () use (&$isRefreshed) {
        expect($isRefreshed)->toBeTrue();

        return Http::response('ok');
    }]);
    $deployment = containerDeployment(['port' => 8090, 'health_probe_path' => '/up', 'checkout_refresh' => 'recreate-on-new-port']);

    containerManager()->start($deployment, 'branch-sha');

    expect($deployment->fresh()->current_commit_sha)->toBe('branch-sha');
    Http::assertSentCount(1);
});

it('checks out the commit, runs the refresh of the recipe as yak and logs each step', function () {
    fakeContainer(['*composer install*' => Process::result("installed\n\n")]);
    $deployment = containerDeployment(['port' => 9100, 'checkout_refresh' => 'composer install', 'checkout_refresh_timeout_seconds' => 10]);
    $deployment->update(['dirty' => true]);

    containerManager()->applyCheckoutRefresh($deployment, 'abcdef1234567890');

    $logs = $deployment->logs()->orderBy('id')->get();
    expect($logs->pluck('phase')->all())->toBe(['reclaim_workspace', 'fetch', 'checkout', 'refresh'])
        ->and($logs[2]->message)->toBe('$ cd /workspace && git checkout --force abcdef1234567890')
        ->and($logs[3]->message)->toBe('$ composer install')
        ->and($logs[3]->level)->toBe('info')
        ->and($logs[3]->output())->toBe('installed')
        ->and($logs[3]->metadata['exit_code'])->toBe(0)
        ->and($logs[3]->metadata['duration_ms'])->toBeInt()
        ->and($deployment->fresh()->current_commit_sha)->toBe('abcdef1234567890')
        ->and($deployment->fresh()->dirty)->toBeFalse()
        ->and($deployment->fresh()->preview_manifest['port'])->toBe(9100);

    Process::assertRan(fn ($process) => str_contains($process->command, 'git fetch --all --prune') && str_contains($process->command, 'sudo -u yak -H bash -c') && $process->timeout === 10);
    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'credential.https://github.com.helper'));
});

it('runs the preview hook of the repo in place of the recipe refresh', function () {
    fakeContainer(['incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result()]);

    containerManager()->applyCheckoutRefresh(containerDeployment(['checkout_refresh' => 'FALLBACK_SHOULD_NOT_RUN']), 'sha1234');

    Process::assertRan(fn ($process) => str_contains($process->command, '/workspace/.yak/preview.sh sha1234'));
    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'FALLBACK_SHOULD_NOT_RUN'));
});

it('gives the container a fresh read token before the fetch and keeps it out of commands and logs', function () {
    fakeContainer();
    config()->set('yak.channels.github.installation_id', 4242);
    $github = $this->mock(AppService::class);
    $github->shouldReceive('installationAccountLogin')->with(4242)->andReturn('acme');
    $github->shouldReceive('installationPermissions')->with(4242)->andReturn([]);
    $github->shouldReceive('listInstallationRepositories')->with(4242)->andReturn([]);
    $github->shouldReceive('getScopedInstallationToken')->once()
        ->with(4242, ['widgets'], ['contents' => 'read', 'metadata' => 'read'])
        ->andReturn('ghs_fresh_token_xyz');
    $deployment = containerDeployment(repository: ['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);

    containerManager()->applyCheckoutRefresh($deployment, 'sha123');

    Process::assertRan(fn ($process) => str_contains($process->command, 'credential.https://github.com.helper') && str_contains((string) $process->input, 'ghs_fresh_token_xyz'));
    // An error of a command holds its command line, so the token is not part of any.
    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'ghs_fresh_token_xyz'));
    expect($deployment->logs()->get()->map(fn ($log) => $log->message . $log->output())->implode(''))->not->toContain('ghs_fresh_token_xyz');
});

it('logs a failed step and reports it unless the command belongs to the repo', function (string $failing, string $phase, bool $isReported) {
    fakeContainer(["*{$failing}*" => Process::result(output: 'some stdout', errorOutput: "\e[31mboom\e[0m on {$phase}", exitCode: 1)]);
    $deployment = containerDeployment(['cold_start' => 'docker compose up', 'checkout_refresh' => 'composer install']);
    $thrown = null;

    try {
        containerManager()->start($deployment, 'new-sha');
    } catch (RuntimeException|PreviewCommandFailed $exception) {
        $thrown = $exception;
    }

    expect(trim((string) $thrown?->getMessage()))->toBe("Command failed in container deploy-42 (phase={$phase}): boom on {$phase}")
        ->and($thrown instanceof ShouldntReport)->toBe(! $isReported)
        ->and($thrown instanceof PreviewCommandFailed)->toBe(! $isReported);

    $log = $deployment->logs()->latest('id')->first();
    expect($log->phase)->toBe($phase)
        ->and($log->level)->toBe('error')
        ->and($log->output())->toContain('boom')
        ->and($log->metadata['exit_code'])->toBe(1);
})->with([
    'the cold start of the repo' => ['docker compose up', 'cold_start', false],
    'the fetch of Yak' => ['git fetch', 'fetch', true],
    'the refresh of the repo' => ['composer install', 'refresh', false],
]);

it('cuts a step at the deadline of the start and runs none after it', function () {
    fakeContainer();
    $deployment = containerDeployment(['checkout_refresh_timeout_seconds' => 10]);

    containerManager()->applyCheckoutRefresh($deployment, 'sha', deadline: now()->getTimestamp() + 4);

    Process::assertRan(fn ($process) => str_contains($process->command, 'git checkout') && $process->timeout === 4);

    fakeContainer();
    $late = containerDeployment(container: 'deploy-late');
    expect(fn () => containerManager()->applyCheckoutRefresh($late, 'sha', deadline: now()->getTimestamp()))->toThrow(PreviewStartTooSlow::class);
    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'deploy-late') && str_contains($process->command, 'git '));
});

it('reclaims for yak only what git manages, so ignored service data keeps its owner', function () {
    $directory = sys_get_temp_dir() . '/yak-reclaim-' . Str::random(8);
    File::makeDirectory("{$directory}/bin", recursive: true);
    File::put("{$directory}/bin/chown", "#!/bin/sh\nprintf '%s\\n' \"$@\" >> {$directory}/owned\n");
    chmod("{$directory}/bin/chown", 0755);
    $run = fn (string $script) => (new SystemProcess(['bash', '-c', $script], $directory, ['PATH' => "{$directory}/bin:" . getenv('PATH')]))->mustRun();
    $run('git init -q repo && cd repo && echo data > .gitignore && mkdir data && touch data/db tracked && mkdir ../plain && touch ../plain/file');

    $run(DeploymentContainerManager::reclaimWorkspaceCommand('repo'));
    $owned = File::lines("{$directory}/owned")->filter()->all();
    expect($owned)->toContain('./tracked')->not->toContain('./data/db');

    File::delete("{$directory}/owned");
    $run(DeploymentContainerManager::reclaimWorkspaceCommand('plain'));
    expect(File::lines("{$directory}/owned")->filter()->values()->all())->toBe(['-R', 'yak:yak', '.']);

    File::deleteDirectory($directory);
});

it('gets a commit that a force push took off every branch', function () {
    $directory = sys_get_temp_dir() . '/yak-fetch-' . Str::random(8);
    File::makeDirectory($directory);
    $run = fn (string $script): SystemProcess => tap(new SystemProcess(['bash', '-c', $script], $directory))->mustRun();
    $commit = 'git -C origin -c user.name=a -c user.email=a@example.com commit -q --allow-empty -m';
    $run("git init -q -b main origin && git -C origin config uploadpack.allowAnySHA1InWant true && {$commit} first && git clone -q origin workspace && {$commit} kept");
    $kept = trim($run('git -C origin rev-parse HEAD')->getOutput());
    $run("git -C origin reset -q --hard HEAD~1 && {$commit} forced");

    fakeContainer();
    containerManager()->applyCheckoutRefresh(containerDeployment(), $kept);

    foreach (['git fetch --all', 'git checkout --force'] as $part) {
        Process::assertRan(function ($process) use ($part, $run): bool {
            if (! str_contains($process->command, $part)) {
                return false;
            }

            $run(str_replace('/workspace', 'workspace', Str::after($process->command, 'sudo -u yak -H ')));

            return true;
        });
    }

    expect(trim($run('git -C workspace rev-parse HEAD')->getOutput()))->toBe($kept);
    File::deleteDirectory($directory);
});

it('stops a container with a time limit for a clean shutdown', function () {
    Process::fake();

    containerManager()->stop(containerDeployment());

    Process::assertRan('incus stop deploy-42 --timeout 60');
    Process::assertDidntRun('incus stop deploy-42 --force');
});

it('destroys the container, and takes a container that is gone as destroyed', function (string $error, int $exitCode, bool $fails) {
    Process::fake(['incus delete --force deploy-42' => Process::result(errorOutput: $error, exitCode: $exitCode)]);
    $destroy = fn () => containerManager()->destroy(containerDeployment());

    $fails ? expect($destroy)->toThrow(RuntimeException::class, "Failed to destroy container: {$error}") : $destroy();

    Process::assertRan('incus delete --force deploy-42');
})->with([
    'deleted' => ['', 0, false],
    'already gone' => ['Error: Not Found', 1, false],
    'refused' => ['Error: busy', 1, true],
]);

it('reads the eth0 address, with the server and the name as two arguments for a runner', function (string $name, string $command) {
    reachableServer('runner-1');
    fakeContainer(['incus list *' => Process::result('yak-thread-5,"172.17.0.1 (docker0)' . "\n" . '10.0.0.42 (eth0)"')]);

    expect(containerManager()->resolveContainerIp($name))->toBe('10.0.0.42');

    Process::assertRan($command);
})->with([
    'local' => ['yak-thread-5', 'incus list yak-thread-5 -c n,4 -f csv'],
    'runner' => ['runner-1:yak-thread-5', 'incus list runner-1: yak-thread-5 -c n,4 -f csv'],
]);

it('gives no address without an eth0 interface, a listing or a server that answers', function (string $name, string $output, int $exitCode) {
    Process::fake(['*' => Process::result($output, exitCode: $exitCode)]);

    expect(fn () => containerManager()->resolveContainerIp($name))->toThrow(DeploymentStartTimeoutException::class);
})->with([
    'docker address only' => ['deploy-42', 'deploy-42,172.17.0.1 (docker0)', 0],
    'listing failed' => ['deploy-42', 'deploy-42,10.0.0.1 (eth0)', 1],
    'runner that does not answer' => ['runner-9:deploy-42', 'deploy-42,10.0.0.1 (eth0)', 0],
]);
