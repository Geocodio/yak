<?php

use App\Enums\DeploymentStatus;
use App\Models\BranchDeployment;
use App\Models\Repository;
use ArtisanBuild\FatEnums\StateMachine\InvalidStateTransition;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;

it('starts pending and clean, belongs to its repository and casts its values', function () {
    $repository = Repository::factory()->create();
    $deployment = BranchDeployment::factory()->for($repository)->create();

    expect($deployment->status)->toBe(DeploymentStatus::Pending)
        ->and($deployment->dirty)->toBeFalse()
        ->and($deployment->template_version)->toBeGreaterThanOrEqual(0)
        ->and($deployment->repository->is($repository))->toBeTrue();

    $deployment->update(['last_accessed_at' => now(), 'public_share_expires_at' => now()->addDays(7), 'dirty' => true]);

    expect($deployment->fresh())
        ->last_accessed_at->toBeInstanceOf(CarbonInterface::class)
        ->public_share_expires_at->toBeInstanceOf(CarbonInterface::class)
        ->dirty->toBeTrue();
});

it('blocks a status change that skips a step and saves an allowed one', function () {
    $deployment = BranchDeployment::factory()->pending()->create();

    expect(function () use ($deployment): void {
        $deployment->status = DeploymentStatus::Running;
        $deployment->save();
    })->toThrow(InvalidStateTransition::class);

    $deployment = $deployment->fresh();
    $deployment->status = DeploymentStatus::Starting;
    $deployment->save();

    expect($deployment->fresh()->status)->toBe(DeploymentStatus::Starting)
        ->and(BranchDeployment::factory()->running()->create()->fresh()->status)->toBe(DeploymentStatus::Running);
});

it('keeps hostnames and the branches of a repository unique', function (array $second) {
    $repository = Repository::factory()->create();
    BranchDeployment::factory()->for($repository)->create(['branch_name' => 'feat/x', 'hostname' => 'a-b.yak.example.com']);

    BranchDeployment::factory()->for($repository)->create($second);
})->with([
    'same hostname' => [['branch_name' => 'different', 'hostname' => 'a-b.yak.example.com']],
    'same branch' => [['branch_name' => 'feat/x', 'hostname' => 'other-host.yak.example.com']],
])->throws(QueryException::class);
