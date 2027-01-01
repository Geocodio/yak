<?php

use App\Ai\Agents\RiskAreaGuessAgent;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\SendEarlyWarningJob;
use App\Jobs\SendNotificationJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\EarlyWarning;
use App\Services\CoOwner\EarlyWarningState;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\CoOwner\RiskAreaGuesser;
use App\Services\Remote\RemoteRead;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Ai;

const WARNED_AREA = 'Customer charges and Stripe writes';

beforeEach(function (): void {
    config(['ai.providers.anthropic.key' => 'test-key', 'yak.channels.slack.bot_token' => 'xoxb-test']);
    Ai::fakeAgent(RiskAreaGuessAgent::class, fn (): array => ['areas' => [['name' => WARNED_AREA, 'likelihood' => 90]]]);
});

/** @param array<string, mixed> $attributes */
function earlyWarningTask(array $attributes = [], string $mode = 'enforce', ?string $concerns = null, string $owner = 'Ada Lovelace', string $githubName = 'o/r'): YakTask
{
    $files = ['config.yml' => "version: 1\nco_owner_gate:\n  mode: {$mode}\n"];
    if ($concerns !== 'none') {
        $files['risk-profile.yml'] = $concerns ?? concernsYaml();
    }
    fakeYakFiles($files);
    $repository = Repository::factory()->create([
        'github_full_name' => $githubName,
        'default_responsible_user_id' => User::factory()->create(['name' => $owner])->id,
    ]);

    return YakTask::factory()->create([
        'repo' => $repository->slug, 'source' => 'slack', 'mode' => TaskMode::Fix, 'status' => TaskStatus::Pending,
        'description' => 'change the middleware', 'slack_channel' => 'C1', 'slack_thread_ts' => '55.66',
        'started_by_user_id' => null, 'slack_user_id' => null,
        ...$attributes,
    ]);
}

function earlyWarningRequester(YakTask $task, string $access): void
{
    $user = User::factory()->withGitHub()->create();
    $task->update(['started_by_user_id' => $user->id]);
    $key = GitHubWriteAccess::readKey($task->repository, $user);
    $access === 'error' ? RemoteRead::putFailure($key, 'GitHub did not answer.') : RemoteRead::put($key, $access);
}

it('warns a requester who may not write, with the guessed areas and the first name of the fallback owner', function (?string $access): void {
    $task = earlyWarningTask();
    if ($access !== null) {
        earlyWarningRequester($task, $access);
    }

    expect(app(EarlyWarning::class)->evaluate($task->fresh()))->toBe([
        'areas' => [['name' => WARNED_AREA, 'risk' => 'critical']],
        'repoName' => 'o/r',
        'fallbackName' => 'Ada',
    ]);
    RiskAreaGuessAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, WARNED_AREA . ' (critical): Code that decides how much a customer is charged or credited.')
        && str_contains($prompt->prompt, "<request>\nchange the middleware\n</request>"));
})->with([
    'nobody Yak knows' => [null],
    'read access' => ['read'],
]);

it('stays quiet and asks no model when the requester may write or GitHub cannot say', function (string $access, ?string $concerns): void {
    $task = earlyWarningTask(concerns: $concerns);
    earlyWarningRequester($task, $access);

    expect(app(EarlyWarning::class)->evaluate($task->fresh()))->toBeNull();
    RiskAreaGuessAgent::assertNeverPrompted();
})->with(['write', 'error'])->with(['with concerns' => [null], 'without concerns' => ['none']]);

it('warns a known reader about everything when there is no concerns file, without a model', function (bool $isKnown): void {
    $task = earlyWarningTask(concerns: 'none');
    if ($isKnown) {
        earlyWarningRequester($task, 'read');
    }

    expect(app(EarlyWarning::class)->evaluate($task->fresh()))->toBe($isKnown ? ['areas' => [], 'repoName' => 'o/r', 'fallbackName' => 'Ada'] : null);
    RiskAreaGuessAgent::assertNeverPrompted();
})->with(['a reader' => [true], 'nobody Yak knows' => [false]]);

it('names no fallback owner when the repository has none', function (): void {
    $task = earlyWarningTask();
    $task->repository->update(['default_responsible_user_id' => null]);

    expect(app(EarlyWarning::class)->evaluate($task->fresh())['fallbackName'])->toBeNull();
});

it('stays quiet for a task the gate will not hold', function (array $attributes, string $mode): void {
    $task = earlyWarningTask($attributes, $mode);

    expect(app(EarlyWarning::class)->evaluate($task))->toBeNull();
})->with([
    'gate off' => [[], 'off'],
    'setup' => [['mode' => TaskMode::Setup], 'enforce'],
    'review' => [['mode' => TaskMode::Review], 'enforce'],
    'research without a branch' => [['mode' => TaskMode::Research, 'branch_name' => null], 'enforce'],
    'Sentry alert' => [['source' => 'sentry'], 'enforce'],
    'flaky test' => [['source' => 'flaky-test'], 'enforce'],
    'unknown repository' => [['repo' => 'unknown'], 'enforce'],
]);

it('warns about research that already has a branch', function (): void {
    $task = earlyWarningTask(['mode' => TaskMode::Research, 'branch_name' => 'yak/research']);

    expect(app(EarlyWarning::class)->evaluate($task))->not->toBeNull();
});

it('warns about the first task of a conversation only', function (): void {
    $root = earlyWarningTask();
    $followUp = YakTask::factory()->create(['repo' => $root->repo, 'mode' => TaskMode::Fix, 'parent_task_id' => $root->id]);

    expect(app(EarlyWarning::class)->evaluate($followUp))->toBeNull();
});

it('stays quiet when no area is guessed or there is none to guess', function (string $concerns, bool $isGuessing): void {
    Ai::fakeAgent(RiskAreaGuessAgent::class, [['areas' => []]]);
    $task = earlyWarningTask(concerns: $concerns);

    expect(app(EarlyWarning::class)->evaluate($task))->toBeNull();
    $isGuessing
        ? RiskAreaGuessAgent::assertPrompted(fn (): bool => true)
        : RiskAreaGuessAgent::assertNeverPrompted();
})->with([
    'nothing guessed' => [fn (): string => concernsYaml(), true],
    'an empty list of concerns' => ["version: 2\nconcerns: []\n", false],
]);

it('keeps the state of a warning on the first task of the conversation', function (): void {
    $root = YakTask::factory()->create();
    $followUp = YakTask::factory()->create(['parent_task_id' => $root->id]);
    $coOwner = User::factory()->create();
    $state = app(EarlyWarningState::class);
    $areas = [['name' => 'Billing', 'risk' => 'critical']];

    $state->setSlackMessage($followUp, 'C1', '1.2');
    $state->tagged($followUp, $coOwner);
    $state->declined($followUp);
    expect($root->fresh()->early_warning)->toBeNull()
        ->and($root->fresh()->tagged_co_owner_user_id)->toBeNull();

    $state->start($followUp, $areas);
    $state->setSlackMessage($followUp, 'C1', '1.2');
    $shown = ['areas' => $areas, 'state' => 'shown', 'slackChannel' => 'C1', 'slackTs' => '1.2', 'taggedAt' => null];
    expect($root->fresh()->early_warning)->toEqual($shown)
        ->and($followUp->fresh()->early_warning)->toBeNull();

    $state->tagged($followUp, $coOwner);
    expect($root->fresh()->early_warning)->toEqual([...$shown, 'state' => 'tagged', 'taggedAt' => now()->toIso8601String()])
        ->and($root->fresh()->taggedCoOwner->id)->toBe($coOwner->id);

    $state->declined($followUp);
    expect($root->fresh()->early_warning['state'])->toBe('declined');
});

it('replies on the Slack thread and remembers the reply', function (TaskStatus $status): void {
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true, 'channel' => 'C1', 'ts' => '77.88'])]);
    $task = earlyWarningTask(['status' => $status]);

    SendEarlyWarningJob::dispatchSync($task);

    Http::assertSent(fn ($request): bool => $request['channel'] === 'C1' && $request['thread_ts'] === '55.66'
        && str_contains($request['blocks'][0]['text']['text'], WARNED_AREA . ' (critical risk)'));
    expect($task->fresh()->early_warning)->toMatchArray([
        'areas' => [['name' => WARNED_AREA, 'risk' => 'critical']], 'state' => 'shown', 'slackChannel' => 'C1', 'slackTs' => '77.88',
    ]);
})->with([TaskStatus::Pending, TaskStatus::Running]);

it('escapes names for Slack, but not on a button', function (): void {
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => true, 'channel' => 'C1', 'ts' => '77.88'])]);
    $task = earlyWarningTask(concerns: str_replace(WARNED_AREA, 'A<b>&c', concernsYaml()), owner: 'Ada<x> Lovelace', githubName: 'o/<r>');
    Ai::fakeAgent(RiskAreaGuessAgent::class, [['areas' => [['name' => 'A<b>&c', 'likelihood' => 90]]]]);

    SendEarlyWarningJob::dispatchSync($task);

    Http::assertSent(fn ($request): bool => str_contains($request['blocks'][0]['text']['text'], 'A&lt;b&gt;&amp;c (critical risk)')
        && str_contains($request['blocks'][0]['text']['text'], 'o/&lt;r&gt;')
        && ! str_contains($request['blocks'][0]['text']['text'], '<b>')
        && $request['blocks'][1]['elements'][1]['text']['text'] === 'No thanks, ask Ada<x> later');
});

it('shows the warning on the dashboard alone, and as a progress note to other sources', function (string $source): void {
    Bus::fake([SendNotificationJob::class]);
    $task = earlyWarningTask(['source' => $source]);

    SendEarlyWarningJob::dispatchSync($task);

    Http::assertNothingSent();
    expect($task->fresh()->early_warning['state'])->toBe('shown');
    if ($source === 'dashboard') {
        Bus::assertNotDispatched(SendNotificationJob::class);
    } else {
        Bus::assertDispatched(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Progress
            && $job->message === "On it. Heads up: this will likely touch Customer charges and Stripe writes (critical risk), so it'll need a co-owner before I open a PR. You can tag someone on the thread.");
    }
})->with(['dashboard', 'linear']);

it('does not warn twice, late or after a co-owner was asked', function (string $case): void {
    $task = earlyWarningTask();
    $followUp = YakTask::factory()->create(['repo' => $task->repo, 'mode' => TaskMode::Fix, 'parent_task_id' => $task->id]);
    match ($case) {
        'already warned' => $task->update(['early_warning' => ['state' => 'declined']]),
        'cancelled' => $task->update(['status' => TaskStatus::Cancelled]),
        'a co-owner was asked in a follow-up' => CoOwnerRequest::factory()->for($followUp, 'task')->create(),
    };
    $before = $task->fresh()->early_warning;

    SendEarlyWarningJob::dispatchSync($task);

    Http::assertNothingSent();
    RiskAreaGuessAgent::assertNeverPrompted();
    expect($task->fresh()->early_warning)->toBe($before);
})->with(['already warned', 'cancelled', 'a co-owner was asked in a follow-up']);

it('records nothing when there is nothing to warn about', function (): void {
    $task = earlyWarningTask(mode: 'off');

    SendEarlyWarningJob::dispatchSync($task);

    Http::assertNothingSent();
    expect($task->fresh()->early_warning)->toBeNull();
});

it('keeps the warning when Slack refuses the reply, and logs it', function (): void {
    Http::fake(['slack.com/api/chat.postMessage' => Http::response(['ok' => false, 'error' => 'channel_not_found'])]);
    Log::spy()->shouldReceive('channel')->andReturnSelf();
    $task = earlyWarningTask();

    SendEarlyWarningJob::dispatchSync($task);

    Log::shouldHaveReceived('warning')->once();
    expect($task->fresh()->early_warning)->toMatchArray(['state' => 'shown', 'slackTs' => null]);
});

it('reports a failure and lets the task carry on', function (): void {
    Exceptions::fake();
    $this->mock(RiskAreaGuesser::class)->shouldReceive('guess')->andThrow(new RuntimeException('boom'));
    $task = earlyWarningTask();

    SendEarlyWarningJob::dispatchSync($task);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'boom');
    expect($task->fresh()->early_warning)->toBeNull();
});
