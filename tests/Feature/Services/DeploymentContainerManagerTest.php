<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\PreviewCommandFailed;
use App\Exceptions\TemplateUnavailable;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewManifestResolver;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process as SystemProcess;

it('clones from the pinned template snapshot', function () {
    Process::fake();

    $repo = Repository::factory()->create([
        'slug' => 'example-repo',
        'current_template_version' => 5,
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
        'template_version' => 5,
    ]);

    app(DeploymentContainerManager::class)->createFromTemplate($deployment);

    Process::assertRan(fn ($process) => str_contains($process->command, 'incus copy yak-tpl-example-repo/ready-v5 deploy-42')
    );
});

it('refuses to clone while setup rebuilds the template, without reporting it', function (string $setupStatus, string $reason) {
    Process::fake();

    $repo = Repository::factory()->pendingSetup()->create([
        'slug' => 'example-repo',
        'current_template_version' => 8,
        'setup_status' => $setupStatus,
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
        'template_version' => 8,
    ]);

    expect(fn () => app(DeploymentContainerManager::class)->createFromTemplate($deployment))
        ->toThrow(TemplateUnavailable::class, $reason);

    expect(new TemplateUnavailable)->toBeInstanceOf(ShouldntReport::class);
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'incus copy'));
})->with([
    'setup running' => ['running', 'being set up again'],
    'setup failed' => ['failed', 'setup of this repo failed'],
]);

it('uses the deployment template_version (not repo current)', function () {
    Process::fake();

    $repo = Repository::factory()->create([
        'slug' => 'example-repo',
        'current_template_version' => 9,
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
        'template_version' => 3,
    ]);

    app(DeploymentContainerManager::class)->createFromTemplate($deployment);

    Process::assertRan(fn ($process) => str_contains($process->command, 'yak-tpl-example-repo/ready-v3')
    );
});

it('strips any claude credential device from the preview container after cloning the template', function () {
    Process::fake();

    $repo = Repository::factory()->create([
        'slug' => 'example-repo',
        'current_template_version' => 5,
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
        'template_version' => 5,
    ]);

    app(DeploymentContainerManager::class)->createFromTemplate($deployment);

    Process::assertRan(fn ($process) => str_contains($process->command, 'incus config device remove deploy-42 claude')
        && str_contains($process->command, '2>/dev/null'));
});

it('also unsets raw.idmap from the preview container after cloning the template', function () {
    Process::fake();

    $repo = Repository::factory()->create([
        'slug' => 'example-repo',
        'current_template_version' => 5,
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
        'template_version' => 5,
    ]);

    app(DeploymentContainerManager::class)->createFromTemplate($deployment);

    Process::assertRan(fn ($process) => str_contains($process->command, 'incus config unset deploy-42 raw.idmap')
        && str_contains($process->command, '2>/dev/null'));
});

it('starts the container, runs cold_start, polls health probe, and returns the ip', function () {
    Process::fake([
        'incus start deploy-42' => Process::result(exitCode: 0),
        "incus exec 'deploy-42' *" => Process::result(exitCode: 0, output: ''),
        'incus list deploy-42 *' => Process::result(exitCode: 0, output: <<<'CSV'
            deploy-42,"172.17.0.1 (docker0)
            10.0.0.42 (eth0)"
            CSV),
    ]);

    Http::fake([
        'http://10.0.0.42*' => Http::response('ok', 200),
    ]);

    $repo = Repository::factory()->create([
        'slug' => 'example-repo',
        'preview_manifest' => [
            'port' => 80,
            'health_probe_path' => '/up',
            'cold_start' => 'docker compose up -d',
            'health_probe_timeout_seconds' => 5,
            'cold_start_timeout_seconds' => 5,
        ],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
        'template_version' => 1,
    ]);

    $ip = app(DeploymentContainerManager::class)->start($deployment);

    expect($ip)->toBe('10.0.0.42');
    Process::assertRan(fn ($process) => str_contains($process->command, 'incus start deploy-42'));
    Process::assertRan(fn ($process) => str_contains($process->command, 'docker compose up -d'));
});

it('keeps polling the health probe when the connection is refused before the app binds', function () {
    Process::fake([
        'incus start *' => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0, output: ''),
        'incus list *' => Process::result(exitCode: 0, output: 'deploy-42,10.0.0.42 (eth0)'),
    ]);

    $callCount = 0;
    Http::fake(function () use (&$callCount) {
        $callCount++;
        if ($callCount < 3) {
            throw new ConnectionException('cURL error 7: Failed to connect');
        }

        return Http::response('ok', 200);
    });

    $repo = Repository::factory()->create([
        'preview_manifest' => [
            'port' => 80,
            'health_probe_path' => '/',
            'cold_start' => '',
            'health_probe_timeout_seconds' => 5,
        ],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create(['container_name' => 'deploy-42']);

    $ip = app(DeploymentContainerManager::class)->start($deployment);

    expect($ip)->toBe('10.0.0.42');
    expect($callCount)->toBeGreaterThanOrEqual(3);
});

it('raises when the health probe never goes green', function () {
    Process::fake([
        'incus start *' => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0, output: ''),
        'incus list *' => Process::result(exitCode: 0, output: 'deploy-x,10.0.0.42 (eth0)'),
    ]);

    Http::fake([
        'http://10.0.0.42*' => Http::response('no', 500),
    ]);

    $repo = Repository::factory()->create([
        'preview_manifest' => [
            'health_probe_path' => '/up',
            'health_probe_timeout_seconds' => 1,
            'cold_start_timeout_seconds' => 1,
        ],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create(['container_name' => 'deploy-x']);

    app(DeploymentContainerManager::class)->start($deployment);
})->throws(DeploymentStartTimeoutException::class);

it('refreshes to the given commit before probing, so the probe sees that commit\'s stack', function () {
    $refreshed = false;

    Process::fake([
        'incus start *' => Process::result(exitCode: 0),
        'incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result(exitCode: 1),
        '*recreate-on-new-port*' => function () use (&$refreshed) {
            $refreshed = true;

            return Process::result(exitCode: 0);
        },
        'incus exec *' => Process::result(exitCode: 0, output: ''),
        'incus list *' => Process::result(exitCode: 0, output: 'deploy-x,10.0.0.42 (eth0)'),
    ]);

    Http::fake(function () use (&$refreshed) {
        return $refreshed ? Http::response('ok', 200) : Http::response('template stack', 503);
    });

    $repo = Repository::factory()->create([
        'preview_manifest' => [
            'port' => 8090,
            'health_probe_path' => '/up',
            'checkout_refresh' => 'recreate-on-new-port',
            'health_probe_timeout_seconds' => 1,
            'cold_start_timeout_seconds' => 1,
            'checkout_refresh_timeout_seconds' => 1,
        ],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create(['container_name' => 'deploy-x']);

    app(DeploymentContainerManager::class)->start($deployment, 'branch-sha');

    expect($deployment->fresh()->current_commit_sha)->toBe('branch-sha');
    Http::assertSent(fn ($request) => $request->url() === 'http://10.0.0.42:8090/up');
});

it('injects a fresh installation token before fetching, without logging it', function () {
    Process::fake([
        'incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result(exitCode: 1),
        'incus exec *' => Process::result(exitCode: 0),
    ]);

    config()->set('yak.channels.github.installation_id', 4242);

    $github = $this->mock(GitHubAppService::class);
    $github->shouldReceive('installationAccountLogin')->with(4242)->andReturn('acme');
    $github->shouldReceive('installationPermissions')->with(4242)->andReturn([]);
    $github->shouldReceive('listInstallationRepositories')->with(4242)->andReturn([]);
    $github->shouldReceive('getScopedInstallationToken')
        ->with(4242, ['widgets'], ['contents' => 'read', 'metadata' => 'read'])
        ->once()
        ->andReturn('ghs_fresh_token_xyz');

    $repo = Repository::factory()->create([
        'slug' => 'acme/widgets',
        'github_full_name' => 'acme/widgets',
        'preview_manifest' => ['checkout_refresh_timeout_seconds' => 10],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-cred',
    ]);

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'sha123');

    Process::assertRan(fn ($p) => str_contains($p->command, 'credential.https://github.com.helper')
        && str_contains((string) $p->input, 'ghs_fresh_token_xyz')
    );
    // An error of a command holds its command line, so the token is not part of any.
    Process::assertDidntRun(fn ($p) => str_contains(is_array($p->command) ? implode(' ', $p->command) : $p->command, 'ghs_fresh_token_xyz'));

    // Token must never end up in deployment_logs
    foreach ($deployment->logs()->get() as $log) {
        expect($log->message)->not->toContain('ghs_fresh_token_xyz');
    }
});

it('skips credential injection when no installation_id is configured', function () {
    Process::fake([
        'incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result(exitCode: 1),
        'incus exec *' => Process::result(exitCode: 0),
    ]);

    config()->set('yak.channels.github.installation_id', 0);

    // GitHubAppService must NOT be resolved when installation_id is unset.
    $github = $this->mock(GitHubAppService::class);
    $github->shouldNotReceive('getScopedInstallationToken');

    $repo = Repository::factory()->create();
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-no-id',
    ]);

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'sha123');

    Process::assertDidntRun(fn ($p) => str_contains($p->command, 'credential.https://github.com.helper'));
});

it('runs git fetch + checkout and the manifest refresh', function () {
    Process::fake([
        'incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result(exitCode: 1),
        'incus exec *' => Process::result(exitCode: 0),
    ]);

    $repo = Repository::factory()->create([
        'preview_manifest' => [
            'checkout_refresh' => 'docker compose restart web',
            'checkout_refresh_timeout_seconds' => 10,
        ],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
        'dirty' => true,
    ]);

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'abcdef1234567890');

    Process::assertRan(fn ($p) => str_contains($p->command, 'git fetch --all --prune'));
    Process::assertRan(fn ($p) => str_contains($p->command, 'git checkout --force abcdef1234567890'));
    // Container exec must run as the `yak` user (workspace is yak-owned).
    Process::assertRan(fn ($p) => str_contains($p->command, 'sudo -u yak -H bash -c'));
    Process::assertRan(fn ($p) => str_contains($p->command, 'docker compose restart web'));

    $deployment->refresh();
    expect($deployment->current_commit_sha)->toBe('abcdef1234567890');
    expect($deployment->dirty)->toBeFalse();
});

it('gets a commit that a force push took off every branch', function (): void {
    $directory = sys_get_temp_dir() . '/yak-fetch-' . Str::random(8);
    File::makeDirectory($directory);
    $run = fn (string $script): SystemProcess => tap(new SystemProcess(['bash', '-c', $script], $directory))->mustRun();
    $commit = 'git -C origin -c user.name=a -c user.email=a@example.com commit -q --allow-empty -m';
    $run("git init -q -b main origin && git -C origin config uploadpack.allowAnySHA1InWant true && {$commit} first && git clone -q origin workspace && {$commit} kept");
    $kept = trim($run('git -C origin rev-parse HEAD')->getOutput());
    $run("git -C origin reset -q --hard HEAD~1 && {$commit} forced");

    Process::fake(['incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result(exitCode: 1), '*' => Process::result()]);
    app(DeploymentContainerManager::class)->applyCheckoutRefresh(BranchDeployment::factory()->create(), $kept);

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

it('prefers .yak/preview.sh when present in the repo', function () {
    Process::fake([
        'incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result(exitCode: 0),
        'incus exec *' => Process::result(exitCode: 0),
    ]);

    $repo = Repository::factory()->create([
        'preview_manifest' => [
            'checkout_refresh' => 'FALLBACK_SHOULD_NOT_RUN',
            'checkout_refresh_timeout_seconds' => 10,
        ],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
    ]);

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'sha1234');

    Process::assertRan(fn ($p) => str_contains($p->command, '/workspace/.yak/preview.sh sha1234'));
    Process::assertDidntRun(fn ($p) => str_contains($p->command, 'FALLBACK_SHOULD_NOT_RUN'));
});

it('stops the container via incus stop', function () {
    Process::fake();

    $deployment = BranchDeployment::factory()->running()->create(['container_name' => 'deploy-42']);

    app(DeploymentContainerManager::class)->stop($deployment);

    Process::assertRan(fn ($p) => str_contains($p->command, 'incus stop deploy-42'));
});

it('destroys the container via incus delete --force', function () {
    Process::fake();

    $deployment = BranchDeployment::factory()->running()->create(['container_name' => 'deploy-42']);

    app(DeploymentContainerManager::class)->destroy($deployment);

    Process::assertRan(fn ($p) => str_contains($p->command, 'incus delete --force deploy-42'));
});

it('is idempotent on destroy when the container is already gone', function () {
    Process::fake([
        'incus delete --force *' => Process::result(exitCode: 1, errorOutput: 'Error: Not Found'),
    ]);

    $deployment = BranchDeployment::factory()->running()->create(['container_name' => 'deploy-gone']);

    app(DeploymentContainerManager::class)->destroy($deployment);
    Process::assertRan(fn ($p) => str_contains($p->command, 'incus delete --force deploy-gone'));
});

it('is idempotent on start when the container is already running', function () {
    Process::fake([
        'incus start *' => Process::result(exitCode: 1, errorOutput: 'Error: The instance is already running'),
        'incus exec *' => Process::result(exitCode: 0, output: ''),
        'incus list *' => Process::result(exitCode: 0, output: 'deploy-42,10.0.0.42 (eth0)'),
    ]);
    Http::fake(['http://10.0.0.42*' => Http::response('ok', 200)]);

    $repo = Repository::factory()->create([
        'preview_manifest' => [
            'port' => 80,
            'health_probe_path' => '/',
            'cold_start' => '',
            'health_probe_timeout_seconds' => 5,
        ],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create(['container_name' => 'deploy-42']);

    $ip = app(DeploymentContainerManager::class)->start($deployment);

    expect($ip)->toBe('10.0.0.42');
});

it('writes a refresh log entry with captured output and exit code', function () {
    Process::fake([
        // reclaim_workspace runs as root (no sudo wrapper); match it loosely.
        "incus exec 'deploy-log' -- bash -c *" => Process::result(exitCode: 0),
        "incus exec 'deploy-log' -- sudo -u yak -H bash -c *" => Process::result(
            exitCode: 0,
            output: "fetched refs\nchecked out\n",
        ),
    ]);

    $repo = Repository::factory()->create([
        'preview_manifest' => [
            'checkout_refresh' => 'cd /workspace && composer install',
        ],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->running()->create([
        'container_name' => 'deploy-log',
        'current_commit_sha' => 'old-sha',
    ]);

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'new-sha');

    $logs = $deployment->logs()->orderBy('id')->get();

    // reclaim_workspace + fetch + checkout + refresh = 4 entries
    expect($logs)->toHaveCount(4);
    expect($logs[0]->phase)->toBe('reclaim_workspace');
    expect($logs[1]->phase)->toBe('fetch');
    expect($logs[2]->phase)->toBe('checkout');
    expect($logs[3]->phase)->toBe('refresh');
    expect($logs[3]->level)->toBe('info');
    expect($logs[3]->message)->toContain('composer install');
    expect($logs[3]->output())->toContain('fetched refs');
    expect($logs[3]->metadata['exit_code'])->toBe(0);
});

it('writes an error-level log when a command fails, then throws', function () {
    Process::fake([
        // reclaim_workspace (root) succeeds; only the fetch step fails.
        "incus exec 'deploy-fail' -- bash -c *" => Process::result(exitCode: 0),
        "incus exec 'deploy-fail' -- sudo -u yak -H bash -c *" => Process::result(
            exitCode: 1,
            output: 'some stdout',
            errorOutput: 'boom on fetch',
        ),
    ]);

    $repo = Repository::factory()->create([
        'preview_manifest' => ['checkout_refresh' => 'composer install'],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->running()->create([
        'container_name' => 'deploy-fail',
    ]);

    expect(fn () => app(DeploymentContainerManager::class)
        ->applyCheckoutRefresh($deployment, 'new-sha')
    )->toThrow(RuntimeException::class);

    $log = $deployment->logs()->latest('id')->first();
    expect($log->level)->toBe('error');
    expect($log->phase)->toBe('fetch');
    expect($log->output())->toContain('boom on fetch');
    expect($log->metadata['exit_code'])->toBe(1);
});

it('keeps a failed fetch reportable, since that step belongs to Yak', function () {
    Process::fake([
        "incus exec 'deploy-fail' -- bash -c *" => Process::result(exitCode: 0),
        "incus exec 'deploy-fail' -- sudo -u yak -H bash -c *" => Process::result(exitCode: 1, errorOutput: 'boom on fetch'),
    ]);

    $deployment = BranchDeployment::factory()->running()->create(['container_name' => 'deploy-fail']);

    try {
        app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'new-sha');
        $this->fail('Expected the fetch to fail');
    } catch (RuntimeException $e) {
        expect($e)->not->toBeInstanceOf(ShouldntReport::class);
    }
});

it('does not report a failed refresh command of the repo to the error tracker', function () {
    Process::fake([
        "incus exec 'deploy-fail' -- bash -c *" => Process::result(exitCode: 0),
        "incus exec 'deploy-fail' -- sudo -u yak -H bash -c *docker build*" => Process::result(
            exitCode: 1,
            errorOutput: "\e[31m#0 building\e[0m with \"default\" instance using docker driver",
        ),
        "incus exec 'deploy-fail' -- sudo -u yak -H bash -c *" => Process::result(exitCode: 0),
        '*test -f*' => Process::result(exitCode: 1),
    ]);

    $repo = Repository::factory()->create([
        'preview_manifest' => ['checkout_refresh' => 'docker build .'],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->running()->create(['container_name' => 'deploy-fail']);

    expect(fn () => app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'new-sha'))
        ->toThrow(PreviewCommandFailed::class, '(phase=refresh): #0 building with');
    expect(new PreviewCommandFailed)->toBeInstanceOf(ShouldntReport::class);
});

it('reclaims only what git manages, leaving ignored service data alone', function () {
    Process::fake();
    Http::fake();

    $repo = Repository::factory()->create([
        'preview_manifest' => ['checkout_refresh' => 'composer install'],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-reclaim',
    ]);

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'abc123');

    $reclaim = $deployment->logs()->where('phase', 'reclaim_workspace')->first();

    expect($reclaim->message)
        ->toContain('ls-files --others --ignored --exclude-standard --directory')
        ->toContain('-prune')
        ->not->toContain('chown -R yak:yak /workspace');
});

it('falls back to a full reclaim when the workspace is not a git checkout', function () {
    Process::fake();
    Http::fake();

    $repo = Repository::factory()->create([
        'preview_manifest' => ['checkout_refresh' => 'composer install'],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-nogit',
    ]);

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'abc123');

    $reclaim = $deployment->logs()->where('phase', 'reclaim_workspace')->first();

    expect($reclaim->message)->toContain('chown -R yak:yak');
});

it('probes the port from .yak/preview.yml over the stored manifest', function () {
    fakeYakFiles(['preview.yml' => "port: 8080\nhealth_probe_path: /up\n"]);
    Process::fake([
        'incus start deploy-42' => Process::result(exitCode: 0),
        'incus list deploy-42 *' => Process::result(exitCode: 0, output: 'deploy-42,"10.0.0.42 (eth0)"'),
    ]);
    Http::fake(['http://10.0.0.42*' => Http::response('ok', 200)]);

    $repo = Repository::factory()->create([
        'slug' => 'example-repo',
        'preview_manifest' => ['port' => 3000, 'health_probe_path' => '/health'],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->create([
        'container_name' => 'deploy-42',
        'template_version' => 1,
    ]);

    app(DeploymentContainerManager::class)->start($deployment);

    Http::assertSent(fn ($request) => $request->url() === 'http://10.0.0.42:8080/up');
});

it('keeps the recipe a refresh ran on the deployment', function () {
    Process::fake([
        'incus exec * -- test -f /workspace/.yak/preview.sh' => Process::result(exitCode: 1),
        'incus exec *' => Process::result(exitCode: 0),
    ]);
    config()->set('yak.channels.github.installation_id', 0);
    $resolver = Mockery::mock(PreviewManifestResolver::class);
    $resolver->shouldReceive('manifestFor')->with(Mockery::any(), 'sha123')->andReturn(['port' => 9100, 'checkout_refresh' => 'true']);
    $this->app->instance(PreviewManifestResolver::class, $resolver);
    $deployment = BranchDeployment::factory()->running()->create(['container_name' => 'deploy-snapshot']);

    app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'sha123');

    expect($deployment->fresh()->preview_manifest)->toBe(['port' => 9100, 'checkout_refresh' => 'true']);
});

it('raises an unreported failure when the repository refresh command fails', function () {
    Process::fake([
        "incus exec 'deploy-refresh-fail' -- test -f *" => Process::result(exitCode: 1),
        "incus exec 'deploy-refresh-fail' -- bash -c *" => Process::result(exitCode: 0),
        "incus exec 'deploy-refresh-fail' -- sudo -u yak -H bash -c *composer install*" => Process::result(exitCode: 1, errorOutput: ' Container workspace-maindb-1 Running '),
        "incus exec 'deploy-refresh-fail' -- sudo -u yak -H bash -c *" => Process::result(exitCode: 0),
    ]);

    $repo = Repository::factory()->create([
        'preview_manifest' => ['checkout_refresh' => 'composer install'],
    ]);
    $deployment = BranchDeployment::factory()->for($repo)->running()->create([
        'container_name' => 'deploy-refresh-fail',
    ]);

    try {
        app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'new-sha');
        $this->fail('The refresh did not throw.');
    } catch (PreviewCommandFailed $e) {
        expect($e)->toBeInstanceOf(ShouldntReport::class)
            ->and($e->getMessage())->toContain('(phase=refresh)');
    }
});

it('keeps reporting a failure of a step Yak runs itself', function () {
    Process::fake([
        "incus exec 'deploy-fetch-fail' -- bash -c *" => Process::result(exitCode: 0),
        "incus exec 'deploy-fetch-fail' -- sudo -u yak -H bash -c *" => Process::result(exitCode: 1, errorOutput: 'boom on fetch'),
    ]);

    $deployment = BranchDeployment::factory()->for(Repository::factory())->running()->create([
        'container_name' => 'deploy-fetch-fail',
    ]);

    expect(fn () => app(DeploymentContainerManager::class)->applyCheckoutRefresh($deployment, 'new-sha'))
        ->toThrow(fn (RuntimeException $e) => expect($e)->not->toBeInstanceOf(ShouldntReport::class));
});

it('lists a container on a runner with the server and the name as two arguments', function () {
    reachableServer('runner-1');
    Process::fake(['*' => Process::result(output: 'yak-thread-5,10.0.0.5 (eth0)')]);

    $ip = app(DeploymentContainerManager::class)->resolveContainerIp('runner-1:yak-thread-5');

    expect($ip)->toBe('10.0.0.5');
    Process::assertRan('incus list runner-1: yak-thread-5 -c n,4 -f csv');
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'incus list runner-1:yak-thread-5'));
});

it('lists a plain container name as before', function () {
    Process::fake(['*' => Process::result(output: 'yak-thread-5,10.0.0.5 (eth0)')]);

    app(DeploymentContainerManager::class)->resolveContainerIp('yak-thread-5');

    Process::assertRan('incus list yak-thread-5 -c n,4 -f csv');
});

it('fails the address lookup of a server that does not answer without a command', function () {
    Process::fake();

    expect(fn () => app(DeploymentContainerManager::class)->resolveContainerIp('runner-1:yak-thread-5'))
        ->toThrow(DeploymentStartTimeoutException::class);
    Process::assertNothingRan();
});
