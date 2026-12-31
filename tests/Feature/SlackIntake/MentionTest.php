<?php

use App\Ai\Agents\TaskIntentClassifier;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Jobs\SendEarlyWarningJob;
use App\Jobs\SendNotificationJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    slackIntakeBoot();
    slackIntakeHttp(['slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['profile' => ['display_name' => 'Slack Person']]])]);
});

it('creates a task from a mention, starts it and acknowledges it', function () {
    Repository::factory()->default()->create(['slug' => 'my-app']);

    slackIntakePost(slackIntakeEvent('fix the login bug'))->assertSuccessful();

    $task = YakTask::sole();
    expect($task)
        ->source->toBe('slack')
        ->repo->toBe('my-app')
        ->description->toBe('fix the login bug')
        ->mode->toBe(TaskMode::Fix)
        ->status->toBe(TaskStatus::Pending)
        ->slack_channel->toBe('C123')
        ->slack_thread_ts->toBe('111.222')
        ->external_id->toBe('SLACK-' . now()->format('Ymd') . '-1')
        ->author_name->toBe('Slack Person')
        ->responsible_name->toBe('Slack Person');
    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->is($task));
    Queue::assertPushed(SendEarlyWarningJob::class, fn (SendEarlyWarningJob $job) => $job->task->is($task));
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Acknowledgment);

    slackIntakePost(slackIntakeEvent('second task', ['channel' => 'C999', 'ts' => '999.999']));

    expect(YakTask::query()->latest('id')->first()->external_id)->toBe('SLACK-' . now()->format('Ymd') . '-2');
});

it('reads a research request from its prefix or from the classifier', function (string $text, string $description, bool $asksClassifier) {
    config(['yak.intent_classifier.enabled' => true]);
    TaskIntentClassifier::fake(['research']);
    Repository::factory()->default()->create();

    slackIntakePost(slackIntakeEvent($text));

    expect(YakTask::sole())->mode->toBe(TaskMode::Research)->description->toBe($description);
    $asksClassifier
        ? TaskIntentClassifier::assertPrompted(fn (): bool => true)
        : TaskIntentClassifier::assertNeverPrompted();
})->with([
    'prefix' => ['research: investigate the memory leak', 'investigate the memory leak', false],
    'question' => ['why does the export job retry twice?', 'why does the export job retry twice?', true],
]);

it('works in the repository that the mention names and leaves the name out', function () {
    Repository::factory()->create(['slug' => 'acme/api']);

    slackIntakePost(slackIntakeEvent('in acme/api: fix the auth middleware'));

    expect(YakTask::sole())->repo->toBe('acme/api')->description->toBe('fix the auth middleware');
});

it('asks which repository with buttons only when several are active and none is named', function () {
    Repository::factory()->create(['slug' => 'acme/one']);
    Repository::factory()->default()->create(['slug' => 'acme/two']);

    slackIntakePost(slackIntakeEvent('fix something'));

    expect(YakTask::sole())
        ->repo->toBe('unknown')
        ->status->toBe(TaskStatus::AwaitingClarification)
        ->clarification_options->toHaveCount(2);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Clarification
        && ! str_contains($job->message, 'acme/one')
        && ! str_contains($job->message, 'acme/two')
        && ! str_contains(strtolower($job->message), 'options')
        && $job->personalize === false);
});

it('posts the help card instead of creating a task', function (string $text) {
    slackIntakePost(slackIntakeEvent($text))->assertOk();

    [$post] = slackIntakeSent('chat.postMessage');
    expect($post['thread_ts'])->toBe('111.222')
        ->and(json_encode($post['blocks']))->toContain("I'm Yak")->toContain('How to ask for work')
        ->and(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['a bare mention' => '', 'the word help' => 'help']);

it('does not take a sentence with the word help for a call for help', function () {
    Repository::factory()->default()->create();

    slackIntakePost(slackIntakeEvent('fix the login bug that helps users authenticate'));

    expect(YakTask::count())->toBe(1);
});

it('welcomes a person once when they open the App Home tab', function () {
    $open = fn () => slackIntakePost(slackIntakeEvent('', ['type' => 'app_home_opened', 'user' => 'U_NEW', 'tab' => 'home']))->assertOk();

    $open();
    $open();

    $posts = slackIntakeSent('chat.postMessage');
    expect($posts)->toHaveCount(1)
        ->and($posts[0]['channel'])->toBe('U_NEW')
        ->and(json_encode($posts[0]['blocks']))->toContain("I'm Yak");
});

it('creates a task from a new direct message and none from an edit of it', function () {
    Repository::factory()->default()->create();

    slackIntakePost(slackIntakeDirect('fix the login bug'));
    slackIntakePost(slackIntakeDirect('fix the logout bug', ['subtype' => 'message_changed', 'ts' => '111.999']));

    expect(YakTask::sole())
        ->description->toBe('fix the login bug')
        ->slack_channel->toBe('D123')
        ->slack_thread_ts->toBe('111.222');
    Queue::assertPushed(RunYakJob::class, 1);
});

it('answers the open question from a reply inside a direct message thread', function () {
    YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['Option A', 'Option B'])->toArray()])
        ->create(['source' => 'slack', 'slack_channel' => 'D123', 'slack_thread_ts' => '111.222']);

    slackIntakePost(slackIntakeDirect('the second option', ['thread_ts' => '111.222', 'ts' => '111.999']));

    Queue::assertPushed(RunYakJob::class);
    expect(YakTask::count())->toBe(1);
});

it('starts a new run from a mention in the thread of an expired co-owner task', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/web']);
    $expired = slackIntakeTask(['status' => TaskStatus::Expired]);
    CoOwnerRequest::factory()->create(['task_id' => $expired->id, 'repository_id' => $repository->id, 'status' => 'expired']);

    slackIntakeMention('try this again')->assertWebhookJsonPath('handled', 'task_created');

    expect(YakTask::query()->whereKeyNot($expired->id)->sole()->slack_thread_ts)->toBe('111.222');
    Queue::assertPushed(RunYakJob::class);
});
