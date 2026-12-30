<?php

use App\Enums\RepositoryPermission;
use App\Mail\DatasetProblemMail;
use App\Models\Dataset;
use App\Models\DatasetUpdate;
use App\Models\DatasetVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Datasets\DatasetNotifier;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    fakeYakFiles(['config.yml' => "version: 1\ndata:\n  name: acme data\n  mount_path: /data/geo\n  command: .yak/data.sh\n  secrets: [DATA_TOKEN]\n"]);
    config(['yak.channels.slack.bot_token' => 'xoxb-test']);
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $this->admin = User::factory()->create(['is_admin' => true, 'slack_user_id' => 'UADMIN']);
    $this->repository = Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app']);
    $this->dataset = Dataset::factory()->command()->enabled()->create(['repository_id' => $this->repository->id, 'volume_name' => 'yak-data-acme-app']);
});

afterEach(fn () => putenv('YAK_DATASET_SECRET_DATA_TOKEN'));

function dataUpdateNotify(?string $pause = null): void
{
    app(DatasetNotifier::class)->problem(test()->dataset->fresh(), $pause);
}

function dataUpdateOutput(string $tail): void
{
    DatasetUpdate::factory()->create(['dataset_id' => test()->dataset->id, 'output_tail' => $tail]);
}

/** @return list<array<string, mixed>> */
function dataUpdateSlackMessages(): array
{
    return array_values(Http::recorded()->map(fn (array $pair): array => $pair[0]->data())->all());
}

it('tells each Yak admin once, by direct message and email, with the last output line escaped and without logins', function () {
    User::factory()->create(['is_admin' => false, 'slack_user_id' => 'UMEMBER']);
    putenv('YAK_DATASET_SECRET_DATA_TOKEN=tok-secret-77');
    dataUpdateOutput("step 1\n403 <!channel> `rm` & tok-secret-77 https://user:hunter22@store.example/x\n\n");

    dataUpdateNotify('a pause that the output line replaces');
    dataUpdateNotify();

    expect(dataUpdateSlackMessages())->toBe([['channel' => 'UADMIN', 'text' => 'The data of acme/app does not download. Last output: `403 &lt;!channel&gt; rm &amp; [redacted] https://[redacted]@store.example/x`. Sandboxes keep the data they have. <' . route('repos.settings.show', ['repository' => 'acme-app', 'section' => 'dataset']) . '|Open the dataset in Yak>']])
        ->and($this->dataset->fresh()->admins_notified_at?->toDateTimeString())->toBe(now()->toDateTimeString());
    Mail::assertSent(DatasetProblemMail::class, fn (DatasetProblemMail $mail): bool => $mail->hasTo($this->admin->email)
        && $mail->repositoryName === 'acme/app' && str_ends_with($mail->datasetUrl, '/repos/acme-app/settings/dataset') && $mail->pause === ''
        && $mail->lastLine === '403 <!channel> `rm` & [redacted] https://[redacted]@store.example/x');
    Mail::assertSentCount(1);
});

it('says the pause sentence when there is no output, and cuts a long line at 300 characters', function (string $tail, ?string $pause, string $detail) {
    if ($tail !== '') {
        dataUpdateOutput($tail);
    }

    dataUpdateNotify($pause);

    expect(dataUpdateSlackMessages()[0]['text'])->toBe("The data of acme/app does not download.{$detail} Sandboxes keep the data they have. <" . route('repos.settings.show', ['repository' => 'acme-app', 'section' => 'dataset']) . '|Open the dataset in Yak>');
})->with([
    'a pause' => ['', 'Disk <full>.', ' Disk &lt;full&gt;.'],
    'nothing to say' => ['', null, ''],
    'a long line' => [str_repeat('x', 301), null, ' Last output: `' . str_repeat('x', 300) . '`.'],
]);

it('stays quiet about a dataset with data until 7 days passed without a successful check', function (string $column, int $seconds, int $sent) {
    $version = DatasetVersion::factory()->create(['dataset_id' => $this->dataset->id]);
    $this->dataset->update(['current_version_id' => $version->id, $column => now()->subSeconds($seconds)]);

    dataUpdateNotify();

    Mail::assertSentCount($sent);
})->with([
    'checked just under 7 days ago' => ['checked_at', 604799, 0],
    'checked 7 days ago' => ['checked_at', 604800, 1],
    'never checked, fetched recently' => ['last_fetched_at', 60, 0],
    'never checked, fetched 7 days ago' => ['last_fetched_at', 604800, 1],
]);

it('tells only people who can open the repository, and without such a Yak admin its GitHub admins', function () {
    askGitHubWhoOpensRepositories();
    [$maintainer, $writer] = User::factory()->count(2)->create(['is_admin' => false]);
    letOpen($this->repository, RepositoryPermission::Admin, $maintainer);
    letOpen($this->repository, RepositoryPermission::Write, $writer);

    dataUpdateNotify();

    Mail::assertSent(DatasetProblemMail::class, fn (DatasetProblemMail $mail): bool => $mail->hasTo($maintainer->email));
    Mail::assertSentCount(1);

    letOpen($this->repository, RepositoryPermission::Write, $this->admin);
    $this->dataset->update(['admins_notified_at' => null]);
    Mail::fake();
    dataUpdateNotify();

    Mail::assertSent(DatasetProblemMail::class, fn (DatasetProblemMail $mail): bool => $mail->hasTo($this->admin->email));
    Mail::assertSentCount(1);
});

it('leaves the mark unset when nobody can be told, so a later failure looks again', function () {
    askGitHubWhoOpensRepositories();

    dataUpdateNotify();

    expect($this->dataset->fresh()->admins_notified_at)->toBeNull();
    Mail::assertNothingSent();
});

it('sets the mark only after the notice could be built', function () {
    $dataset = $this->dataset->fresh();
    $dataset->setRelation('repository', null);

    expect(fn () => app(DatasetNotifier::class)->problem($dataset))->toThrow(ErrorException::class)
        ->and($this->dataset->fresh()->admins_notified_at)->toBeNull();
    Mail::assertNothingSent();
});
