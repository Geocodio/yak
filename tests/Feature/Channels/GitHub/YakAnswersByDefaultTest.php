<?php

use App\Ai\Agents\YakRequestIntent;
use App\Channels\GitHub\AllowedPeople;
use App\Channels\GitHub\AppService;
use App\Channels\GitHub\PullRequestSummonReplier;
use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Jobs\TriageReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\FollowUpPendingComment;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\FollowUpTaskFactory;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

const ANSWER_PR_URL = 'https://github.com/acme/api/pull/9';

beforeEach(function () {
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => 'key',
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
        'installation_id' => 99,
    ]);
    config()->set('yak.followup.github_prefixes', '/yak,@yak-bot[bot],yak:');
    config()->set('yak.followup.github_review_triage_enabled', true);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 't', 'expires_at' => now()->addHour()]);
    (new ChannelServiceProvider(app()))->boot();
    Http::preventStrayRequests();
    Http::fake(['api.github.com/repos/*/issues/comments/*/reactions' => Http::response(['id' => 1], 201)]);

    // The webhook only acknowledges; ProcessWebhookJob runs the handler, so it stays real while the jobs it queues are faked.
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api', 'is_active' => true]);

    $this->owner = User::factory()->create(['github_id' => 1001, 'github_login' => 'Sam']);
    $this->other = User::factory()->create(['github_id' => 1002, 'github_login' => 'riley']);
});

/**
 * @param  array<string, mixed>  $pullRequest
 */
function fakeAnswerGitHub(array $pullRequest = []): void
{
    Http::fake([
        'api.github.com/repos/acme/api/pulls/9' => Http::response(array_replace_recursive([
            'html_url' => ANSWER_PR_URL,
            'state' => 'open',
            'user' => ['login' => 'jordan', 'type' => 'User'],
            'head' => ['ref' => 'feature/export', 'repo' => ['full_name' => 'acme/api']],
            'base' => ['repo' => ['full_name' => 'acme/api']],
        ], $pullRequest)),
        'api.github.com/*' => Http::response(['id' => 1], 201),
    ]);
}

function summonAs(string $login, string $text = '/yak rename the field'): void
{
    (new HandlePullRequestSummonJob('acme/api', 9, $login, issueCommentId: 42, issueCommentBody: $text))
        ->handle(app(AppService::class), app(FollowUpTaskFactory::class), app(PullRequestSummonReplier::class));
}

/**
 * A Yak-owned pull request: a thread, its root task and a success state.
 *
 * @param  array<string, mixed>  $thread
 * @return array{0: Thread, 1: YakTask}
 */
function yakOwnedPullRequest(User $owner, array $thread = []): array
{
    $thread = Thread::factory()->create(array_merge(['owner_user_id' => $owner->id], $thread));
    $root = YakTask::factory()->awaitingCi()->create([
        'thread_id' => $thread->id,
        'repo' => 'acme-api',
        'branch_name' => 'yak/x',
        'session_id' => 'sess',
        'pr_url' => ANSWER_PR_URL,
        'pr_number' => 9,
    ]);

    return [$thread, $root];
}

function postAnswerComment(string $body, int $githubId, string $login, ?string $prAuthor = 'jordan'): TestResponse
{
    $payload = [
        'action' => 'created',
        'issue' => ['number' => 9, 'user' => ['login' => $prAuthor], 'pull_request' => ['html_url' => ANSWER_PR_URL]],
        'comment' => ['id' => 42, 'user' => ['login' => $login, 'id' => $githubId], 'body' => $body],
        'repository' => ['full_name' => 'acme/api'],
        'installation' => ['id' => 99],
    ];

    return test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'issue_comment',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ]);
}

// Guest summons (HandlePullRequestSummonJob)

it('makes changes for the pull request author without asking the classifier', function () {
    YakRequestIntent::fake(['answer']);
    fakeAnswerGitHub();

    summonAs('Jordan');

    expect(YakTask::sole()->answer_only)->toBeFalse();
    YakRequestIntent::assertNeverPrompted();
    Queue::assertPushed(RunFollowUpJob::class);
});

it('answers only when someone else asks a question', function () {
    YakRequestIntent::fake(['answer']);
    fakeAnswerGitHub();

    summonAs('riley', '/yak why is this a queue?');

    $task = YakTask::sole();
    expect($task->answer_only)->toBeTrue()
        ->and($task->targets_external_pr)->toBeTrue()
        ->and($task->description)->not->toContain('Add new commits only');
    YakRequestIntent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->prompt, 'why is this a queue?'));
});

it('makes changes when someone else clearly asks for one', function () {
    YakRequestIntent::fake(['change']);
    fakeAnswerGitHub();

    summonAs('riley');

    expect(YakTask::sole()->answer_only)->toBeFalse();
});

it('answers only when the classifier fails', function () {
    YakRequestIntent::fake(fn () => throw new RuntimeException('provider down'));
    fakeAnswerGitHub();

    summonAs('riley');

    expect(YakTask::sole()->answer_only)->toBeTrue();
});

it('answers only for anything but a clean change answer', function () {
    YakRequestIntent::fake(['maybe']);
    fakeAnswerGitHub();

    summonAs('riley');

    expect(YakTask::sole()->answer_only)->toBeTrue();
});

it('does not treat the owner of a guest thread as privileged', function () {
    YakRequestIntent::fake(['answer']);
    fakeAnswerGitHub();
    $thread = Thread::factory()->create(['owner_user_id' => $this->owner->id]);
    $guestRoot = YakTask::factory()->success()->create([
        'thread_id' => $thread->id, 'repo' => 'acme-api', 'branch_name' => 'feature/export', 'pr_url' => ANSWER_PR_URL,
        'pr_number' => 9, 'targets_external_pr' => true, 'author_user_id' => $this->owner->id,
    ]);

    summonAs('sam', '/yak what does this do?');

    $child = YakTask::where('parent_task_id', $guestRoot->id)->sole();
    expect($child->answer_only)->toBeTrue();
    YakRequestIntent::assertPrompted(fn ($prompt): bool => true);
});

it('reuses one guest thread for repeated comments from different people', function () {
    YakRequestIntent::fake(['answer']);
    fakeAnswerGitHub();

    summonAs('riley', '/yak what does this do?');
    $root = YakTask::sole();
    YakTask::query()->whereKey($root->id)->update(['status' => 'success']);
    summonAs('casey', '/yak and this?');
    summonAs('Jordan', '/yak add a test');

    expect(YakTask::whereNull('parent_task_id')->count())->toBe(1)
        ->and(YakTask::where('parent_task_id', '!=', null)->count())->toBe(2)
        ->and(YakTask::where('parent_task_id', '!=', null)->where('answer_only', false)->count())->toBe(1);
});

it('does not queue an answer behind a running code run', function () {
    YakRequestIntent::fake(['answer']);
    fakeAnswerGitHub();
    $root = YakTask::factory()->running()->create([
        'repo' => 'acme-api', 'branch_name' => 'feature/export', 'pr_url' => ANSWER_PR_URL, 'pr_number' => 9, 'targets_external_pr' => true,
    ]);

    summonAs('riley', '/yak why?');

    expect(PendingSteeringMessage::count())->toBe(0)
        ->and(YakTask::where('parent_task_id', $root->id)->sole()->answer_only)->toBeTrue();
});

it('uses a guest root, never the private thread of a task that owns the PR', function () {
    YakRequestIntent::fake(['change']);
    fakeAnswerGitHub(['user' => ['login' => 'yak-bot[bot]', 'type' => 'Bot']]);
    [, $privateRoot] = yakOwnedPullRequest($this->owner, ['visibility' => 'private']);

    summonAs('riley');

    $guest = YakTask::where('targets_external_pr', true)->sole();
    expect($guest->parent_task_id)->toBeNull()
        ->and($guest->id)->not->toBe($privateRoot->id)
        ->and($guest->description)->toContain('opened by Yak')
        ->and(YakTask::where('parent_task_id', $privateRoot->id)->exists())->toBeFalse();
});

// Batched comments on Yak-owned pull requests (FlushFollowUpBatchJob)

function flushBatch(YakTask $root, string $author, string $body = 'rename the column'): void
{
    FollowUpPendingComment::create(['yak_task_id' => $root->id, 'pr_url' => $root->pr_url, 'body' => $body, 'author' => $author]);

    (new FlushFollowUpBatchJob($root->pr_url))->handle(app(FollowUpTaskFactory::class), app(AppService::class));
}

it('makes changes for the thread owner in a batch', function () {
    YakRequestIntent::fake(['answer']);
    [, $root] = yakOwnedPullRequest($this->owner);

    flushBatch($root, 'sam');

    expect(YakTask::where('parent_task_id', $root->id)->sole()->answer_only)->toBeFalse();
    YakRequestIntent::assertNeverPrompted();
});

it('answers only for another person in a batch unless the text asks for a change', function (string $verdict, bool $isAnswerOnly) {
    YakRequestIntent::fake([$verdict]);
    [, $root] = yakOwnedPullRequest($this->owner);

    flushBatch($root, 'riley');

    expect(YakTask::where('parent_task_id', $root->id)->sole()->answer_only)->toBe($isAnswerOnly);
})->with([
    'question' => ['answer', true],
    'explicit change' => ['change', false],
]);

// Reviews on Yak-owned pull requests (TriageReviewJob)

function triageAs(YakTask $root, string $reviewer, string $state = 'commented', string $body = '/yak rename the field'): ?YakTask
{
    Http::fake(['api.github.com/*' => Http::response([], 200)]);
    (new TriageReviewJob($root->id, 500, 9, $state, $body, $reviewer))->handle(app(AppService::class));

    return YakTask::where('parent_task_id', $root->id)->first();
}

it('acts on a /yak review from the thread owner', function () {
    YakRequestIntent::fake(['answer']);
    [, $root] = yakOwnedPullRequest($this->owner);

    expect(triageAs($root, 'sam')->answer_only)->toBeFalse();
    YakRequestIntent::assertNeverPrompted();
});

it('answers a /yak review from another person unless it clearly asks for a change', function (string $verdict, bool $isAnswerOnly) {
    YakRequestIntent::fake([$verdict]);
    [, $root] = yakOwnedPullRequest($this->owner);

    expect(triageAs($root, 'riley')->answer_only)->toBe($isAnswerOnly);
})->with([
    'question' => ['answer', true],
    'explicit change' => ['change', false],
]);

it('still acts on a changes requested review from anyone', function () {
    YakRequestIntent::fake(['answer']);
    [, $root] = yakOwnedPullRequest($this->owner);

    expect(triageAs($root, 'riley', 'changes_requested', 'Please fix the retry loop.')->answer_only)->toBeFalse();
    YakRequestIntent::assertNeverPrompted();
});

// Thread turns on a thread's own pull request (StartRepositoryTurnJob)

function startTurnAs(ThreadRepository $row, string $login, ?string $prAuthor = null, ?ThreadTurns $turns = null): void
{
    (new StartRepositoryTurnJob($row->id, 'Repository: acme/web. Rename the field.', 5, $login, $prAuthor, 'rename the field'))
        ->handle($turns ?? app(ThreadTurns::class), app(HeldEvents::class));
}

function threadWithExtraPullRequest(User $owner): ThreadRepository
{
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    [$thread] = yakOwnedPullRequest($owner);

    return ThreadRepository::factory()->for($thread)->changes()->withPullRequest(12)->create([
        'repo' => 'acme-web', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/web/pull/12',
    ]);
}

it('starts a thread turn for the thread owner', function () {
    YakRequestIntent::fake(['answer']);
    $row = threadWithExtraPullRequest($this->owner);
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldReceive('start')->once();

    startTurnAs($row, 'sam', turns: $turns);

    YakRequestIntent::assertNeverPrompted();
    expect(YakTask::where('answer_only', true)->exists())->toBeFalse();
});

it('starts a thread turn for the pull request author', function () {
    YakRequestIntent::fake(['answer']);
    $row = threadWithExtraPullRequest($this->owner);
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldReceive('start')->once();

    startTurnAs($row, 'Jordan', 'jordan', $turns);

    YakRequestIntent::assertNeverPrompted();
});

it('answers on the pull request without a thread turn when another person asks a question', function () {
    YakRequestIntent::fake(['answer']);
    $row = threadWithExtraPullRequest($this->owner);
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldNotReceive('start');

    startTurnAs($row, 'riley', 'jordan', $turns);

    $child = YakTask::where('answer_only', true)->sole();
    expect($child->repo)->toBe('acme-web')
        ->and($child->pr_url)->toBe('https://github.com/acme/web/pull/12')
        ->and($child->pr_number)->toBe(12)
        ->and($child->branch_name)->toBe('yak/x')
        ->and($child->targets_external_pr)->toBeTrue()
        ->and($child->session_id)->toBeNull();
    Queue::assertPushed(RunFollowUpJob::class, fn ($job): bool => $job->task->is($child));
});

it('starts a thread turn when another person clearly asks for a change', function () {
    YakRequestIntent::fake(['change']);
    $row = threadWithExtraPullRequest($this->owner);
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldReceive('start')->once();

    startTurnAs($row, 'riley', 'jordan', $turns);
});

// Visibility in the webhook

it('sends a comment to the guest thread when the PR thread is private and the commenter cannot see it', function () {
    [$thread] = yakOwnedPullRequest($this->owner, ['visibility' => 'private']);

    postAnswerComment('/yak what does this do?', 1002, 'riley')->assertOk();

    Queue::assertPushed(HandlePullRequestSummonJob::class, fn ($job): bool => $job->summonerLogin === 'riley');
    expect(FollowUpPendingComment::count())->toBe(0)
        ->and(YakTask::where('thread_id', $thread->id)->count())->toBe(1);
});

it('sends a commenter with no Yak user to the guest thread when the PR thread is private', function () {
    yakOwnedPullRequest($this->owner, ['visibility' => 'private']);

    Http::fake(['api.github.com/repos/acme/api/collaborators/stranger/permission' => Http::response(['role_name' => 'write', 'user' => ['id' => 7777]])]);

    postAnswerComment('/yak what does this do?', 7777, 'stranger')->assertOk();

    Queue::assertPushed(HandlePullRequestSummonJob::class);
    expect(FollowUpPendingComment::count())->toBe(0);
});

it('lets a person a private thread is shared with join it', function () {
    [$thread] = yakOwnedPullRequest($this->owner, ['visibility' => 'private']);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->other->id]);

    postAnswerComment('/yak what does this do?', 1002, 'riley')->assertOk();

    Queue::assertNotPushed(HandlePullRequestSummonJob::class);
    expect(FollowUpPendingComment::sole()->author)->toBe('riley');
});

it('lets the owner of a private thread join it', function () {
    yakOwnedPullRequest($this->owner, ['visibility' => 'private']);

    postAnswerComment('/yak add a test', 1001, 'Sam')->assertOk();

    Queue::assertNotPushed(HandlePullRequestSummonJob::class);
    expect(FollowUpPendingComment::count())->toBe(1);
});

it('keeps a comment on a team thread in the thread', function () {
    yakOwnedPullRequest($this->owner);

    postAnswerComment('/yak what does this do?', 1002, 'riley')->assertOk();

    Queue::assertNotPushed(HandlePullRequestSummonJob::class);
    expect(FollowUpPendingComment::count())->toBe(1);
});

it('sends a comment on a private thread repo to the guest thread when the commenter cannot see it', function () {
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $thread = Thread::factory()->private($this->owner)->create();
    YakTask::factory()->awaitingCi()->create(['thread_id' => $thread->id, 'repo' => 'acme-api']);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(9)->create([
        'repo' => 'acme-web', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/web/pull/9',
    ]);
    $payload = [
        'action' => 'created',
        'issue' => ['number' => 9, 'user' => ['login' => 'jordan'], 'pull_request' => ['html_url' => 'https://github.com/acme/web/pull/9']],
        'comment' => ['id' => 42, 'user' => ['login' => 'riley', 'id' => 1002], 'body' => '/yak what does this do?'],
        'repository' => ['full_name' => 'acme/web'],
    ];

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'issue_comment',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();

    Queue::assertPushed(HandlePullRequestSummonJob::class);
    Queue::assertNotPushed(StartRepositoryTurnJob::class);
});

it('routes a thread repo comment from a person who can see the thread to a turn with the request text', function () {
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $thread = Thread::factory()->create(['owner_user_id' => $this->owner->id]);
    YakTask::factory()->awaitingCi()->create(['thread_id' => $thread->id, 'repo' => 'acme-api']);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(9)->create([
        'repo' => 'acme-web', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/web/pull/9',
    ]);
    $payload = [
        'action' => 'created',
        'issue' => ['number' => 9, 'user' => ['login' => 'jordan'], 'pull_request' => ['html_url' => 'https://github.com/acme/web/pull/9']],
        'comment' => ['id' => 42, 'user' => ['login' => 'riley', 'id' => 1002], 'body' => '/yak what does this do?'],
        'repository' => ['full_name' => 'acme/web'],
    ];

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'issue_comment',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();

    Queue::assertPushed(StartRepositoryTurnJob::class, fn ($job): bool => $job->commenterLogin === 'riley'
        && $job->prAuthorLogin === 'jordan'
        && $job->requestText === 'what does this do?');
});

it('does not open a private thread to a reused login whose GitHub id is someone else', function () {
    [$thread] = yakOwnedPullRequest($this->owner, ['visibility' => 'private']);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->other->id]);
    Http::fake(['api.github.com/repos/acme/api/collaborators/riley/permission' => Http::response(['role_name' => 'write', 'user' => ['id' => 9999]])]);

    postAnswerComment('/yak what does this do?', 9999, 'riley')->assertOk();

    Queue::assertPushed(HandlePullRequestSummonJob::class);
    expect(FollowUpPendingComment::count())->toBe(0);
});

it('ignores a review on a private thread repo from someone who may not start Yak', function () {
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $thread = Thread::factory()->private($this->owner)->create();
    YakTask::factory()->awaitingCi()->create(['thread_id' => $thread->id, 'repo' => 'acme-api']);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(9)->create([
        'repo' => 'acme-web', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/web/pull/9',
    ]);
    $this->mock(AllowedPeople::class)->shouldReceive('permits')->andReturn(false);
    $payload = [
        'action' => 'submitted',
        'review' => ['id' => 5, 'state' => 'commented', 'body' => '/yak rename the field', 'user' => ['login' => 'mallory', 'id' => 8888, 'type' => 'User']],
        'pull_request' => ['number' => 9, 'user' => ['login' => 'jordan'], 'html_url' => 'https://github.com/acme/web/pull/9'],
        'repository' => ['full_name' => 'acme/web'],
    ];

    $this->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => 'pull_request_review',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'),
    ])->assertOk();

    Queue::assertNotPushed(HandlePullRequestSummonJob::class);
});
