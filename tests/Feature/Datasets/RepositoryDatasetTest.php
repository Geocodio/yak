<?php

use App\Enums\GitHubVisibility;
use App\Jobs\AdvanceDatasetJob;
use App\Models\Dataset;
use App\Models\Repository;
use App\Models\User;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=p');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_PASSWORD]\n  size_gb: 50\n"]);
    $this->repository = Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app', 'github_visibility' => GitHubVisibility::Private]);
    $this->admin = User::factory()->create(['is_admin' => true]);
});

afterEach(fn () => putenv('YAK_DATASET_SECRET_STORE_PASSWORD'));

it('lets an admin approve the logins and size they saw, and starts an update', function () {
    $this->actingAs($this->admin)
        ->postJson(route('repos.dataset.enable', $this->repository), ['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 50])
        ->assertRedirect();

    $dataset = Dataset::sole();
    expect($dataset->isEnabled())->toBeTrue()
        ->and($dataset->approved_secret_names)->toBe(['STORE_PASSWORD'])
        ->and($dataset->size_cap_gb)->toBe(50)
        ->and($dataset->enabled_by_user_id)->toBe($this->admin->id);
    Queue::assertPushed(AdvanceDatasetJob::class, 1);
});

it('refuses to approve settings that changed since the admin saw them', function (array $payload) {
    $this->actingAs($this->admin)->postJson(route('repos.dataset.enable', $this->repository), $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors(['settings'])
        ->assertJsonPath('errors.settings.0', 'The settings changed. Check them again.');

    expect(Dataset::sole()->isEnabled())->toBeFalse();
    Queue::assertNothingPushed();
})->with([
    'other logins' => [['secret_names' => ['OTHER'], 'size_gb' => 50]],
    'other size' => [['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 500]],
    'no size' => [['secret_names' => ['STORE_PASSWORD']]],
]);

it('gives a member 403 and changes nothing', function (string $route, array $payload) {
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'last_error' => 'x', 'failed_attempts' => 1]);

    $this->actingAs(User::factory()->create(['is_admin' => false]))->postJson(route($route, $this->repository), $payload)->assertForbidden();

    expect($dataset->fresh()->isEnabled())->toBeTrue()->and($dataset->fresh()->failed_attempts)->toBe(1);
    Queue::assertNothingPushed();
})->with([
    'enable' => ['repos.dataset.enable', ['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 50]],
    'disable' => ['repos.dataset.disable', []],
    'retry' => ['repos.dataset.retry', []],
]);

it('turns updates off and keeps the data', function () {
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id]);

    $this->actingAs($this->admin)->postJson(route('repos.dataset.disable', $this->repository))->assertRedirect();

    expect($dataset->fresh()->isEnabled())->toBeFalse();
});

it('retries only after a failure, and two retries in a row start one update', function () {
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'next_check_at' => now()->addDay()]);

    $this->actingAs($this->admin)->postJson(route('repos.dataset.retry', $this->repository))->assertStatus(422);
    Queue::assertNothingPushed();

    $dataset->update(['last_error' => 'The command stopped with an error.', 'failed_attempts' => 1]);
    $this->postJson(route('repos.dataset.retry', $this->repository))->assertRedirect();
    $this->postJson(route('repos.dataset.retry', $this->repository))->assertRedirect();

    Queue::assertPushed(AdvanceDatasetJob::class, 1);
});

it('refuses logins for a public repository or one with an unknown visibility', function (?GitHubVisibility $visibility) {
    $this->repository->update(['github_visibility' => $visibility]);

    $this->actingAs($this->admin)
        ->postJson(route('repos.dataset.enable', $this->repository), ['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 50])
        ->assertStatus(422)
        ->assertJsonPath('errors.settings.0', $visibility === null ? 'Yak does not know yet whether this repository is public, so it cannot use data downloaded with a login. Try again after the next repository sync.' : 'A public repository cannot use a login for its data.');

    expect(Dataset::sole()->enabled_at)->toBeNull();
    Queue::assertNothingPushed();
})->with(['public' => [GitHubVisibility::Public], 'unknown' => [null]]);

it('accepts logins for a private repository', function () {
    $this->repository->update(['github_visibility' => GitHubVisibility::Private]);

    $this->actingAs($this->admin)
        ->postJson(route('repos.dataset.enable', $this->repository), ['secret_names' => ['STORE_PASSWORD'], 'size_gb' => 50])
        ->assertRedirect();

    expect(Dataset::sole()->isEnabled())->toBeTrue();
});

it('claims a retry once, and a failed dataset with no check time is claimed too', function () {
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'last_error' => 'x', 'failed_attempts' => 1, 'next_check_at' => null]);

    $this->actingAs($this->admin)->postJson(route('repos.dataset.retry', $this->repository))->assertRedirect();
    $this->postJson(route('repos.dataset.retry', $this->repository))->assertRedirect();

    Queue::assertPushed(AdvanceDatasetJob::class, 1);
    expect($dataset->fresh()->next_check_at)->not->toBeNull();
});
