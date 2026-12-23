<?php

use App\Enums\NotificationType;
use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\RepositorySlugAlias;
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

it('says the same about a closed repository as about one that Yak does not have', function (string $closed, string $unknown) {
    $answerTo = function (string $text): string {
        $sent = count(Http::recorded());
        sayToYakInSlack($text, 'U_JANE');

        return (string) collect(Http::recorded())->slice($sent)->map(fn (array $pair): mixed => $pair[0]->data()['text'] ?? null)->filter()->last();
    };

    expect($answerTo($closed))->toContain('I cannot find acme/site among')
        ->and($answerTo($unknown))->toBe(str_replace('acme/site', 'acme/nothing', $answerTo($closed)))
        ->and(YakTask::count())->toBe(0);
})->with([
    'by name' => ['in acme/site: fix the login bug', 'in acme/nothing: fix the login bug'],
    'by flag' => ['fix the login bug --repo=acme/site', 'fix the login bug --repo=acme/nothing'],
]);

it('works in the open repository when a request also mentions a closed one', function () {
    sayToYakInSlack('fix the login in acme/api and acme/site', 'U_JANE');

    expect(YakTask::sole()->repo)->toBe('acme/api');
});

it('does not take a file before a colon for a repository, and keeps it in the request', function (string $text) {
    sayToYakInSlack($text, 'U_JANE');

    expect(YakTask::sole())->repo->toBe('acme/api')->description->toBe($text);
})->with(['in app/Models: fix the login bug', 'in config/app.php: rename the timezone key', 'in README.md: fix the typo', 'in deploy.sh: fix the path', 'in index.html: fix the title', 'in main.tf: rename the bucket']);

it('answers a call for help with the help card, whichever repository it names', function (string $text) {
    sayToYakInSlack($text, 'U_JANE');

    expect(YakTask::count())->toBe(0);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'chat.postMessage') && isset($request['blocks']));
})->with(['in acme/api: help', 'in acme/api:', 'help']);

it('leaves the name of a repository out of the request', function () {
    sayToYakInSlack('in acme/api: fix the login bug', 'U_JANE');

    expect(YakTask::sole()->description)->toBe('fix the login bug');
});

it('asks which one is meant when two repositories share the name', function (string $text) {
    foreach (['acme/docs', 'umbrella/docs'] as $slug) {
        letOpen(Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]), RepositoryPermission::Write, $this->jane);
    }

    sayToYakInSlack($text, 'U_JANE');

    expect(YakTask::sole())->status->toBe(TaskStatus::AwaitingClarification)->clarification_options->toEqualCanonicalizing(['acme/docs', 'umbrella/docs']);
})->with(['in docs: fix the login bug', 'fix the login bug --repo=docs']);

it('takes a name that two repositories share out of the work on a third one', function () {
    foreach (['acme/docs', 'umbrella/docs'] as $slug) {
        letOpen(Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]), RepositoryPermission::Write, $this->jane);
    }
    YakTask::factory()->create(['source' => 'slack', 'repo' => 'acme/api', 'status' => TaskStatus::Running, 'slack_channel' => 'C_ACCESS', 'slack_thread_ts' => '1700000000.000100']);

    sayToYakInSlack('in docs: also add a test', 'U_JANE', ['thread_ts' => '1700000000.000100', 'ts' => '1700000000.000200']);

    expect(PendingSteeringMessage::count())->toBe(0)
        ->and(YakTask::query()->where('status', TaskStatus::AwaitingClarification)->sole()->clarification_options)->toEqualCanonicalizing(['acme/docs', 'umbrella/docs']);
});

it('does not ask because of a word before a colon in the middle of a sentence', function () {
    sayToYakInSlack('the total is wrong in checkout: it shows 0', 'U_JANE');

    expect(YakTask::sole())->repo->toBe('acme/api')->description->toBe('the total is wrong in checkout: it shows 0');
});

it('starts new work in a thread with open work only for another repository that the person can open', function (string $name, bool $isNew) {
    letOpen(Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/documentation']), RepositoryPermission::Write, $this->jane);
    RepositorySlugAlias::query()->create(['repository_id' => Repository::query()->where('slug', 'acme/docs')->value('id'), 'slug' => 'acme/handbook']);
    $task = YakTask::factory()->create(['source' => 'slack', 'repo' => 'acme/api', 'status' => TaskStatus::Running, 'slack_channel' => 'C_ACCESS', 'slack_thread_ts' => '1700000000.000100']);

    sayToYakInSlack("in {$name}: also add a test", 'U_JANE', ['thread_ts' => '1700000000.000100', 'ts' => '1700000000.000200']);

    expect(YakTask::query()->whereKeyNot($task->id)->pluck('repo')->all())->toBe($isNew ? ['acme/docs'] : [])
        ->and(PendingSteeringMessage::where('root_task_id', $task->id)->count())->toBe($isNew ? 0 : 1);
})->with([
    'its name' => ['acme/docs', true],
    'its name without the owner' => ['docs', true],
    'its name on GitHub' => ['acme/documentation', true],
    'its earlier name' => ['acme/handbook', true],
    'the repository of the thread' => ['acme/api', false],
    'a closed one' => ['acme/site', false],
    'an unknown one' => ['acme/nothing', false],
]);

it('asks which repository is meant when it cannot find a name, closed or unknown', function (string $name) {
    foreach (['payroll', 'geocod.io'] as $closed) {
        Repository::factory()->create(['slug' => $closed, 'github_full_name' => "acme/{$closed}", 'people_read_at' => now()]);
    }

    sayToYakInSlack("in {$name}: fix the login bug", 'U_JANE');

    expect(YakTask::sole())->status->toBe(TaskStatus::AwaitingClarification)->repo->toBe('unknown')->clarification_options->toBe(['acme/api']);
    Queue::assertNotPushed(RunYakJob::class);
})->with(['payroll', 'nothing', 'geocod.io', 'nothing.io']);

it('finds a repository by its name on GitHub and by its earlier name', function (string $name) {
    $this->api->update(['slug' => 'api', 'github_full_name' => 'acme/api-server']);
    RepositorySlugAlias::query()->create(['repository_id' => $this->api->id, 'slug' => 'acme/api']);

    sayToYakInSlack("in {$name}: fix the login bug", 'U_JANE');

    expect(YakTask::sole()->repo)->toBe('api');
})->with(['Acme/API-server', 'acme/api', 'api']);

it('says the same about a closed and an unknown repository while GitHub is not read', function (string $name) {
    Repository::query()->update(['people_read_at' => null]);

    sayToYakInSlack("fix the login bug --repo={$name}", 'U_JANE');

    expect(YakTask::count())->toBe(0);
    assertSlackSaid('GitHub does not answer, so I cannot check your access. Send this again in a few minutes.');
})->with(['acme/site', 'acme/nothing']);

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

it('takes a repository pick from somebody who can open it', function () {
    $task = YakTask::factory()->create([
        'source' => 'slack', 'repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'session_id' => null,
        'slack_channel' => 'C_ACCESS', 'slack_thread_ts' => '1700000000.000100',
        'clarification_options' => ['acme/api', 'acme/site'], 'clarification_expires_at' => now()->addDay(),
    ]);

    sayToYakInSlack('acme/api', 'U_JANE', ['thread_ts' => '1700000000.000100', 'ts' => '1700000000.000200']);

    expect($task->fresh()->repo)->toBe('acme/api');
    Queue::assertPushed(RunYakJob::class);
});

it('leaves a plain reply in the thread alone when the writer cannot open its repository', function () {
    $task = YakTask::factory()->create(['source' => 'slack', 'repo' => 'acme/api', 'status' => TaskStatus::Running, 'slack_channel' => 'C_ACCESS', 'slack_thread_ts' => '1700000000.000100']);
    $reply = fn (string $slackUserId, string $ts) => sayToYakInSlack('', $slackUserId, ['type' => 'message', 'text' => 'also add a test', 'thread_ts' => '1700000000.000100', 'ts' => $ts]);

    $reply('U_PRIYA', '1700000000.000200');
    expect(PendingSteeringMessage::count())->toBe(0);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'chat.postMessage'));

    $reply('U_JANE', '1700000000.000300');
    expect(PendingSteeringMessage::sole()->root_task_id)->toBe($task->id);
});

it('says why also when only a later repository of the thread shuts the person out', function () {
    foreach (['acme/api', 'acme/site'] as $repo) {
        YakTask::factory()->create(['source' => 'slack', 'repo' => $repo, 'status' => TaskStatus::Running, 'slack_channel' => 'C_ACCESS', 'slack_thread_ts' => '1700000000.000100']);
    }

    sayToYakInSlack('also add a test', 'U_JANE', ['thread_ts' => '1700000000.000100', 'ts' => '1700000000.000200']);

    expect(PendingSteeringMessage::count())->toBe(0);
    assertSlackSaid('You cannot open the repository of this thread on GitHub, so I cannot take your message.');
});

it('takes a click on a button only from somebody who can open the repository', function () {
    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['small', 'large'])->toArray()])->create(['source' => 'slack', 'repo' => 'acme/api']);
    $click = function (string $slackUserId) use ($task): void {
        $body = 'payload=' . urlencode((string) json_encode([
            'type' => 'block_actions',
            'user' => ['id' => $slackUserId],
            'actions' => [['action_id' => 'yak_clarify_0', 'value' => json_encode(['task' => $task->id, 'question' => 'scope', 'label' => 'small'])]],
        ]));
        $this->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, 'access-secret'))->assertOk();
    };

    $click('U_PRIYA');
    expect($task->fresh()->clarificationAnswersAwaitingResume())->toBeNull();
    Queue::assertNotPushed(RunYakJob::class);

    $click('U_JANE');
    expect($task->fresh()->clarificationAnswersAwaitingResume()['answered_by_user_id'])->toBe($this->jane->id);
});
