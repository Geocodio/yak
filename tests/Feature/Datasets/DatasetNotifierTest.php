<?php

use App\DataTransferObjects\DatasetUnitState;
use App\Enums\DatasetUpdateStatus;
use App\Mail\DatasetProblemMail;
use App\Models\Dataset;
use App\Models\DatasetUpdate;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Datasets\DatasetNotifier;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeDatasetSandbox;

beforeEach(function () {
    Mail::fake();
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [DATA_TOKEN]\n"]);
    Queue::fake();
    config(['yak.channels.slack.bot_token' => 'xoxb-test', 'yak.sandbox.incus_pool' => 'tank']);
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $this->admin = User::factory()->create(['is_admin' => true, 'slack_user_id' => 'UADMIN']);
    $this->member = User::factory()->create(['is_admin' => false, 'slack_user_id' => 'UMEMBER']);
    $this->repository = Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app']);
    $this->dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'volume_name' => 'yak-data-acme-app']);
    DatasetUpdate::factory()->create(['dataset_id' => $this->dataset->id, 'output_tail' => "step 1\ncurl: (22) 403 for https://user:hunter22@store.example/x\n"]);
});

function dataMessages(): array
{
    return Http::recorded()->map(fn ($pair) => $pair[0]->data())->all();
}

it('tells every admin once, by direct message and email, with the repository, the last line and the settings link', function () {
    app(DatasetNotifier::class)->problem($this->dataset);
    app(DatasetNotifier::class)->problem($this->dataset->fresh());

    $sent = dataMessages();
    expect($sent)->toHaveCount(1)
        ->and($sent[0]['channel'])->toBe('UADMIN')
        ->and($sent[0]['text'])->toContain('acme/app')->toContain('curl: (22) 403')->not->toContain('/settings/')
        ->not->toContain('hunter22')->not->toContain('step 1');
    Mail::assertSent(DatasetProblemMail::class, 1);
    expect($this->dataset->fresh()->admins_notified_at)->not->toBeNull();
});

it('does not tell anyone while a good version exists and the last check was recent', function () {
    $version = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id]);
    $this->dataset->update(['current_version_id' => $version->id, 'checked_at' => now()->subDays(2)]);

    app(DatasetNotifier::class)->problem($this->dataset->fresh());

    Mail::assertNothingSent();
    expect(dataMessages())->toBe([]);
});

it('tells again after 7 days without a successful check, and again only after a success', function () {
    $version = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id]);
    $this->dataset->update(['current_version_id' => $version->id, 'checked_at' => now()->subDays(8)]);

    app(DatasetNotifier::class)->problem($this->dataset->fresh());
    app(DatasetNotifier::class)->problem($this->dataset->fresh());

    Mail::assertSent(DatasetProblemMail::class, 1);
});

it('tells on a first failure, clears the mark on a real success and tells again after a new failure', function () {
    Process::fake();
    putenv('YAK_DATASET_SECRET_STORE_PASSWORD');
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [DATA_TOKEN]\n"]);
    $sandbox = new FakeDatasetSandbox;
    app()->instance(DatasetSandbox::class, $sandbox);
    $this->dataset->updates()->delete();
    $this->dataset->update(['approved_secret_names' => ['DATA_TOKEN'], 'secret_names' => ['DATA_TOKEN'], 'next_check_at' => now()->subMinute()]);
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=t');

    $sandbox->unit = DatasetUnitState::Running;
    app(DatasetUpdates::class)->advance($this->dataset->fresh());
    $sandbox->unit = DatasetUnitState::Failed;
    app(DatasetUpdates::class)->advance($this->dataset->fresh());

    Mail::assertSent(DatasetProblemMail::class, 1);

    $this->travelTo(now()->addDay());
    $this->dataset->update(['next_check_at' => now()->subMinute()]);
    $sandbox->unit = DatasetUnitState::Running;
    app(DatasetUpdates::class)->advance($this->dataset->fresh());
    $sandbox->unit = DatasetUnitState::Succeeded;
    app(DatasetUpdates::class)->advance($this->dataset->fresh());

    expect($this->dataset->fresh()->admins_notified_at)->toBeNull()
        ->and($this->dataset->fresh()->current_version_id)->not->toBeNull();

    $this->travelTo(now()->addDays(8));
    $this->dataset->update(['next_check_at' => now()->subMinute()]);
    $sandbox->unit = DatasetUnitState::Running;
    app(DatasetUpdates::class)->advance($this->dataset->fresh());
    $sandbox->unit = DatasetUnitState::Failed;
    app(DatasetUpdates::class)->advance($this->dataset->fresh());

    Mail::assertSent(DatasetProblemMail::class, 2);
    putenv('YAK_DATASET_SECRET_DATA_TOKEN');
});

it('escapes the repository and the output line for Slack and shows the line in a code span', function () {
    $this->dataset->updates()->latest('id')->first()->update(['output_tail' => "oops <!channel> and <https://x|y> `rm` & more\n"]);

    app(DatasetNotifier::class)->problem($this->dataset->fresh());

    $text = dataMessages()[0]['text'];
    expect($text)->toContain('`oops &lt;!channel&gt; and &lt;https://x|y&gt; rm &amp; more`')
        ->not->toContain('<!channel>')->not->toContain('<https://x|y>');
});

it('hides a login value that reached the output line', function () {
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=tok-secret-77');
    $this->dataset->update(['secret_names' => ['DATA_TOKEN']]);
    $this->dataset->updates()->latest('id')->first()->update(['output_tail' => "bad token tok-secret-77\n"]);

    app(DatasetNotifier::class)->problem($this->dataset->fresh());

    expect(dataMessages()[0]['text'])->toContain('bad token [redacted]')->not->toContain('tok-secret-77');
    putenv('YAK_DATASET_SECRET_DATA_TOKEN');
});

it('builds the notice before it sets the mark', function () {
    $dataset = $this->dataset->fresh();
    $dataset->setRelation('repository', null);

    expect(fn () => app(DatasetNotifier::class)->problem($dataset))->toThrow(ErrorException::class);
    expect($this->dataset->fresh()->admins_notified_at)->toBeNull();
    Mail::assertNothingSent();
});

it('does not break the end of an update when the notice fails', function () {
    Process::fake();
    $this->mock(DatasetNotifier::class)->shouldReceive('problem')->andThrow(new RuntimeException('mail is down'));
    $sandbox = new FakeDatasetSandbox;
    app()->instance(DatasetSandbox::class, $sandbox);
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=t');
    $this->dataset->updates()->delete();
    $this->dataset->update(['approved_secret_names' => ['DATA_TOKEN'], 'secret_names' => ['DATA_TOKEN'], 'next_check_at' => now()->subMinute()]);

    $sandbox->unit = DatasetUnitState::Running;
    app(DatasetUpdates::class)->advance($this->dataset->fresh());
    $sandbox->unit = DatasetUnitState::Failed;
    app(DatasetUpdates::class)->advance($this->dataset->fresh());

    expect($this->dataset->updates()->latest('id')->first()->status)->toBe(DatasetUpdateStatus::Failed);
    putenv('YAK_DATASET_SECRET_DATA_TOKEN');
});
