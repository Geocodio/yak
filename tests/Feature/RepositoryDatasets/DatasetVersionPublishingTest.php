<?php

use App\Enums\DatasetStatus;
use App\Enums\DatasetVersionStatus;
use App\Exceptions\DatasetCommandFailed;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Services\Datasets\DatasetVersions;
use Illuminate\Process\Factory;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    Process::fake();
    $this->dataset = Dataset::factory()->create(['volume_name' => 'yak-data-demo', 'last_error' => 'old', 'status' => DatasetStatus::Failed]);
    $this->versions = app(DatasetVersions::class);
});

it('publishes a snapshot as the current version and refuses the same name twice', function () {
    $version = $this->versions->publish($this->dataset, '20261214-030000', ['1441'], 'abc');

    $dataset = $this->dataset->fresh();
    expect(ranProcessCommands())->toBe(['incus storage volume snapshot create tank yak-data-demo 20261214-030000'])
        ->and($version->only(['version', 'status', 'fingerprint', 'held_versions']))->toBe(['version' => '20261214-030000', 'status' => DatasetVersionStatus::Ready, 'fingerprint' => 'abc', 'held_versions' => ['1441']])
        ->and($version->fetched_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($dataset->current_version_id)->toBe($version->id)
        ->and($dataset->status)->toBe(DatasetStatus::Ready)
        ->and($dataset->last_fetched_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($dataset->last_error)->toBeNull()
        ->and(fn () => $this->versions->publish($dataset, '20261214-030000', [], 'abc'))
        ->toThrow(DatasetCommandFailed::class, 'Dataset snapshot failed (exit 0): A version named 20261214-030000 exists already.')
        ->and(ranProcessCommands())->toHaveCount(1);
});

it('writes no rows when the snapshot or another change of the same transaction fails', function () {
    Process::fake(['*' => Process::result('', 'Error: no space', 1)]);
    expect(fn () => $this->versions->publish($this->dataset, '20261214-030000', [], 'abc'))->toThrow(DatasetCommandFailed::class)
        ->and($this->dataset->versions()->count())->toBe(0);

    Process::swap(new Factory);
    Process::fake();
    expect(fn () => $this->versions->publish($this->dataset, '20261214-030000', [], 'abc', fn () => throw new RuntimeException('rows failed')))->toThrow(RuntimeException::class, 'rows failed')
        ->and($this->dataset->versions()->count())->toBe(0)
        ->and($this->dataset->fresh()->current_version_id)->toBeNull();
});

it('keeps a superseded snapshot while a live copy uses it, and never deletes the current one', function () {
    $first = $this->versions->publish($this->dataset, '20261214-030000', [], 'one');
    $clone = DatasetClone::factory()->create(['dataset_version_id' => $first->id]);
    $second = $this->versions->publish($this->dataset->fresh(), '20261214-040000', [], 'two');

    expect($first->fresh()->status)->toBe(DatasetVersionStatus::Ready);

    $clone->update(['destroyed_at' => now()]);
    $this->versions->releaseClone($clone->fresh());
    $this->versions->releaseClone($clone->fresh());
    $this->versions->releaseVersion($second->fresh());

    expect(array_values(array_filter(ranProcessCommands(), fn (string $command): bool => str_contains($command, 'delete'))))
        ->toBe(['incus storage volume snapshot delete tank yak-data-demo 20261214-030000'])
        ->and($first->fresh()->status)->toBe(DatasetVersionStatus::Retired)
        ->and($first->fresh()->retired_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($second->fresh()->status)->toBe(DatasetVersionStatus::Ready);
});

it('retires an unused old version at publish, and publishes even when its snapshot cannot be deleted', function (bool $deleteFails) {
    $first = $this->versions->publish($this->dataset, '20261214-030000', [], 'one');
    Process::swap(new Factory);
    Process::fake(fn ($process) => $deleteFails && in_array('delete', $process->command, true) ? Process::result('', 'busy', 1) : Process::result());

    $second = $this->versions->publish($this->dataset->fresh(), '20261214-040000', [], 'two');

    expect($this->dataset->fresh()->current_version_id)->toBe($second->id)
        ->and($first->fresh()->status)->toBe($deleteFails ? DatasetVersionStatus::Ready : DatasetVersionStatus::Retired);
})->with(['deleted' => false, 'busy' => true]);
