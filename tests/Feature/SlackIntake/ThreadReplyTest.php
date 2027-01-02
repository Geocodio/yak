<?php

use App\Enums\CoOwnerRequestStatus;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchFollowUpJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\CoOwnerRequest;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

beforeEach(function () {
    slackIntakeBoot();
});

it('takes a reply as the answer to the one open question of the agent and keeps the repository', function () {
    slackIntakeHttp();
    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['Option A', 'Option B'])->toArray()])
        ->create(['source' => 'slack', 'repo' => 'my-repo', 'session_id' => 'sess_existing', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);

    slackIntakeReply('Option A')->assertSuccessful();

    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->is($task));
    expect($task->fresh()->repo)->toBe('my-repo')
        ->and($task->fresh()->clarificationAnswersAwaitingResume()['answers']['scope']['choices'])->toBe(['Option A']);
});

it('points a reply to the form when several questions are open', function () {
    slackIntakeHttp();
    $task = YakTask::factory()->withClarificationQuestions()->create(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);

    slackIntakeReply('Small')->assertSuccessful();

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Clarification
        && $job->message === ClarificationMessage::pointToForm($task->fresh()));
    Queue::assertNotPushed(RunYakJob::class);
});

it('does nothing with a reply in a thread without Yak work', function () {
    slackIntakeHttp();

    slackIntakeReply('some reply')->assertSuccessful();

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('takes the repository from a reply', function (string $reply, array $options, string $expected) {
    slackIntakeHttp();
    foreach ($options as $slug) {
        Repository::factory()->create(['slug' => $slug]);
    }
    $task = slackIntakeTask(['repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'session_id' => null, 'clarification_options' => $options, 'clarification_expires_at' => now()->addDays(3)]);

    slackIntakeReply($reply)->assertSuccessful();

    expect($task->fresh())->repo->toBe($expected)->status->toBe(TaskStatus::Pending)->clarification_options->toBeNull();
    Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job) => $job->task->is($task));
})->with([
    'the full slug' => ['acme/marketing-site', ['acme/marketing-site', 'acme/deployer'], 'acme/marketing-site'],
    'the name alone' => ['marketing-site', ['acme/marketing-site', 'acme/deployer'], 'acme/marketing-site'],
    'spaces for hyphens' => ['marketing site', ['acme/marketing-site', 'acme/deployer'], 'acme/marketing-site'],
    'a slug that holds a shorter one' => ['acme/web-app', ['acme/web', 'acme/web-app'], 'acme/web-app'],
]);

it('asks again, without listing the names, when a reply matches no repository', function () {
    slackIntakeHttp();
    $task = slackIntakeTask(['repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'session_id' => null, 'clarification_options' => ['acme/marketing-site', 'acme/deployer'], 'clarification_expires_at' => now()->addDays(3)]);

    slackIntakeReply('something unrelated')->assertSuccessful();

    expect($task->fresh())->repo->toBe('unknown')->status->toBe(TaskStatus::AwaitingClarification);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Clarification
        && ! str_contains($job->message, 'acme/marketing-site')
        && ! str_contains($job->message, 'acme/deployer')
        && ! str_contains(strtolower($job->message), 'options'));
});

it('follows up on an open pull request in the name of the person who replied', function () {
    slackIntakeHttp(['slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['real_name' => 'Jonas Lund', 'profile' => ['display_name' => 'Jonas Lund']]])]);
    $task = slackIntakeTask(['status' => TaskStatus::Success, 'slack_user_id' => 'U_REQUESTER', 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x']);

    slackIntakeReply('Please also add a test')->assertSuccessful();

    $child = YakTask::where('parent_task_id', $task->id)->sole();
    expect($child)->author_name->toBe('Jonas Lund')->slack_user_id->toBe('U_REQUESTER')->slack_follow_up_user_id->toBe('U_REPLY_USER');
    Queue::assertPushed(RunFollowUpJob::class, fn (RunFollowUpJob $job) => $job->task->is($child));
});

it('queues a reply to running work as Markdown with its author, a card and an eyes reaction', function () {
    config()->set('yak.channels.slack.workspace_url', 'https://acme.slack.com');
    slackIntakeHttp([
        'slack.com/api/users.info*' => Http::response(['ok' => true, 'user' => ['profile' => ['display_name' => 'Sarah Chen', 'image_72' => 'https://avatars.slack-edge.com/sarah_72.png']]]),
        'slack.com/api/conversations.info*' => Http::response(['ok' => true, 'channel' => ['name' => 'eng-support']]),
    ]);
    $jonas = User::factory()->create(['slack_user_id' => 'U_REPLY_USER']);
    $task = slackIntakeTask(['status' => TaskStatus::Running]);

    slackIntakeReply('<@U_REPLY_USER> see <https://example.com/logs|the logs> &amp; retry')->assertSuccessful();

    expect(PendingSteeringMessage::where('root_task_id', $task->id)->sole())
        ->text->toBe('@Sarah Chen see [the logs](https://example.com/logs) & retry')
        ->author_name->toBe('Sarah Chen')
        ->author_user_id->toBe($jonas->id)
        ->channel_card->toBe([
            'channel' => 'slack',
            'url' => 'https://acme.slack.com/archives/C123/p1234567899999999?thread_ts=111.222&cid=C123',
            'reference' => '#eng-support',
            'title' => null,
            'avatarUrl' => 'https://avatars.slack-edge.com/sarah_72.png',
            'mentions' => ['Sarah Chen'],
        ]);
    Queue::assertNotPushed(RunFollowUpJob::class);
    [$reaction] = slackIntakeSent('reactions.add');
    expect($reaction->data())->toBe(['channel' => 'C123', 'timestamp' => '1234567899.999999', 'name' => 'eyes']);
});

it('keeps a queued reply and finishes the delivery when Slack cannot be reached for the reaction', function () {
    slackIntakeHttp(['slack.com/api/reactions.add' => Http::failedConnection()]);
    $task = slackIntakeTask(['status' => TaskStatus::Running]);

    slackIntakeReply('Use the other table')->assertSuccessful()->assertWebhookJson(['handled' => 'steering']);

    expect(PendingSteeringMessage::where('root_task_id', $task->id)->count())->toBe(1)
        ->and(slackIntakeSent('reactions.add'))->toHaveCount(1);
});

it('declines a follow-up when the pull request is merged', function () {
    slackIntakeHttp();
    YakTask::factory()->merged()->create(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222', 'pr_url' => 'https://github.com/acme/web/pull/9', 'branch_name' => 'yak/x']);

    slackIntakeReply('Can you add something?')->assertSuccessful();

    Queue::assertNotPushed(RunFollowUpJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->type === NotificationType::Error && str_contains($job->message, 'already merged or closed'));
});

it('follows up on finished research with more research', function () {
    slackIntakeHttp();
    $task = slackIntakeTask(['mode' => TaskMode::Research, 'status' => TaskStatus::Success, 'session_id' => 'sess_research']);

    slackIntakeReply('What about a circuit breaker?')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    Queue::assertPushed(ResearchFollowUpJob::class, fn (ResearchFollowUpJob $job) => $job->task->parent_task_id === $task->id);
});

it('follows up on a change held for a co-owner and supersedes the request', function () {
    slackIntakeHttp();
    $held = YakTask::factory()->awaitingCoOwner()->create(['source' => 'slack', 'slack_channel' => 'C123', 'slack_thread_ts' => '111.222']);
    $request = CoOwnerRequest::factory()->create(['task_id' => $held->id]);

    slackIntakeReply('Please also add a test')->assertSuccessful()->assertWebhookJson(['handled' => 'follow_up']);

    expect($request->fresh()->status)->toBe(CoOwnerRequestStatus::Superseded)
        ->and($held->fresh()->status)->toBe(TaskStatus::Success)
        ->and(YakTask::where('parent_task_id', $held->id)->sole()->source)->toBe('slack');
    Queue::assertPushed(RunFollowUpJob::class);
});

it('retries a failed task once with the reply, leaving other waiting requests queued', function () {
    slackIntakeHttp();
    Repository::factory()->create(['slug' => 'acme/web']);
    $task = slackIntakeTask(['status' => TaskStatus::Failed, 'description' => 'Rename the button']);
    $waiting = PendingSteeringMessage::queueFor($task, 'Also update the footer', 'slack', authorName: 'Sam Example');
    PendingSteeringMessage::queueFor($task, 'CI failed on an earlier push', 'ci');

    slackIntakeReply('try the other approach')->assertSuccessful()->assertWebhookJson(['handled' => 'stopped_task_reply']);

    expect($task->fresh()->description)->toContain('try the other approach')->toContain('CI failed on an earlier push')->not->toContain('Also update the footer')
        ->and(PendingSteeringMessage::query()->pluck('id')->all())->toBe([$waiting->id]);
    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->message === 'Trying again with your note.' && $job->personalize === false);
});

it('says that a cancelled task stays stopped', function () {
    slackIntakeHttp();
    slackIntakeTask(['status' => TaskStatus::Cancelled]);

    slackIntakeReply('try again')->assertSuccessful()->assertWebhookJson(['handled' => 'stopped_task_reply']);

    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job) => $job->message === 'This was stopped. Start a new request to try again.');
});

it('retries a stopped task once when a reply that mentions Yak arrives as both events', function (array $order) {
    slackIntakeHttp();
    Repository::factory()->create(['slug' => 'acme/web']);
    slackIntakeTask(['status' => TaskStatus::Failed]);
    $text = '<@U_BOT_ID> try the other approach';

    foreach ($order as $type) {
        slackIntakeReply($text, ['type' => $type])->assertSuccessful();
    }

    expect(YakTask::count())->toBe(1)->and(PendingSteeringMessage::count())->toBe(0);
    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, 1);
})->with([
    'message first' => [['message', 'app_mention']],
    'mention first' => [['app_mention', 'message']],
]);
