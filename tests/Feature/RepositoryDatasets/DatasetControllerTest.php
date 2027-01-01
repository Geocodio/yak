<?php

use App\Enums\GitHubVisibility;
use App\Jobs\AdvanceDatasetJob;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\User;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function (): void {
    Queue::fake();
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=p');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_PASSWORD]\n  size_gb: 50\n"]);
    $this->repository = Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app', 'github_visibility' => GitHubVisibility::Private]);
    $this->actingAs(User::factory()->create(['is_admin' => true]));
});

afterEach(fn () => putenv('YAK_DATASET_SECRET_STORE_PASSWORD'));

/** @param array<string, mixed> $payload */
function dataSetupPost(string $action, array $payload = []): TestResponse
{
    return test()->postJson(route("repos.dataset.{$action}", test()->repository), $payload);
}

it('lets an admin approve the logins and size they saw, and starts an update', function (): void {
    allowOnlyStoredConfig();

    dataSetupPost('enable', ['secret_names' => ['STORE_PASSWORD'], 'size_gb' => '50'])
        ->assertRedirect()
        ->assertSessionHas('success', 'Data turned on. An update is queued.');

    $dataset = Dataset::sole();
    expect($dataset->isEnabled())->toBeTrue()
        ->and($dataset->approved_secret_names)->toBe(['STORE_PASSWORD'])
        ->and($dataset->size_cap_gb)->toBe(50)
        ->and($dataset->enabled_by_user_id)->toBe(auth()->id());
    Queue::assertPushed(AdvanceDatasetJob::class, 1);
});

it('takes the logins in any order and data without a size', function (): void {
    putenv('YAK_DATASET_SECRET_OTHER_TOKEN=t');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_PASSWORD, OTHER_TOKEN]\n"]);

    try {
        dataSetupPost('enable', ['secret_names' => ['STORE_PASSWORD', 'OTHER_TOKEN'], 'size_gb' => null])->assertRedirect();
    } finally {
        putenv('YAK_DATASET_SECRET_OTHER_TOKEN');
    }

    expect(Dataset::sole()->isEnabled())->toBeTrue()
        ->and(Dataset::sole()->size_cap_gb)->toBeNull();
});

it('approves an S3 store with the longest prefix that the config allows', function (): void {
    $prefix = str_repeat('a', 500);
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  prefix: {$prefix}\n  version_key: data/CURRENT\n"]);

    dataSetupPost('enable', ['secret_names' => ["S3 store ({$prefix})"], 'size_gb' => null])->assertRedirect();

    expect(Dataset::sole()->isEnabled())->toBeTrue();
});

it('refuses to approve anything but what the config asks for now', function (): void {
    foreach ([
        [['secret_names' => ['OTHER'], 'size_gb' => 50], 'settings'],
        [['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 500], 'settings'],
        [['secret_names' => ['STORE_PASSWORD']], 'settings'],
        [['size_gb' => 50], 'secret_names'],
        [['secret_names' => 'STORE_PASSWORD', 'size_gb' => 50], 'secret_names'],
        [['secret_names' => array_fill(0, 11, 'A'), 'size_gb' => 50], 'secret_names'],
        [['secret_names' => [str_repeat('A', 521)], 'size_gb' => 50], 'secret_names.0'],
        [['secret_names' => [['A']], 'size_gb' => 50], 'secret_names.0'],
        [['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 0], 'size_gb'],
        [['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 'big'], 'size_gb'],
    ] as [$payload, $field]) {
        dataSetupPost('enable', $payload)->assertStatus(422)->assertJsonValidationErrors([$field]);
    }

    dataSetupPost('enable', ['secret_names' => ['OTHER'], 'size_gb' => 50])->assertJsonPath('errors.settings.0', DatasetUpdates::SETTINGS_CHANGED);

    expect(Dataset::sole()->isEnabled())->toBeFalse();
    Queue::assertNothingPushed();
});

it('refuses logins for a public repository or one with an unknown visibility', function (?GitHubVisibility $visibility, string $message): void {
    $this->repository->update(['github_visibility' => $visibility]);

    dataSetupPost('enable', ['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 50])
        ->assertStatus(422)
        ->assertJsonPath('errors.settings.0', $message);

    expect(Dataset::sole()->enabled_at)->toBeNull();
    Queue::assertNothingPushed();
})->with([
    'public' => [GitHubVisibility::Public, 'A public repository cannot use a login for its data.'],
    'unknown' => [null, 'Yak does not know yet whether this repository is public, so it cannot use data downloaded with a login. Try again after the next repository sync.'],
]);

it('turns a member away from every action and changes nothing', function (): void {
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'last_error' => 'x', 'failed_attempts' => 1]);
    $this->actingAs(User::factory()->create(['is_admin' => false]));

    dataSetupPost('enable', ['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 50])->assertForbidden();
    dataSetupPost('disable')->assertForbidden();
    dataSetupPost('retry')->assertForbidden();

    expect($dataset->fresh()->isEnabled())->toBeTrue()
        ->and($dataset->fresh()->next_check_at)->toBeNull();
    Queue::assertNothingPushed();
});

it('turns updates off and keeps the data', function (): void {
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id]);

    dataSetupPost('disable')->assertRedirect()->assertSessionHas('success', 'Data updates turned off. Sandboxes keep the data they have.');

    expect($dataset->fresh()->isEnabled())->toBeFalse();
});

it('starts an update now, with or without a failure, and two clicks start one update', function (?int $hoursUntilCheck, array $failure): void {
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'next_check_at' => $hoursUntilCheck === null ? null : now()->addHours($hoursUntilCheck), ...$failure]);

    dataSetupPost('retry')->assertRedirect();
    dataSetupPost('retry')->assertRedirect();

    Queue::assertPushed(AdvanceDatasetJob::class, 1);
    expect($dataset->fresh()->next_check_at->equalTo(now()))->toBeTrue();
})->with([
    'a check planned for tomorrow' => [24, []],
    'no check planned' => [null, []],
    'after a failure' => [1, ['last_error' => 'The command stopped with an error.', 'failed_attempts' => 1]],
]);

it('starts no update of a dataset that is off', function (): void {
    Dataset::factory()->command()->create(['repository_id' => $this->repository->id]);

    dataSetupPost('retry')->assertStatus(422)->assertJsonPath('errors.retry.0', 'Updates are off for this dataset.');

    Queue::assertNothingPushed();
});

it('queues no retry while an update runs', function (): void {
    Dataset::factory()->command()->enabled()->running()->create(['repository_id' => $this->repository->id, 'last_error' => 'x']);

    dataSetupPost('retry')->assertRedirect();

    Queue::assertNothingPushed();
});
