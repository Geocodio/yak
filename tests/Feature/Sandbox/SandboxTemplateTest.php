<?php

use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\RebuildRepositoryDeploymentsJob;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['yak.sandbox.base_version' => 2, 'yak.sandbox.base_extras_hash' => 'abc123']);
});

/**
 * @param  array<string, int>  $failing  a part of a command and its exit code
 * @return ArrayObject<int, array{string, int|null}> each command with its time limit
 */
function templateIncus(array $failing = []): ArrayObject
{
    $log = new ArrayObject;
    Process::fake(function ($process) use ($log, $failing) {
        $log[] = [$process->command, $process->timeout];

        foreach ($failing as $part => $exitCode) {
            if (str_contains($process->command, $part)) {
                return Process::result(exitCode: $exitCode);
            }
        }

        return Process::result();
    });

    return $log;
}

it('turns a task sandbox into the next version of the template', function (int $current, int $next) {
    $repository = Repository::factory()->create(['slug' => 'example-org/app', 'current_template_version' => $current, 'sandbox_snapshot' => null, 'sandbox_base_version' => null]);
    $log = templateIncus();

    $ref = app(IncusSandboxManager::class)->promoteToTemplate('task-7', $repository);

    $commands = $log->getArrayCopy();
    [$clear, $clearLimit] = array_shift($commands);

    expect($clear)->toStartWith("incus exec 'task-7' -- sudo -u yak -H bash -c 'git config --global --unset-all")
        ->toContain('rm -f /home/yak/.config/yak/gh-token')
        ->and($clearLimit)->toBe(30)
        ->and($commands)->toBe([
            ['incus delete yak-tpl-example-org-app --force 2>/dev/null', 300],
            ['incus stop task-7 --timeout 60', 90],
            ['incus config device remove task-7 claude 2>/dev/null', 30],
            ['incus config unset task-7 raw.idmap 2>/dev/null', 30],
            ['incus copy task-7 yak-tpl-example-org-app', 600],
            ["incus snapshot create yak-tpl-example-org-app ready-v{$next}", 600],
        ])
        ->and($ref)->toBe("yak-tpl-example-org-app/ready-v{$next}")
        ->and($repository->fresh()->only(['sandbox_snapshot', 'current_template_version', 'sandbox_base_version', 'sandbox_base_extras_hash']))->toBe([
            'sandbox_snapshot' => $ref,
            'current_template_version' => $next,
            'sandbox_base_version' => 2,
            'sandbox_base_extras_hash' => 'abc123',
        ]);
})->with(['first' => [0, 1], 'third' => [2, 3]]);

it('kills a sandbox that does not stop in time and still makes the template', function () {
    $log = templateIncus(['--timeout' => 1]);

    app(IncusSandboxManager::class)->promoteToTemplate('task-7', Repository::factory()->create(['current_template_version' => 0]));

    expect($log->getArrayCopy())->toContain(['incus stop task-7 --force', 60])
        ->and(last($log->getArrayCopy())[0])->toStartWith('incus snapshot create');
});

it('makes no template while the GitHub credentials are still in the container', function () {
    $repository = Repository::factory()->create(['sandbox_snapshot' => 'yak-tpl-app/ready-v1']);
    $log = templateIncus(['gh-token' => 1]);

    expect(fn () => app(IncusSandboxManager::class)->promoteToTemplate('task-7', $repository))
        ->toThrow(RuntimeException::class, 'Could not remove the GitHub credentials from task-7');

    expect($log)->toHaveCount(1)
        ->and($repository->refresh()->sandbox_snapshot)->toBe('yak-tpl-app/ready-v1');
});

it('rebuilds the previews that still run on an older template', function (DeploymentStatus $status, int $version, bool $isRebuilt) {
    Process::fake();
    Bus::fake();
    $repository = Repository::factory()->create(['current_template_version' => 1]);
    BranchDeployment::factory()->create(['repository_id' => $repository->id, 'status' => $status, 'template_version' => $version]);

    app(IncusSandboxManager::class)->promoteToTemplate('task-7', $repository);

    $isRebuilt
        ? Bus::assertDispatched(RebuildRepositoryDeploymentsJob::class, fn ($job): bool => $job->repositoryId === $repository->id)
        : Bus::assertNotDispatched(RebuildRepositoryDeploymentsJob::class);
})->with([
    'hibernated, older' => [DeploymentStatus::Hibernated, 1, true],
    'already on the new one' => [DeploymentStatus::Running, 2, false],
    'destroyed' => [DeploymentStatus::Destroyed, 1, false],
    'being destroyed' => [DeploymentStatus::Destroying, 1, false],
]);

it('knows whether a template still fits the base image', function (array $attributes, string $extras, bool $isCurrent) {
    config(['yak.sandbox.base_extras_hash' => $extras]);
    $repository = Repository::factory()->create(['sandbox_snapshot' => 'yak-tpl-app/ready', ...$attributes]);

    expect(app(IncusSandboxManager::class)->isTemplateUpToDate($repository))->toBe($isCurrent);
})->with([
    'same version, no extras' => [['sandbox_base_version' => 2, 'sandbox_base_extras_hash' => null], '', true],
    'older version' => [['sandbox_base_version' => 1], '', false],
    'from before versions' => [['sandbox_base_version' => null], '', false],
    'no template yet' => [['sandbox_snapshot' => null, 'sandbox_base_version' => null], '', true],
    'extras changed' => [['sandbox_base_version' => 2, 'sandbox_base_extras_hash' => 'old'], 'new', false],
    'extras added' => [['sandbox_base_version' => 2, 'sandbox_base_extras_hash' => null], 'new', false],
]);

it('deletes an outdated template and marks the repository for setup', function () {
    $repository = Repository::factory()->create(['slug' => 'app', 'setup_status' => 'ready', 'sandbox_snapshot' => 'yak-tpl-app/ready', 'sandbox_base_version' => 1, 'sandbox_base_extras_hash' => 'old', 'sandbox_built_limited' => false]);
    Process::fake();

    app(IncusSandboxManager::class)->invalidateTemplate($repository);

    Process::assertRan('incus delete yak-tpl-app --force 2>/dev/null');
    expect($repository->fresh()->only(['sandbox_snapshot', 'sandbox_base_version', 'sandbox_base_extras_hash', 'sandbox_built_limited', 'setup_status']))->toBe([
        'sandbox_snapshot' => null,
        'sandbox_base_version' => null,
        'sandbox_base_extras_hash' => null,
        'sandbox_built_limited' => null,
        'setup_status' => 'pending',
    ]);
});

it('clones from the stored snapshot, else the old ready snapshot, else the base image', function (?string $stored, string $own, string $base, string $expected) {
    $repository = Repository::factory()->create(['slug' => 'app', 'sandbox_snapshot' => $stored]);
    Process::fake([
        'incus snapshot list yak-tpl-app *' => Process::result($own, exitCode: $own === '' ? 1 : 0),
        'incus snapshot list yak-base *' => Process::result($base),
    ]);

    expect(app(IncusSandboxManager::class)->resolveSource($repository))->toBe($expected);
})->with([
    'stored' => ['yak-tpl-app/ready-v3', 'ready,', 'ready,', 'yak-tpl-app/ready-v3'],
    'old ready snapshot' => [null, "ready,2026/11/15 10:57 CET,\" \",NO\n", 'ready,', 'yak-tpl-app/ready'],
    'only a versioned leftover' => [null, "ready-v3,2026/11/15 10:57 CET,\" \",NO\n", "other,x\n\"ready\",x\n", 'yak-base/ready'],
    'nothing of its own' => [null, '', 'ready,', 'yak-base/ready'],
    'base without snapshot' => [null, '', '', 'yak-base'],
]);
