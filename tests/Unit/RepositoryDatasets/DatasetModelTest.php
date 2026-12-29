<?php

use App\Models\BranchDeployment;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Datasets\DatasetAvailability;
use App\Services\Datasets\DatasetAvailabilityState;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetVolumes;
use App\Services\IncusSandboxManager;

function dataSetupRepository(int $id, string $slug): Repository
{
    $repository = new Repository(['slug' => $slug]);
    $repository->id = $id;

    return $repository;
}

/** @param array<string, mixed> $attributes */
function dataSetupDataset(array $attributes): Dataset
{
    // A fixed date format, so date casts need no database connection.
    return (new Dataset)->setDateFormat('Y-m-d H:i:s')->setRawAttributes($attributes);
}

it('builds volume names from the repository id and the slug', function (): void {
    expect(Dataset::volumeNameFor(dataSetupRepository(7, 'Geo Codio/api')))->toBe('yak-data-7-geo-codioapi')
        ->and(Dataset::volumeNameFor(dataSetupRepository(7, '...')))->toBe('yak-data-7')
        ->and(Dataset::volumeNameFor(dataSetupRepository(8, 'a.b')))->not->toBe(Dataset::volumeNameFor(dataSetupRepository(9, 'a-b')));
});

it('names clone volumes by owner kind and id', function (): void {
    $thread = new Thread;
    $thread->id = 12;
    $preview = new BranchDeployment;
    $preview->id = 34;

    expect(DatasetClone::volumeNameFor($thread))->toBe('yak-clone-thread-12')
        ->and(DatasetClone::volumeNameFor($preview))->toBe('yak-clone-preview-34');
});

it('names the sandbox after the volume and shortens a name Incus would refuse', function (): void {
    $sandbox = new DatasetSandbox(new DatasetVolumes, new IncusSandboxManager);
    $name = fn (string $volume): string => $sandbox->name(new Dataset(['volume_name' => $volume]));
    $fits = 'yak-data-' . str_repeat('a', 54);
    $long = $fits . 'a';
    $hyphenAtCut = 'yak-data-' . str_repeat('a', 44) . '-' . str_repeat('b', 20);

    expect($name($fits))->toBe($fits)
        ->and($name($long))->toBe(substr($long, 0, 54) . '-' . substr(sha1($long), 0, 8))
        ->and($name($hyphenAtCut))->toBe(substr($hyphenAtCut, 0, 53) . '-' . substr(sha1($hyphenAtCut), 0, 8))
        ->and($name($long . '-one'))->not->toBe($name($long . '-two'));
});

it('needs approval for a dataset nobody enabled, other logins, or a size above the cap', function (): void {
    $config = fn (array $overrides = []): DatasetConfig => DatasetConfig::fromArray($overrides + ['name' => 'acme', 'mount_path' => '/data/geo', 'command' => 'make download', 'secrets' => ['DATA_TOKEN', 'OTHER'], 'size_gb' => 10]);
    $approved = ['enabled_at' => '2026-01-01 00:00:00', 'approved_secret_names' => '["OTHER","DATA_TOKEN"]'];
    $capped = dataSetupDataset($approved + ['size_cap_gb' => 10]);
    $uncapped = dataSetupDataset($approved + ['size_cap_gb' => null]);

    expect(dataSetupDataset(['approved_secret_names' => '["DATA_TOKEN","OTHER"]', 'size_cap_gb' => 10])->needsApproval($config()))->toBeTrue()
        ->and($capped->needsApproval($config()))->toBeFalse()
        ->and($capped->needsApproval($config(['size_gb' => 3, 'command' => 'other command'])))->toBeFalse()
        ->and($capped->needsApproval($config(['secrets' => ['DATA_TOKEN', 'OTHER', 'NEW']])))->toBeTrue()
        ->and($capped->needsApproval($config(['secrets' => ['DATA_TOKEN']])))->toBeTrue()
        ->and($capped->needsApproval($config(['command' => null, 'prefix' => 'data/acme'])))->toBeTrue()
        ->and($capped->needsApproval($config(['size_gb' => 11])))->toBeTrue()
        ->and($capped->needsApproval($config(['size_gb' => null])))->toBeTrue()
        ->and($uncapped->needsApproval($config(['size_gb' => 999])))->toBeFalse()
        ->and($uncapped->needsApproval($config(['size_gb' => null])))->toBeFalse();
});

it('words each availability state for people', function (DatasetAvailabilityState $state, ?string $message): void {
    expect((new DatasetAvailability($state, 'demo', 'v1'))->toArray())
        ->toBe(['state' => $state->value, 'name' => 'demo', 'version' => 'v1', 'message' => $message]);
})->with([
    [DatasetAvailabilityState::NotDeclared, null],
    [DatasetAvailabilityState::NotOnThisServer, 'Dataset not on this server yet. Work that needs it stays on your computer.'],
    [DatasetAvailabilityState::Fetching, 'Dataset is being fetched on this server. Work that needs it stays on your computer.'],
    [DatasetAvailabilityState::Failed, 'Dataset fetch failed on this server. Work that needs it stays on your computer.'],
    [DatasetAvailabilityState::Unattached, 'Dataset not attached to this sandbox.'],
    [DatasetAvailabilityState::Ready, null],
]);
