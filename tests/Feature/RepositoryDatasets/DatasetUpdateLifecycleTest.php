<?php

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetVersionStatus;
use App\Models\DatasetClone;
use App\Models\Thread;
use App\Services\Datasets\DatasetClones;
use App\Services\Datasets\DatasetUpdates;

require_once __DIR__ . '/DataUpdateWorld.php';

beforeEach(fn () => dataUpdateWorld());

afterEach(fn () => dataUpdateForgetLogins());

/** Runs one whole update that ends with the given fingerprint. */
function dataUpdateWholeRun(string $fingerprint): void
{
    app(DatasetUpdates::class)->retryNow(test()->dataset);
    test()->sandbox->unit = DatasetUnitState::Running;
    dataUpdateAdvance();
    test()->sandbox->unit = DatasetUnitState::Succeeded;
    test()->sandbox->fingerprint = $fingerprint;
    dataUpdateAdvance();
}

it('gives sandboxes a copy of a snapshot, and deletes the old snapshot when its last copy is gone', function () {
    $this->travelTo('2026-12-14 03:00:00');
    dataUpdateWholeRun('one');
    $first = $this->dataset->fresh()->currentVersion;
    $thread = Thread::factory()->create(['repo' => 'acme-app']);
    $clone = app(DatasetClones::class)->attach($thread, $this->repository, 'yak-thread-1');

    $this->travel(6)->hours();
    dataUpdateWholeRun('two');

    expect($clone->dataset_version_id)->toBe($first->id)
        ->and($first->fresh()->status)->toBe(DatasetVersionStatus::Ready)
        ->and(dataUpdateRan('incus storage volume copy tank/yak-data-acme-app/20261214-030000 tank/' . DatasetClone::volumeNameFor($thread)))->toBe(1)
        ->and(dataUpdateRan('volume copy tank/yak-data-acme-app tank'))->toBe(0);

    app(DatasetClones::class)->destroyFor($thread);

    expect($first->fresh()->status)->toBe(DatasetVersionStatus::Retired)
        ->and(dataUpdateRan('incus storage volume snapshot delete tank yak-data-acme-app 20261214-030000'))->toBe(1);
});
