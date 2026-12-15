<?php

use App\Enums\DatasetStatus;
use App\Enums\DatasetVersionStatus;
use App\Exceptions\DatasetCommandFailed;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Services\Datasets\DatasetVersions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    Process::fake();
    $this->dataset = Dataset::factory()->create(['volume_name' => 'yak-data-demo']);
    $this->versions = app(DatasetVersions::class);
});

/** Publishes at the given UTC time and returns the new version. */
function publishAt(Dataset $dataset, string $time, string $fingerprint = 'fp'): DatasetVersion
{
    return app(DatasetVersions::class)->publish($dataset->fresh(), CarbonImmutable::parse($time, 'UTC')->format('Ymd-His'), [], $fingerprint);
}

function assertSnapshotDeletes(int $times): void
{
    Process::assertRanTimes(fn ($process) => in_array('snapshot', $process->command, true) && in_array('delete', $process->command, true), $times);
}

it('publishes a version as current and ready, named after the UTC time', function () {
    $this->dataset->update(['last_error' => 'old', 'status' => DatasetStatus::Failed]);

    $v1 = app(DatasetVersions::class)->publish($this->dataset, '20261214-030000', ['1441'], 'abc');

    Process::assertRan(fn ($p) => implode(' ', $p->command) === 'incus storage volume snapshot create tank yak-data-demo 20261214-030000');
    expect($v1->version)->toBe('20261214-030000')
        ->and($v1->status)->toBe(DatasetVersionStatus::Ready)
        ->and($v1->fingerprint)->toBe('abc')
        ->and($v1->held_versions)->toBe(['1441'])
        ->and($v1->fetched_at)->not->toBeNull()
        ->and($this->dataset->fresh()->current_version_id)->toBe($v1->id)
        ->and($this->dataset->fresh()->status)->toBe(DatasetStatus::Ready)
        ->and($this->dataset->fresh()->last_error)->toBeNull();
});

it('writes no rows when the snapshot fails and runs more row changes in the same transaction', function () {
    Process::fake(['*' => Process::result('', 'Error: no space', 1)]);
    expect(fn () => app(DatasetVersions::class)->publish($this->dataset, '20261214-030000', [], 'abc'))->toThrow(DatasetCommandFailed::class);
    expect($this->dataset->versions()->count())->toBe(0);

    Process::fake();
    expect(fn () => app(DatasetVersions::class)->publish($this->dataset, '20261214-030000', [], 'abc', fn () => throw new RuntimeException('rows failed')))->toThrow(RuntimeException::class);
    expect($this->dataset->versions()->count())->toBe(0)->and($this->dataset->fresh()->current_version_id)->toBeNull();
});

it('keeps a superseded version while it has a live clone and retires it on release', function () {
    $v1 = publishAt($this->dataset, '2026-12-14 03:00:00');
    $clone = DatasetClone::factory()->create(['dataset_version_id' => $v1->id]);

    $v2 = publishAt($this->dataset, '2026-12-14 04:00:00');

    expect($v1->fresh()->status)->toBe(DatasetVersionStatus::Ready);
    assertSnapshotDeletes(0);

    $clone->update(['destroyed_at' => now()]);
    $this->versions->releaseClone($clone->fresh());

    Process::assertRan(fn ($p) => implode(' ', $p->command) === 'incus storage volume snapshot delete tank yak-data-demo 20261214-030000');
    expect($v1->fresh()->status)->toBe(DatasetVersionStatus::Retired)
        ->and($v1->fresh()->retired_at)->not->toBeNull();

    $this->versions->releaseClone($clone->fresh());
    assertSnapshotDeletes(1);
});

it('retires a superseded version without clones at publish', function () {
    publishAt($this->dataset, '2026-12-14 03:00:00');
    publishAt($this->dataset, '2026-12-14 04:00:00');

    expect($this->dataset->versions()->where('version', '20261214-030000')->first()->status)->toBe(DatasetVersionStatus::Retired);
    assertSnapshotDeletes(1);
});

it('never deletes the current version snapshot on release', function () {
    $v1 = publishAt($this->dataset, '2026-12-14 03:00:00');
    $clone = DatasetClone::factory()->create(['dataset_version_id' => $v1->id, 'destroyed_at' => now()]);

    $this->versions->releaseClone($clone);

    assertSnapshotDeletes(0);
    expect($v1->fresh()->status)->toBe(DatasetVersionStatus::Ready);
});

it('refuses a second version with the same name', function () {
    publishAt($this->dataset, '2026-12-14 03:00:00');

    expect(fn () => publishAt($this->dataset, '2026-12-14 03:00:00'))->toThrow(DatasetCommandFailed::class, 'exists already');
});

it('keeps the version when an old snapshot cannot be deleted', function () {
    publishAt($this->dataset, '2026-12-14 03:00:00');
    Process::fake(fn ($p) => in_array('delete', $p->command, true) ? Process::result('', 'busy', 1) : Process::result());

    $v2 = publishAt($this->dataset, '2026-12-14 04:00:00');

    expect($this->dataset->fresh()->current_version_id)->toBe($v2->id);
});
