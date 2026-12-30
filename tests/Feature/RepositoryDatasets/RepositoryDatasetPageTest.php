<?php

use App\Enums\GitHubVisibility;
use App\Http\Resources\RepositoryDatasetData;
use App\Models\User;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/DataUpdateWorld.php';

beforeEach(function (): void {
    dataUpdateWorld();
    $this->admin = User::factory()->admin()->create();
    $this->actingAs($this->admin);
});

afterEach(fn () => dataUpdateForgetLogins());

/** @return array<string, mixed> */
function datasetPageData(?User $viewer = null): array
{
    return RepositoryDatasetData::for(test()->repository->fresh(), $viewer ?? test()->admin);
}

it('names the state of a dataset', function (Closure $arrange, string $state, ?string $reason, bool $needsApproval): void {
    $arrange->call($this);

    expect(datasetPageData())->toMatchArray(['state' => $state, 'reason' => $reason])
        ->and(RepositoryDatasetData::needsApproval($this->repository->fresh(), $this->admin))->toBe($needsApproval)
        ->and(RepositoryDatasetData::needsApproval($this->repository->fresh(), User::factory()->create(['is_admin' => false])))->toBeFalse();
})->with([
    'no data block' => [function () {
        $this->dataset->delete();
        fakeYakFiles(['config.yml' => "version: 1\n"]);
    }, 'none', null, false],
    'a data block that is gone' => [fn () => fakeYakFiles(['config.yml' => "version: 1\n"]), 'removed', null, false],
    'a data block without a row' => [fn () => $this->dataset->delete(), 'approval', null, true],
    'never approved' => [fn () => $this->dataset->update(['enabled_at' => null]), 'approval', null, true],
    'turned off before the first update' => [function () {
        app(DatasetUpdates::class)->sync($this->repository);
        expect(app(DatasetUpdates::class)->enable($this->dataset, $this->admin, ['STORE_USERNAME', 'STORE_PASSWORD'], 900))->toBeNull();
        app(DatasetUpdates::class)->disable($this->dataset->fresh());
    }, 'off', null, false],
    'more disk space' => [fn () => dataUpdateConfig(sizeGb: 901), 'changed', null, true],
    'public with a login' => [fn () => $this->repository->update(['github_visibility' => GitHubVisibility::Public]), 'blocked', DatasetUpdates::PUBLIC_LOGIN, false],
    'running' => [fn () => dataUpdateRow(), 'updating', null, false],
    'a login without a value' => [fn () => putenv('YAK_DATASET_SECRET_STORE_PASSWORD'), 'missing_login', null, false],
    'a login added a moment ago' => [fn () => $this->dataset->update(['pause_reason' => DatasetUpdates::NO_VALUE . 'STORE_PASSWORD.']), 'queued', null, false],
    'no disk space' => [fn () => $this->dataset->update(['pause_reason' => 'Updates are paused: the server has 84 GB free.']), 'paused', 'Updates are paused: the server has 84 GB free.', false],
    'failed' => [fn () => $this->dataset->update(['last_error' => 'The command stopped with an error.', 'failed_attempts' => 1]), 'failed', 'The command stopped with an error.', false],
    'approved' => [fn () => null, 'queued', null, false],
    'current' => [fn () => dataUpdatePublished(), 'ready', null, false],
]);

it('marks what is new since the approval', function (): void {
    dataUpdateConfig('STORE_USERNAME, MIRROR_KEY', 1200);

    expect(datasetPageData())->toMatchArray([
        'loginNames' => ['STORE_USERNAME', 'MIRROR_KEY'],
        'logins' => [['name' => 'STORE_USERNAME', 'state' => 'server', 'isNew' => false], ['name' => 'MIRROR_KEY', 'state' => 'missing', 'isNew' => true]],
        'droppedLogins' => ['STORE_PASSWORD'], 'sizeGb' => 1200, 'approvedSizeGb' => 900,
    ]);
});

it('names the S3 settings that the server misses', function (): void {
    dataUpdateStoreConfig();

    expect(datasetPageData())->toMatchArray(['logins' => [], 'command' => null, 'prefix' => 'data/acme', 'loginNames' => ['S3 store (data/acme)']])
        ->and(datasetPageData()['missingSettings'])->toContain('YAK_DATASETS_S3_ENDPOINT');
});

it('shows the output to admins only, without logins', function (): void {
    dataUpdateRow(['output_tail' => 'denied for store-pass-9']);

    expect(datasetPageData()['output'])->toBe('denied for [redacted]')
        ->and(datasetPageData(User::factory()->create(['is_admin' => false]))['output'])->toBeNull();
});

it('opens without a call to GitHub, and lets only an admin of Yak approve', function (bool $isAdmin): void {
    Http::preventStrayRequests();
    allowOnlyStoredConfig();
    $this->actingAs(User::factory()->create(['is_admin' => $isAdmin]));

    $this->get(route('repos.settings.show', [$this->repository, 'dataset']))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Repositories/Settings/Dataset')->where('dataset.state', 'queued')->where('canApprove', $isAdmin));
    $this->get(route('repos'))->assertInertia(fn (AssertableInertia $page) => $page->where('repositories.0.needsDatasetApproval', false));
})->with([true, false]);

it('marks a dataset that waits for approval in the repository list and in the settings, for an admin only', function (bool $isAdmin): void {
    $this->dataset->update(['enabled_at' => null]);
    $this->actingAs(User::factory()->create(['is_admin' => $isAdmin]));

    $this->get(route('repos'))->assertInertia(fn (AssertableInertia $page) => $page->where('repositories.0.needsDatasetApproval', $isAdmin));
    $this->get(route('repos.edit', $this->repository))->assertInertia(fn (AssertableInertia $page) => $page->where('header.needsDatasetApproval', $isAdmin));
})->with([true, false]);
