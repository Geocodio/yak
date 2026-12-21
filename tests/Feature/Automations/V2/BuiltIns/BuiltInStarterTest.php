<?php

use App\Enums\BuiltInAutomation;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInStarter;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/api']);
});

it('starts a thread for each built-in job whose task keeps the source that the rules key on', function (BuiltInAutomation $builtIn, ThreadSource $threadSource) {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $person = User::factory()->create();

    $task = app(BuiltInStarter::class)->start($builtIn, 'acme/api', TaskMode::Fix, 'Do the work', "{$builtIn->value}-1", ['a' => 1], 'https://example.test/1', $person, $person->name);

    $thread = $task->thread()->firstOrFail();
    expect($task->source)->toBe($builtIn->value)
        ->and($task->external_id)->toBe("{$builtIn->value}-1")
        ->and($task->external_url)->toBe('https://example.test/1')
        ->and(json_decode((string) $task->context, true))->toBe(['a' => 1])
        ->and($task->responsible_user_id)->toBe($person->id)
        ->and($task->started_by_user_id)->toBeNull()
        ->and($thread->source)->toBe($threadSource)
        ->and($thread->created_by_user_id)->toBeNull()
        ->and(AutomationRun::query()->sole()->thread_id)->toBe($thread->id);
    Queue::assertPushed($builtIn === BuiltInAutomation::TunePrReviews ? ResearchYakJob::class : RunYakJob::class, fn ($job) => $job->task->is($task));
})->with([
    'ci' => [BuiltInAutomation::CiFailures, ThreadSource::Github],
    'flaky' => [BuiltInAutomation::FlakyTests, ThreadSource::Github],
    'sentry' => [BuiltInAutomation::SentryIssues, ThreadSource::Sentry],
    'preview' => [BuiltInAutomation::PreviewRepairs, ThreadSource::PreviewRepair],
    'tune' => [BuiltInAutomation::TunePrReviews, ThreadSource::Automation],
]);

it('keeps the first turn back when the caller starts it after its own transaction', function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);

    $task = app(BuiltInStarter::class)->start(BuiltInAutomation::CiFailures, 'acme/api', TaskMode::Fix, 'Fix CI', 'ci-1', [], launches: false);
    Queue::assertNothingPushed();

    app(BuiltInStarter::class)->launch($task);
    Queue::assertPushed(RunYakJob::class);
});

it('starts nothing, and says so, when no Claude account can run the work', function () {
    $task = app(BuiltInStarter::class)->start(BuiltInAutomation::SentryIssues, 'acme/api', TaskMode::Fix, 'Fix it', 'sentry-1', []);

    expect($task)->toBeNull()
        ->and(YakTask::query()->count())->toBe(0)
        ->and(Observation::query()->where('kind', 'sentry.no_account')->count())->toBe(1);
});

it('leaves no thread or task behind when the claim fails', function () {
    ClaudeAccount::factory()->system()->create(['is_default' => true]);

    expect(fn () => app(BuiltInStarter::class)->start(BuiltInAutomation::FlakyTests, 'acme/api', TaskMode::Fix, 'Fix it', 'flaky-1', [], claim: fn () => throw new RuntimeException('lost')))->toThrow(RuntimeException::class);

    expect(YakTask::query()->count())->toBe(0)->and(AutomationRun::query()->count())->toBe(0);
});
