<?php

use App\Enums\DatasetUpdateStatus;
use App\Enums\GitHubVisibility;
use App\Jobs\AdvanceDatasetJob;
use App\Models\Dataset;
use App\Models\DatasetUpdate;
use App\Models\Repository;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->repository = Repository::factory()->create(['slug' => 'demo', 'github_full_name' => 'acme/app', 'github_visibility' => GitHubVisibility::Private]);
});

afterEach(fn () => putenv('YAK_DATASET_SECRET_STORE_PASSWORD'));

function dataUpdateCommandConfig(string $secrets = ''): void
{
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [{$secrets}]\n"]);
}

it('queues a step for each dataset that is due, paused, running or has something left to delete, with one query', function () {
    $make = fn (array $attributes = []): Dataset => Dataset::factory()->command()->enabled()->create($attributes + ['next_check_at' => now()->addHour()]);
    $ended = fn (Dataset $dataset, array $left, int $minutesAgo) => DatasetUpdate::factory()->create($left + ['dataset_id' => $dataset->id, 'status' => DatasetUpdateStatus::Failed, 'updated_at' => now()->subMinutes($minutesAgo)]);
    $due = $make(['next_check_at' => now()]);
    $neverChecked = $make(['next_check_at' => null]);
    $paused = $make(['pause_reason' => 'Updates are paused: the server has 84 GB free.']);
    $running = $make();
    DatasetUpdate::factory()->running()->create(['dataset_id' => $running->id]);
    $disabledStarting = Dataset::factory()->command()->create(['next_check_at' => now()->addHour()]);
    DatasetUpdate::factory()->create(['dataset_id' => $disabledStarting->id]);
    $sandboxLeft = $make();
    $ended($sandboxLeft, ['sandbox_name' => 'yak-data-x'], 10);
    $snapshotLeft = $make();
    $ended($snapshotLeft, ['snapshot_name' => '20261214-030000'], 10);
    $ended($make(), ['snapshot_name' => '20261214-030000'], 9);
    $ended($make(), [], 30);
    $make();
    Dataset::factory()->command()->create(['next_check_at' => now()->subMinute()]);

    DB::enableQueryLog();
    $this->artisan('yak:dataset-updates')->expectsOutputToContain('Queued 7 dataset(s).')->assertExitCode(0);

    expect(DB::getQueryLog())->toHaveCount(1)
        ->and(Queue::pushed(AdvanceDatasetJob::class)->map(fn (AdvanceDatasetJob $job): int => $job->datasetId)->sort()->values()->all())
        ->toBe([$due->id, $neverChecked->id, $paused->id, $running->id, $disabledStarting->id, $sandboxLeft->id, $snapshotLeft->id]);
});

it('turns a dataset on for an operator, and on a later call only starts an update', function (string $secrets, string $size, string $message) {
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=p');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [{$secrets}]\n{$size}"]);

    $this->artisan('yak:dataset-fetch acme/app')
        ->expectsOutputToContain('Dataset status: absent')
        ->expectsOutputToContain('No update has run yet.')
        ->expectsOutputToContain($message)
        ->expectsOutputToContain('An update is queued.')
        ->assertExitCode(0);

    $dataset = Dataset::sole();
    expect($dataset->isEnabled())->toBeTrue()
        ->and($dataset->approved_secret_names)->toBe($secrets === '' ? [] : [$secrets])
        ->and($dataset->size_cap_gb)->toBe($size === '' ? null : 900);
    Queue::assertPushed(AdvanceDatasetJob::class, 1);

    $dataset->update(['next_check_at' => now()->addDay()]);
    $this->artisan('yak:dataset-fetch demo')->doesntExpectOutputToContain('Turned on')->assertExitCode(0);

    expect($dataset->fresh()->next_check_at?->toDateTimeString())->toBe(now()->toDateTimeString());
})->with([
    'login and size' => ['STORE_PASSWORD', "  size_gb: 900\n", 'Turned on for acme/app with the logins STORE_PASSWORD and 900 GB.'],
    'neither' => ['', '', 'Turned on for acme/app with no logins and no size limit.'],
]);

it('refuses a login when the repository is public or not known to be private', function (?GitHubVisibility $visibility, string $message) {
    $this->repository->update(['github_visibility' => $visibility]);
    dataUpdateCommandConfig('STORE_PASSWORD');

    $this->artisan('yak:dataset-fetch acme/app')->expectsOutputToContain($message)->assertExitCode(1);

    expect(Dataset::sole()->isEnabled())->toBeFalse();
    Queue::assertNothingPushed();
})->with([
    'public' => [GitHubVisibility::Public, 'A public repository cannot use a login for its data.'],
    'unknown' => [null, 'Yak does not know yet whether this repository is public'],
]);

it('shows the state for --status with logins hidden, and changes and starts nothing', function () {
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD=hunter-22');
    dataUpdateCommandConfig('STORE_PASSWORD');
    $dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'name' => 'another name', 'secret_names' => ['STORE_PASSWORD'], 'next_check_at' => now()->addDay(), 'pause_reason' => "Paused for hunter-22.\e[31m"]);
    DatasetUpdate::factory()->create(['dataset_id' => $dataset->id, 'status' => DatasetUpdateStatus::Failed, 'error' => 'The command hunter-22 stopped.', 'output_tail' => "start\nlogin failed hunter-22\n\n"]);
    $before = Dataset::find($dataset->id)->getAttributes();

    $this->artisan('yak:dataset-fetch acme/app --status')
        ->expectsOutputToContain('Paused: Paused for [redacted].[31m')
        ->expectsOutputToContain('Dataset status: absent')
        ->expectsOutputToContain('Next check: ' . now()->addDay()->toDateTimeString())
        ->expectsOutputToContain('Newest update: failed')
        ->expectsOutputToContain('Error: The command [redacted] stopped.')
        ->expectsOutputToContain('Last output line: login failed [redacted]')
        ->assertExitCode(0);

    expect(Dataset::find($dataset->id)->getAttributes())->toBe($before);
    Queue::assertNothingPushed();
});

it('cuts the output line of --status at 300 characters, hides control characters and escapes console tags', function () {
    dataUpdateCommandConfig();
    $dataset = Dataset::factory()->command()->create(['repository_id' => $this->repository->id, 'secret_names' => []]);
    DatasetUpdate::factory()->create(['dataset_id' => $dataset->id, 'status' => DatasetUpdateStatus::Failed, 'output_tail' => "\e<error>red</error>\x07\u{85}\u{9B}" . str_repeat('x', 400)]);

    $this->artisan('yak:dataset-fetch acme/app --status')
        ->expectsOutputToContain('Error: none')
        ->expectsOutputToContain('Last output line: <error>red</error>' . str_repeat('x', 282))
        ->doesntExpectOutputToContain(str_repeat('x', 283))
        ->assertExitCode(0);
});

it('fails for an unknown repository or one without data, and creates no row for --status', function () {
    dataUpdateCommandConfig();
    $this->artisan('yak:dataset-fetch acme/app --status')->expectsOutputToContain('acme/app has no dataset yet.')->assertExitCode(0);

    fakeYakFiles(['config.yml' => "version: 1\n"]);
    $this->artisan('yak:dataset-fetch nope')->expectsOutputToContain('Unknown repository.')->assertExitCode(1);
    $this->artisan('yak:dataset-fetch demo')->expectsOutputToContain('demo declares no data.')->assertExitCode(1);
    $this->artisan('yak:dataset-fetch demo --status')->expectsOutputToContain('demo declares no data.')->assertExitCode(1);

    expect(Dataset::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('schedules the update check every minute without overlap and never the fetch command', function () {
    $events = collect(app(Schedule::class)->events());
    $updates = $events->sole(fn ($event): bool => str_contains((string) $event->command, 'yak:dataset-updates'));

    expect($updates->expression)->toBe('* * * * *')
        ->and($updates->withoutOverlapping)->toBeTrue()
        ->and($updates->expiresAt)->toBe(15)
        ->and($events->contains(fn ($event): bool => str_contains((string) $event->command, 'yak:dataset-fetch')))->toBeFalse();
});
