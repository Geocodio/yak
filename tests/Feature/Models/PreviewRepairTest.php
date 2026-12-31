<?php

use App\Enums\PreviewRepairVerdict;
use App\Models\PreviewRepair;
use App\Models\Repository;
use App\Models\YakTask;

beforeEach(function () {
    $this->repository = Repository::factory()->create();
});

function repairWithTask(Repository $repository, array $taskAttributes, PreviewRepairVerdict $verdict = PreviewRepairVerdict::Pending, array $repairAttributes = []): PreviewRepair
{
    $task = YakTask::factory()->create(['repo' => $repository->slug, ...$taskAttributes]);

    return PreviewRepair::factory()->for($repository)->create([
        'fingerprint' => 'abc',
        'yak_task_id' => $task->id,
        'verdict' => $verdict,
        ...$repairAttributes,
    ]);
}

it('is live while its task is running', function () {
    $repair = repairWithTask($this->repository, ['status' => 'running']);

    expect(PreviewRepair::liveFor($this->repository, 'abc')?->id)->toBe($repair->id)
        ->and($repair->isLive())->toBeTrue()
        ->and(PreviewRepair::liveFor($this->repository, 'other'))->toBeNull()
        ->and(PreviewRepair::liveFor(Repository::factory()->create(), 'abc'))->toBeNull();
});

it('is live while its recipe pull request is open', function () {
    $repair = repairWithTask($this->repository, ['status' => 'success', 'pr_url' => 'https://github.com/acme/site/pull/1'], PreviewRepairVerdict::Recipe);

    expect(PreviewRepair::liveFor($this->repository, 'abc')?->id)->toBe($repair->id);
});

it('is no longer live', function (array $task, PreviewRepairVerdict $verdict, array $repair) {
    $record = repairWithTask($this->repository, $task, $verdict, $repair);

    expect(PreviewRepair::liveFor($this->repository, 'abc'))->toBeNull()
        ->and($record->isLive())->toBeFalse();
})->with([
    'its pull request merged' => [fn () => ['status' => 'success', 'pr_url' => 'https://github.com/acme/site/pull/1', 'pr_merged_at' => now()], PreviewRepairVerdict::Recipe, []],
    'its pull request closed' => [fn () => ['status' => 'success', 'pr_url' => 'https://github.com/acme/site/pull/1', 'pr_closed_at' => now()], PreviewRepairVerdict::Recipe, []],
    'a branch verdict and a finished task' => [['status' => 'success'], PreviewRepairVerdict::Branch, []],
    'resolved' => [['status' => 'running'], PreviewRepairVerdict::Pending, fn () => ['resolved_at' => now()]],
]);

it('enables preview repair on a repository by default', function () {
    expect($this->repository->fresh()->preview_repair_enabled)->toBeTrue();
});
