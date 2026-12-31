<?php

use App\Enums\DatasetStatus;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Datasets\DatasetAvailability;
use App\Services\Datasets\DatasetAvailabilityState;
use App\Services\Threads\EnvironmentNote;

beforeEach(function (): void {
    $this->repository = Repository::factory()->create(['slug' => 'demo']);
    $this->thread = Thread::factory()->create(['repo' => 'demo']);
});

it('reports whether a repository declares data that this server does not hold', function (): void {
    fakeYakFiles(['config.yml' => "version: 1\n"]);
    expect(DatasetAvailability::forRepository($this->repository)->state)->toBe(DatasetAvailabilityState::NotDeclared);

    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: demo\n  prefix: data/demo\n  version_key: data/demo/CURRENT\n  mount_path: /data/geo\n"]);
    $availability = DatasetAvailability::forThread($this->thread);

    expect($availability->state)->toBe(DatasetAvailabilityState::NotOnThisServer)
        ->and($availability->name)->toBe('demo');
});

it('follows the dataset row until a version is current, then asks whether the thread has a live clone', function (): void {
    $dataset = Dataset::factory()->create(['repository_id' => $this->repository->id, 'name' => 'geo']);
    $state = fn (): DatasetAvailabilityState => DatasetAvailability::forRepository($this->repository)->state;

    foreach ([
        [DatasetStatus::Fetching, DatasetAvailabilityState::Fetching],
        [DatasetStatus::Failed, DatasetAvailabilityState::Failed],
        [DatasetStatus::Absent, DatasetAvailabilityState::NotOnThisServer],
    ] as [$status, $expected]) {
        $dataset->update(['status' => $status]);
        expect($state())->toBe($expected);
    }

    $version = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v1']);
    $dataset->update(['current_version_id' => $version->id]);
    $forThread = DatasetAvailability::forThread($this->thread);

    expect($state())->toBe(DatasetAvailabilityState::Ready)
        ->and([$forThread->state, $forThread->name, $forThread->version])->toBe([DatasetAvailabilityState::Unattached, 'geo', 'v1']);

    $clone = DatasetClone::factory()->create(['dataset_version_id' => $version->id, 'owner_type' => Thread::class, 'owner_id' => $this->thread->id]);
    expect(DatasetAvailability::forThread($this->thread)->state)->toBe(DatasetAvailabilityState::Ready);

    $clone->update(['destroyed_at' => now()]);
    expect(DatasetAvailability::forThread($this->thread)->state)->toBe(DatasetAvailabilityState::Unattached);
});

it('gives a thread only the dataset of its primary repository, and none with public repository limits', function (): void {
    Dataset::factory()->create(['repository_id' => $this->repository->id, 'status' => DatasetStatus::Fetching]);
    $limited = Thread::factory()->create(['repo' => 'demo']);
    Thread::query()->whereKey($limited->id)->update(['has_public_repo_limits' => true]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'main-app', 'role' => 'primary']);

    expect(DatasetAvailability::forThread($this->thread)->state)->toBe(DatasetAvailabilityState::NotDeclared)
        ->and(DatasetAvailability::forThread($limited->fresh())->state)->toBe(DatasetAvailabilityState::NotDeclared);
});

it('adds a Dataset section to the environment note only when the data is missing', function (): void {
    $sections = fn (?DatasetAvailability $dataset): array => app(EnvironmentNote::class)->sectionsForRestore($this->thread, [], false, null, $dataset);
    $missing = new DatasetAvailability(DatasetAvailabilityState::NotOnThisServer, 'demo', null);

    expect($sections($missing)['Dataset'])->toBe($missing->message())
        ->and($sections(new DatasetAvailability(DatasetAvailabilityState::Ready, 'demo', 'v1')))->not->toHaveKey('Dataset')
        ->and($sections(new DatasetAvailability(DatasetAvailabilityState::NotDeclared, null, null)))->not->toHaveKey('Dataset')
        ->and($sections(null))->not->toHaveKey('Dataset');
});
