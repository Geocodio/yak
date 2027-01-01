<?php

use App\Jobs\Deployments\GarbageCollectTemplateSnapshotsJob;
use App\Models\BranchDeployment;
use App\Services\DeploymentContainerManager;
use Illuminate\Support\Facades\Process;

it('gives a preview container 60 seconds to stop and then kills it', function (int $graceful) {
    Process::fake(['incus stop deploy-42 --timeout*' => Process::result(exitCode: $graceful), '*--force' => Process::result()]);

    app(DeploymentContainerManager::class)->stop(BranchDeployment::factory()->create(['container_name' => 'deploy-42']));

    Process::assertRan('incus stop deploy-42 --timeout 60');
    $graceful === 0
        ? Process::assertDidntRun('incus stop deploy-42 --force')
        : Process::assertRan('incus stop deploy-42 --force');
})->with(['it stops' => 0, 'it hangs' => 1]);

it('raises the failure when even a forced stop will not take', function () {
    Process::fake(['incus stop deploy-42*' => Process::result(errorOutput: 'container is wedged', exitCode: 1)]);
    $deployment = BranchDeployment::factory()->create(['container_name' => 'deploy-42']);

    expect(fn () => app(DeploymentContainerManager::class)->stop($deployment))
        ->toThrow(RuntimeException::class, 'container is wedged');
});

it('gives snapshot garbage collection room to unwind ZFS datasets', function () {
    Process::fake([
        'incus snapshot list --format plain' => Process::result("yak-tpl-orphan/ready-v1\n"),
        'incus snapshot delete *' => Process::result(),
    ]);

    (new GarbageCollectTemplateSnapshotsJob)->handle();

    Process::assertRan(fn ($process): bool => str_contains($process->command, 'incus snapshot delete yak-tpl-orphan/ready-v1') && $process->timeout > 60);
});
