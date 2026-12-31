<?php

use App\Enums\NotificationType;
use App\Enums\RepositoryPermission;
use App\Enums\TaskStatus;
use App\Enums\ThreadVisibility;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\RepositorySlugAlias;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/helpers.php';

beforeEach(function (): void {
    slackIntakeBoot();
    askGitHubWhoOpensRepositories();
    slackIntakeHttp(['slack.com/api/users.info*' => Http::response(['ok' => false, 'error' => 'users_not_found'])]);

    $this->api = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->site = Repository::factory()->create(['slug' => 'acme/site', 'github_full_name' => 'acme/site']);
    $this->jane = User::factory()->withGitHub(101, 'jane')->create(['slack_user_id' => 'U_JANE']);
    $this->priya = User::factory()->withGitHub(102, 'priya')->create(['slack_user_id' => 'U_PRIYA']);
    letOpen($this->api, RepositoryPermission::Write, $this->jane);
    letOpen($this->site, RepositoryPermission::Write, $this->priya);
});

function slackAccessSay(string $text, string $slackUserId = 'U_JANE', array $event = []): void
{
    slackIntakePost(slackIntakeEvent($text, ['user' => $slackUserId, ...$event]))->assertSuccessful();
}

/** A later message in the thread of the running work. */
function slackAccessSayInThread(string $text, string $slackUserId = 'U_JANE', array $event = []): void
{
    slackAccessSay($text, $slackUserId, ['thread_ts' => '111.222', 'ts' => '111.333', ...$event]);
}

/** Running work of the Slack thread in a repository, inside a team thread of Yak when asked for. */
function slackAccessWork(string $repo, bool $hasThread): YakTask
{
    $threadId = $hasThread ? Thread::factory()->create(['repo' => $repo, 'visibility' => ThreadVisibility::Team])->id : null;

    return slackIntakeTask(['repo' => $repo, 'status' => TaskStatus::Running, ...($threadId === null ? [] : ['thread_id' => $threadId])]);
}

/** @return list<string> */
function slackAccessSaid(): array
{
    return array_map(fn (Request $request): string => (string) ($request['text'] ?? ''), slackIntakeSent('chat.postMessage'));
}

const SLACK_ACCESS_AGAIN = 'GitHub does not answer, so I cannot check your access. Send this again in a few minutes.';
const SLACK_ACCESS_REFUSED = 'You cannot open the repository of this thread on GitHub, so I cannot take your message.';

it('asks somebody without a GitHub account to connect one and starts nothing', function (string $slackUserId, string $text) {
    User::factory()->create(['slack_user_id' => 'U_UNLINKED']);

    slackAccessSay($text, $slackUserId);

    expect(YakTask::count())->toBe(0)
        ->and(slackAccessSaid())->toBe(['I need to know who you are on GitHub before I can start. <' . route('settings.github.connect') . '|Connect GitHub>, then send your request again.'])
        ->and(slackIntakeSent('chat.postMessage')[0]['thread_ts'])->toBe('111.222');
    Queue::assertNothingPushed();
})->with(['nobody Yak knows' => 'U_STRANGER', 'a Yak user' => 'U_UNLINKED'])
    ->with(['naming a repository' => 'in acme/api: fix the login bug', 'naming none' => 'fix the login bug']);

it('says the same about a closed repository as about one that Yak does not have', function (string $request) {
    slackAccessSay(sprintf($request, 'acme/site'));
    slackAccessSay(sprintf($request, 'acme/nothing'), 'U_JANE', ['ts' => '222.333']);

    [$closed, $unknown] = slackAccessSaid();
    expect($closed)->toContain('I cannot find acme/site among the repositories that you can open on GitHub.')
        ->and($unknown)->toBe(str_replace('acme/site', 'acme/nothing', $closed))
        ->and(YakTask::count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['by name' => 'in %s: fix the login bug', 'by flag' => 'fix the login bug --repo=%s']);

it('asks to try again, for a closed and an unknown repository alike, while GitHub is not read', function (string $name, ?int $daysOld) {
    Repository::query()->update(['people_read_at' => $daysOld === null ? null : now()->subDays($daysOld)]);

    slackAccessSay("fix the login bug --repo={$name}");

    expect(YakTask::count())->toBe(0)->and(slackAccessSaid())->toBe([SLACK_ACCESS_AGAIN]);
})->with([
    'closed, never read' => ['acme/site', null],
    'unknown, never read' => ['acme/nothing', null],
    'open, read too long ago' => ['acme/api', 2],
]);

it('starts work in the one repository that the person can open, in their name', function (string $text, string $description) {
    slackAccessSay($text);

    expect(YakTask::sole())
        ->repo->toBe('acme/api')
        ->description->toBe($description)
        ->started_by_user_id->toBe($this->jane->id);
    Queue::assertPushed(RunYakJob::class);
})->with([
    'no name' => ['fix the login bug', 'fix the login bug'],
    'its name, which leaves the request' => ['in acme/api: fix the login bug', 'fix the login bug'],
    'beside a closed one' => ['fix the login in acme/api and acme/site', 'fix the login in acme/api and acme/site'],
    'a path before a colon stays' => ['in app/Models: fix the login bug', 'in app/Models: fix the login bug'],
    'a file before a colon stays' => ['in README.md: fix the typo', 'in README.md: fix the typo'],
    'a script before a colon stays' => ['in deploy.sh: fix the path', 'in deploy.sh: fix the path'],
    'a word before a colon mid sentence' => ['the total is wrong in checkout: it shows 0', 'the total is wrong in checkout: it shows 0'],
]);

it('answers a call for help with the help card, whichever repository it names', function (string $text) {
    slackAccessSay($text);

    expect(YakTask::count())->toBe(0)->and(slackIntakeSent('chat.postMessage')[0]['blocks'])->not->toBeEmpty();
})->with(['in acme/api: help', 'in acme/api:']);

it('offers only the repositories that the person can open when it asks which one', function () {
    $docs = Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs']);
    letOpen($docs, RepositoryPermission::Read, $this->jane);

    slackAccessSay('fix the login bug');

    expect(YakTask::sole())->status->toBe(TaskStatus::AwaitingClarification)->clarification_options->toEqualCanonicalizing(['acme/api', 'acme/docs']);
});

it('asks which repository is meant when it cannot find a name that opens the message', function (string $name) {
    foreach (['payroll', 'geocod.io'] as $closed) {
        Repository::factory()->create(['slug' => $closed, 'github_full_name' => "acme/{$closed}", 'people_read_at' => now()]);
    }

    slackAccessSay("in {$name}: fix the login bug");

    expect(YakTask::sole())->status->toBe(TaskStatus::AwaitingClarification)->repo->toBe('unknown')->clarification_options->toBe(['acme/api']);
    Queue::assertNotPushed(RunYakJob::class);
})->with(['payroll', 'nothing', 'geocod.io', 'nothing.io']);

it('finds a repository by its name on GitHub and by its earlier name', function (string $name) {
    $this->api->update(['slug' => 'api', 'github_full_name' => 'acme/api-server']);
    RepositorySlugAlias::query()->create(['repository_id' => $this->api->id, 'slug' => 'acme/api']);

    slackAccessSay("in {$name}: fix the login bug");

    expect(YakTask::sole()->repo)->toBe('api');
})->with(['Acme/API-server', 'acme/api', 'api']);

it('asks which one is meant when two repositories share a name, also in a thread with other work', function (string $text, bool $inThread) {
    foreach (['acme/docs', 'umbrella/docs'] as $slug) {
        letOpen(Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]), RepositoryPermission::Write, $this->jane);
    }
    if ($inThread) {
        slackIntakeTask(['repo' => 'acme/api', 'status' => TaskStatus::Running]);
    }

    $inThread ? slackAccessSayInThread($text) : slackAccessSay($text);

    expect(PendingSteeringMessage::count())->toBe(0)
        ->and(YakTask::query()->where('status', TaskStatus::AwaitingClarification)->sole()->clarification_options)->toEqualCanonicalizing(['acme/docs', 'umbrella/docs']);
})->with([
    'by name' => ['in docs: fix the login bug', false],
    'by flag' => ['fix the login bug --repo=docs', false],
    'in a thread' => ['in docs: also add a test', true],
]);

it('starts new work in a thread only for another repository that the person can open', function (string $name, bool $isNew) {
    $docs = Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/documentation']);
    letOpen($docs, RepositoryPermission::Write, $this->jane);
    RepositorySlugAlias::query()->create(['repository_id' => $docs->id, 'slug' => 'acme/handbook']);
    $task = slackIntakeTask(['repo' => 'acme/api', 'status' => TaskStatus::Running]);

    slackAccessSayInThread("in {$name}: also add a test");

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

it('does not let somebody without access steer or stop the work of a thread, and says why', function (string $text, array $repositories, bool $hasThread) {
    $tasks = array_map(fn (string $repo): YakTask => slackAccessWork($repo, $hasThread), $repositories);

    slackAccessSayInThread($text);

    expect(PendingSteeringMessage::count())->toBe(0)
        ->and(YakTask::count())->toBe(count($tasks))
        ->and(end($tasks)->fresh()->status)->toBe(TaskStatus::Running)
        ->and(slackIntakeSent('reactions.add'))->toBe([])
        ->and(slackAccessSaid())->toBe([SLACK_ACCESS_REFUSED]);
})->with([
    'a steering message' => ['also add a test', ['acme/site'], false],
    'a stop' => ['stop', ['acme/site'], false],
    'in a Yak thread' => ['also add a test', ['acme/site'], true],
    'only a later repository of the thread is closed' => ['also add a test', ['acme/api', 'acme/site'], false],
]);

it('leaves a plain reply alone when the writer cannot open the repository', function (bool $hasThread) {
    $task = slackAccessWork('acme/api', $hasThread);

    slackIntakeReply('also add a test', ['user' => 'U_PRIYA'])->assertWebhookJson(['skipped' => 'no_access']);

    expect(PendingSteeringMessage::count())->toBe(0)->and(slackAccessSaid())->toBe([]);

    slackIntakeReply('also add a test', ['user' => 'U_JANE', 'ts' => '111.444']);

    expect(PendingSteeringMessage::sole()->root_task_id)->toBe($task->id);
})->with(['without a Yak thread' => false, 'in a Yak thread' => true]);

it('keeps out a reply to a Yak thread that works in a closed repository, though the task is in an open one', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/site', 'visibility' => ThreadVisibility::Team]);
    slackIntakeTask(['repo' => 'acme/api', 'status' => TaskStatus::Running, 'thread_id' => $thread->id]);

    slackIntakeReply('also add a test', ['user' => 'U_JANE'])->assertWebhookJson(['skipped' => 'no_access']);

    expect(PendingSteeringMessage::count())->toBe(0);
});

it('takes a repository pick only from somebody who can open it', function () {
    $task = slackIntakeTask(['repo' => 'unknown', 'status' => TaskStatus::AwaitingClarification, 'session_id' => null, 'clarification_options' => ['acme/api', 'acme/site'], 'clarification_expires_at' => now()->addDay()]);

    slackAccessSayInThread('acme/site');

    expect($task->fresh())->repo->toBe('unknown')->status->toBe(TaskStatus::AwaitingClarification);
    Queue::assertNotPushed(RunYakJob::class);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::Error && str_contains($job->message, 'I cannot find acme/site among'));

    slackAccessSayInThread('acme/api', 'U_JANE', ['ts' => '111.444']);

    expect($task->fresh()->repo)->toBe('acme/api');
    Queue::assertPushed(RunYakJob::class);
});

it('takes a click on an answer button only from somebody who can open the repository', function () {
    $task = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['small', 'large'])->toArray()])->create(['source' => 'slack', 'repo' => 'acme/api']);
    $click = function (string $slackUserId) use ($task): void {
        $body = 'payload=' . urlencode((string) json_encode([
            'type' => 'block_actions',
            'user' => ['id' => $slackUserId],
            'actions' => [['action_id' => 'yak_clarify_0', 'value' => json_encode(['task' => $task->id, 'question' => 'scope', 'label' => 'small'])]],
        ]));
        $this->call('POST', '/webhooks/slack/interactive', content: $body, server: signSlackInteractivePayload($body, SLACK_INTAKE_SECRET))->assertOk();
    };

    $click('U_PRIYA');

    expect($task->fresh()->clarificationAnswersAwaitingResume())->toBeNull();
    Queue::assertNotPushed(RunYakJob::class);

    $click('U_JANE');

    expect($task->fresh()->clarificationAnswersAwaitingResume()['answered_by_user_id'])->toBe($this->jane->id);
});
