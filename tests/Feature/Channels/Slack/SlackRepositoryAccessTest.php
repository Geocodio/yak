<?php

use App\Enums\NotificationType;
use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    fakeSlackReplyCheck();
    askGitHubWhoOpensRepositories();
    config()->set('yak.channels.slack', ['driver' => 'slack', 'bot_token' => 'xoxb-test', 'signing_secret' => 'access-secret']);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['slack.com/api/users.info*' => Http::response(['ok' => false, 'error' => 'users_not_found']), 'slack.com/*' => Http::response(['ok' => true])]);

    $this->api = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->site = Repository::factory()->create(['slug' => 'acme/site', 'github_full_name' => 'acme/site']);
    $this->jane = User::factory()->withGitHub(101, 'jane')->create(['slack_user_id' => 'U_JANE']);
    $this->priya = User::factory()->withGitHub(102, 'priya')->create(['slack_user_id' => 'U_PRIYA']);
    $this->unlinked = User::factory()->create(['slack_user_id' => 'U_UNLINKED']);
    letOpen($this->api, RepositoryPermission::Write, $this->jane);
    letOpen($this->site, RepositoryPermission::Write, $this->priya);
});

/**
 * @param  array<string, mixed>  $event
 */
function sayToYakInSlack(string $text, string $slackUserId, array $event = []): void
{
    $body = (string) json_encode([
        'type' => 'event_callback',
        'event_id' => 'Ev' . Str::random(10),
        'event' => [...['type' => 'app_mention', 'text' => "<@U_BOT_ID> {$text}", 'channel' => 'C_ACCESS', 'ts' => '1700000000.000100', 'user' => $slackUserId], ...$event],
    ]);

    test()->call('POST', '/webhooks/slack', content: $body, server: [
        'HTTP_X-Slack-Request-Timestamp' => signSlackPayload($body, 'access-secret')['X-Slack-Request-Timestamp'],
        'HTTP_X-Slack-Signature' => signSlackPayload($body, 'access-secret')['X-Slack-Signature'],
        'CONTENT_TYPE' => 'application/json',
    ])->assertSuccessful();
}

function assertSlackSaid(string $needle): void
{
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'chat.postMessage')
        && $request['thread_ts'] === '1700000000.000100'
        && str_contains((string) $request['text'], $needle));
}

it('asks somebody that Yak cannot match to a person to connect GitHub and starts nothing', function () {
    sayToYakInSlack('in acme/api: fix the login bug', 'U_STRANGER');

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
    assertSlackSaid('I need to know who you are on GitHub before I can start. <' . route('settings.github.connect') . '|Connect GitHub>, then send your request again.');
});

it('asks somebody without GitHub to connect it and starts nothing', function () {
    sayToYakInSlack('fix the login bug', 'U_UNLINKED');

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
    assertSlackSaid('Connect GitHub');
});

it('says that a repository cannot be found when the person cannot open it, whether or not it exists', function () {
    sayToYakInSlack('in acme/site: fix the login bug', 'U_JANE');

    expect(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
    assertSlackSaid('I cannot find acme/site among the repositories that you can open on GitHub.');
});

it('refuses a request that names several repositories when one of them is closed', function () {
    sayToYakInSlack('fix the login in acme/api and acme/site', 'U_JANE');

    expect(YakTask::count())->toBe(0);
    assertSlackSaid('I cannot find acme/site among');
});

it('asks the person to try again when GitHub has not said who can open the repository', function () {
    $this->api->update(['people_read_at' => now()->subDays(2)]);

    sayToYakInSlack('in acme/api: fix the login bug', 'U_JANE');

    expect(YakTask::count())->toBe(0);
    assertSlackSaid('GitHub does not answer, so I cannot check your access. Send this again in a few minutes.');
});

it('offers only the repositories that the person can open in the question which repo', function () {
    $docs = Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    letOpen($docs, RepositoryPermission::Read, $this->jane);
    Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);

    sayToYakInSlack('fix the login bug', 'U_JANE');

    $task = YakTask::sole();
    expect($task->status)->toBe(TaskStatus::AwaitingClarification)
        ->and($task->clarification_options)->toEqualCanonicalizing(['acme/api', 'acme/docs']);
});

it('uses the one repository that the person can open without asking', function () {
    sayToYakInSlack('fix the login bug', 'U_JANE');

    expect(YakTask::sole()->repo)->toBe('acme/api');
    Queue::assertPushed(RunYakJob::class);
});

it('starts a request in a repository the person can open', function () {
    sayToYakInSlack('in acme/api: fix the login bug', 'U_JANE');

    $task = YakTask::sole();
    expect($task->repo)->toBe('acme/api')->and($task->started_by_user_id)->toBe($this->jane->id);
    Queue::assertPushed(RunYakJob::class);
});

it('does not let somebody without access steer or stop the work of a thread, and says why', function (string $text) {
    $task = YakTask::factory()->create(['source' => 'slack', 'repo' => 'acme/api', 'status' => TaskStatus::Running, 'slack_channel' => 'C_ACCESS', 'slack_thread_ts' => '1700000000.000100']);

    sayToYakInSlack($text, 'U_PRIYA', ['thread_ts' => '1700000000.000100', 'ts' => '1700000000.000200']);

    expect($task->fresh()->status)->toBe(TaskStatus::Running)
        ->and(PendingSteeringMessage::count())->toBe(0)
        ->and(YakTask::count())->toBe(1);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'reactions.add'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'chat.postMessage') && $request['text'] === 'You cannot open the repository of this thread on GitHub, so I cannot take your message.');
})->with(['a steering message' => ['also add a test'], 'a stop' => ['stop']]);

it('lets somebody with access steer the work of a thread', function () {
    $task = YakTask::factory()->create(['source' => 'slack', 'repo' => 'acme/api', 'status' => TaskStatus::Running, 'slack_channel' => 'C_ACCESS', 'slack_thread_ts' => '1700000000.000100']);

    sayToYakInSlack('also add a test', 'U_JANE', ['thread_ts' => '1700000000.000100', 'ts' => '1700000000.000200']);

    expect(PendingSteeringMessage::where('root_task_id', $task->rootTask()->id)->count())->toBe(1);
});

it('does not take a repository pick from somebody who cannot open it', function () {
    $task = YakTask::factory()->create([
        'source' => 'slack', 'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'session_id' => null,
        'slack_channel' => 'C_ACCESS', 'slack_thread_ts' => '1700000000.000100',
        'clarification_options' => ['acme/api', 'acme/site'], 'clarification_expires_at' => now()->addDay(),
    ]);

    sayToYakInSlack('acme/site', 'U_JANE', ['thread_ts' => '1700000000.000100', 'ts' => '1700000000.000200']);

    expect($task->fresh()->repo)->toBe('unknown')->and($task->fresh()->status)->toBe(TaskStatus::AwaitingClarification);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error && str_contains($job->message, 'I cannot find acme/site among'));
});
