<?php

use App\Enums\DatasetUpdateStatus;
use App\Enums\DatasetVersionStatus;
use App\Enums\GitHubVisibility;
use App\Jobs\AdvanceDatasetJob;
use App\Models\Dataset;
use App\Models\DatasetClone;
use App\Models\DatasetUpdate;
use App\Models\DatasetVersion;
use App\Models\Repository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['yak.sandbox.incus_pool' => 'tank']);
    $this->repository = Repository::factory()->create(['slug' => 'demo', 'github_full_name' => 'acme/app', 'github_visibility' => GitHubVisibility::Private]);
});

/** @return list<int> */
function queuedDatasetIds(): array
{
    return Queue::pushed(AdvanceDatasetJob::class)->map(fn (AdvanceDatasetJob $job): int => $job->datasetId)->sort()->values()->all();
}

it('queues a job for each enabled dataset that is due, running, paused or has a container left, and for no other', function () {
    Queue::fake();
    $make = fn (array $attributes = []) => Dataset::factory()->command()->enabled()->create(array_merge(['next_check_at' => now()->addHour()], $attributes));
    $due = $make(['next_check_at' => now()->subMinute()]);
    $neverChecked = $make(['next_check_at' => null]);
    $paused = $make(['pause_reason' => 'Updates are paused: the server has 84 GB free.']);
    $running = $make();
    DatasetUpdate::factory()->running()->create(['dataset_id' => $running->id]);
    $disabledRunning = Dataset::factory()->command()->create(['next_check_at' => now()->addHour()]);
    DatasetUpdate::factory()->running()->create(['dataset_id' => $disabledRunning->id]);
    $leftover = $make();
    $left = DatasetUpdate::factory()->create(['dataset_id' => $leftover->id, 'status' => DatasetUpdateStatus::Failed, 'sandbox_name' => 'yak-data-x']);
    DatasetUpdate::whereKey($left->id)->update(['updated_at' => now()->subMinutes(11)]);
    $snapshotLeft = $make();
    $freshLeft = DatasetUpdate::factory()->create(['dataset_id' => $snapshotLeft->id, 'status' => DatasetUpdateStatus::Failed, 'snapshot_name' => '20261214-030000']);
    DatasetUpdate::whereKey($freshLeft->id)->update(['updated_at' => now()->subMinutes(3)]);
    $make();
    Dataset::factory()->command()->create(['next_check_at' => now()->subMinute()]);

    $this->artisan('yak:dataset-updates')->assertExitCode(0);

    expect(queuedDatasetIds())->toBe(collect([$due, $neverChecked, $paused, $running, $disabledRunning, $leftover])->pluck('id')->sort()->values()->all());
});

it('finds the datasets with one query', function () {
    Queue::fake();
    Dataset::factory()->command()->enabled()->count(5)->create(['next_check_at' => now()->subMinute()]);

    DB::enableQueryLog();
    $this->artisan('yak:dataset-updates')->assertExitCode(0);

    expect(DB::getQueryLog())->toHaveCount(1);
});

it('turns a dataset on for an operator and starts an update', function () {
    Queue::fake();
    putenv('YAK_DATASET_SECRET_STORE_USERNAME=u');
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=p');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_USERNAME, STORE_PASSWORD]\n  size_gb: 900\n"]);

    $this->artisan('yak:dataset-fetch acme/app')
        ->expectsOutputToContain('Turned on for acme/app with the logins STORE_USERNAME, STORE_PASSWORD and 900 GB.')
        ->assertExitCode(0);

    $dataset = Dataset::sole();
    expect($dataset->isEnabled())->toBeTrue()
        ->and($dataset->approved_secret_names)->toBe(['STORE_USERNAME', 'STORE_PASSWORD'])
        ->and($dataset->size_cap_gb)->toBe(900);
    Queue::assertPushed(AdvanceDatasetJob::class, 1);

    $dataset->update(['next_check_at' => now()->addDay()]);
    $this->artisan('yak:dataset-fetch demo')->doesntExpectOutputToContain('Turned on')->assertExitCode(0);
    expect($dataset->fresh()->next_check_at->lte(now()))->toBeTrue();

    putenv('YAK_DATASET_SECRET_STORE_USERNAME');
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD');
});

it('refuses a login for a public repository and writes nothing', function () {
    Queue::fake();
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_PASSWORD]\n"]);

    $this->artisan('yak:dataset-fetch acme/app')->expectsOutputToContain('A public repository cannot use a login for its data.')->assertExitCode(1);

    expect(Dataset::sole()->isEnabled())->toBeFalse();
    Queue::assertNothingPushed();
});

it('reads the state of the newest update without starting one, with the output redacted', function () {
    Queue::fake();
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=hunter-22');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_PASSWORD]\n"]);
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'secret_names' => ['STORE_PASSWORD'], 'approved_secret_names' => ['STORE_PASSWORD'], 'next_check_at' => now()->addDay()]);
    DatasetUpdate::factory()->create(['dataset_id' => $dataset->id, 'status' => DatasetUpdateStatus::Failed, 'error' => 'The command stopped with an error.', 'output_tail' => "start\nlogin failed hunter-22\n"]);

    $this->artisan('yak:dataset-fetch acme/app --status')
        ->expectsOutputToContain('failed')
        ->expectsOutputToContain('The command stopped with an error.')
        ->expectsOutputToContain('login failed [redacted]')
        ->doesntExpectOutputToContain('hunter-22')
        ->assertExitCode(0);

    Queue::assertNothingPushed();
    expect($dataset->fresh()->next_check_at->isFuture())->toBeTrue();
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD');
});

it('says the repository has no dataset yet for --status, and creates no row', function () {
    Queue::fake();
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n"]);

    $this->artisan('yak:dataset-fetch acme/app --status')->expectsOutputToContain('has no dataset yet')->assertExitCode(0);

    expect(Dataset::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('changes no field of an existing row for --status', function () {
    Queue::fake();
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: other name\n  mount_path: /data/other\n  command: .yak/other.sh\n  size_gb: 5\n"]);
    $dataset = Dataset::factory()->command()->create(['repository_id' => $this->repository->id]);
    $before = Dataset::find($dataset->id)->getAttributes();

    $this->artisan('yak:dataset-fetch acme/app --status')->assertExitCode(0);

    expect(Dataset::find($dataset->id)->getAttributes())->toBe($before);
});

it('cuts the output line of --status, hides control characters and escapes console tags', function () {
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n"]);
    $dataset = Dataset::factory()->command()->create(['repository_id' => $this->repository->id, 'secret_names' => []]);
    DatasetUpdate::factory()->create(['dataset_id' => $dataset->id, 'status' => DatasetUpdateStatus::Failed, 'output_tail' => "\e[31m<error>red</error>\x07\t\u{85}\u{9B}[0m" . str_repeat('x', 400) . "\n"]);

    $this->artisan('yak:dataset-fetch acme/app --status')
        ->expectsOutputToContain('<error>red</error>')
        ->doesntExpectOutputToContain("\e[31m")
        ->doesntExpectOutputToContain("\u{85}")
        ->doesntExpectOutputToContain("\u{9B}")
        ->doesntExpectOutputToContain(str_repeat('x', 301))
        ->assertExitCode(0);
});

it('says when the visibility is not known yet', function () {
    Queue::fake();
    $this->repository->update(['github_visibility' => null]);
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [STORE_PASSWORD]\n"]);

    $this->artisan('yak:dataset-fetch acme/app')->expectsOutputToContain('Yak does not know yet whether this repository is public')->assertExitCode(1);
});

it('fails for an unknown repository and for one without a data block', function () {
    Queue::fake();
    fakeYakFiles(['config.yml' => "version: 1\n"]);

    $this->artisan('yak:dataset-fetch nope')->expectsOutputToContain('Unknown repository.')->assertExitCode(1);
    $this->artisan('yak:dataset-fetch demo')->expectsOutputToContain('declares no data')->assertExitCode(1);
    Queue::assertNothingPushed();
});

it('sweeps orphaned clones and stranded snapshots, and is a no-op otherwise', function () {
    $dataset = Dataset::factory()->create(['repository_id' => $this->repository->id, 'volume_name' => 'yak-data-demo']);
    $v1 = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v1', 'status' => DatasetVersionStatus::Ready]);
    $v2 = DatasetVersion::factory()->create(['dataset_id' => $dataset->id, 'version' => 'v2', 'status' => DatasetVersionStatus::Ready]);
    $dataset->update(['current_version_id' => $v2->id]);
    $orphan = DatasetClone::factory()->create(['dataset_version_id' => $v2->id, 'container_name' => 'gone', 'volume_name' => 'yak-clone-thread-9']);
    Process::fake(fn ($process) => in_array('info', $process->command, true) ? Process::result(errorOutput: 'Error: Failed to fetch instance "gone" in project "default": Instance not found', exitCode: 1) : Process::result());

    $this->artisan('yak:dataset-sweep')->expectsOutputToContain('Reclaimed 2')->assertExitCode(0);

    expect($orphan->fresh()->destroyed_at)->not->toBeNull()
        ->and($v1->fresh()->status)->toBe(DatasetVersionStatus::Retired);

    $this->artisan('yak:dataset-sweep')->expectsOutputToContain('Reclaimed 0')->assertExitCode(0);
});

it('schedules the update check every minute without overlap and the sweep hourly', function () {
    $events = collect(app(Schedule::class)->events());
    $updates = $events->first(fn ($event) => str_contains($event->command, 'yak:dataset-updates'));

    expect($updates->expression)->toBe('* * * * *')
        ->and($updates->withoutOverlapping)->toBeTrue()
        ->and($updates->expiresAt)->toBe(15)
        ->and($events->contains(fn ($event) => str_contains($event->command, 'yak:dataset-sweep') && $event->expression === '0 * * * *'))->toBeTrue()
        ->and($events->contains(fn ($event) => str_contains($event->command, 'yak:dataset-fetch')))->toBeFalse();
});

it('shows the pause reason, the dataset status and the next check before the newest update for --status', function () {
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n"]);
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'secret_names' => [], 'pause_reason' => "This server has no value for STORE_PASSWORD.\e[31m<error>", 'next_check_at' => now()->addMinutes(30)]);
    DatasetUpdate::factory()->create(['dataset_id' => $dataset->id, 'status' => DatasetUpdateStatus::Failed]);

    $this->artisan('yak:dataset-fetch acme/app --status')
        ->expectsOutputToContain('Paused: This server has no value for STORE_PASSWORD.')
        ->expectsOutputToContain('Dataset status: ' . $dataset->status->value)
        ->expectsOutputToContain('Next check: ' . $dataset->fresh()->next_check_at->toDateTimeString())
        ->expectsOutputToContain('Newest update: failed')
        ->doesntExpectOutputToContain("\e[31m")
        ->assertExitCode(0);
});
