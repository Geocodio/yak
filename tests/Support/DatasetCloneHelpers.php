<?php

use App\Enums\DatasetVersionStatus;
use App\Models\Dataset;
use App\Models\DatasetVersion;
use App\Models\Repository;

/** A dataset of the repository with version `v1` fetched and current. */
function dataCloneDataset(Repository $repository, array $attributes = []): Dataset
{
    $dataset = Dataset::factory()->create(['repository_id' => $repository->id, 'volume_name' => 'yak-data-demo', 'mount_path' => '/data/geo', ...$attributes]);
    dataClonePublish($dataset, 'v1');

    return $dataset;
}

/** Makes a new fetched version the current one. */
function dataClonePublish(Dataset $dataset, string $name = 'v2'): DatasetVersion
{
    $version = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => $name, 'status' => DatasetVersionStatus::Ready]);
    $dataset->update(['current_version_id' => $version->id]);

    return $version;
}
