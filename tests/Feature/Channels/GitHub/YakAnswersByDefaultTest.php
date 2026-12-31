<?php

use App\Ai\Agents\YakRequestIntent;
use App\Channels\GitHub\AppService;
use App\Channels\GitHub\PullRequestSummonReplier;
use App\Jobs\FlushFollowUpBatchJob;
use App\Jobs\HandlePullRequestSummonJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Jobs\TriageReviewJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\FollowUpPendingComment;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/CommentWebhookHelpers.php';

const ANSWER_PR_URL = 'https://github.com/acme/api/pull/9';

beforeEach(function (): void {
    useCommentWebhooks();
    config()->set('yak.followup.github_review_triage_enabled', true);
    Queue::fake()->except(ProcessWebhookJob::class);
    Repository::factory()->create(['slug' => 'acme-api', 'github_full_name' => 'acme/api']);

    $this->owner = User::factory()->create(['github_id' => 1001, 'github_login' => 'Sam']);
    $this->other = User::factory()->create(['github_id' => 1002, 'github_login' => 'riley']);
});

/** The pull request 9 that jordan opened, or `$pullRequest` of it. */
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
        'api.github.com/repos/acme/api/issues/*' => Http::response(['id' => 1], 201),
    ]);
}

function summonAs(string $login, string $text = '/yak rename the field'): void
{
    (new HandlePullRequestSummonJob('acme/api', 9, $login, issueCommentId: 42, issueCommentBody: $text))
        ->handle(app(AppService::class), app(FollowUpTaskFactory::class), app(PullRequestSummonReplier::class));
}

/**
 * A pull request that Yak opened in a thread of the owner.
 *
 * @return array{Thread, YakTask}
 */
function yakOwnedPullRequest(User $owner, bool $isPrivate = false): array
{
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, ...($isPrivate ? ['visibility' => 'private'] : [])]);
    $root = YakTask::factory()->awaitingCi()->create(['thread_id' => $thread->id, 'repo' => 'acme-api', 'branch_name' => 'yak/x', 'session_id' => 'sess', 'pr_url' => ANSWER_PR_URL, 'pr_number' => 9]);

    return [$thread, $root];
}

it('changes a pull request of a person for its author, and for others only on a clear request', function (string $login, string|Closure $verdict, bool $isAnswerOnly, bool $isAsked) {
    YakRequestIntent::fake($verdict instanceof Closure ? $verdict : [$verdict]);
    fakeAnswerGitHub();

    summonAs($login, '/yak why is this a queue?');

    $task = YakTask::sole();
    expect($task->answer_only)->toBe($isAnswerOnly)
        ->and($task->targets_external_pr)->toBeTrue()
        ->and(str_contains($task->description, 'Add new commits only'))->toBe(! $isAnswerOnly);
    Queue::assertPushed(RunFollowUpJob::class, 1);
    $isAsked
        ? YakRequestIntent::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->prompt, 'why is this a queue?'))
        : YakRequestIntent::assertNeverPrompted();
})->with([
    'the author' => ['Jordan', 'answer', false, false],
    'another person asks' => ['riley', 'answer', true, true],
    'another person wants a change' => ['riley', 'change', false, true],
    'no clear verdict' => ['riley', 'maybe', true, true],
    'the classifier fails' => ['riley', fn (): Closure => fn () => throw new RuntimeException('provider down'), true, true],
]);

it('does not count the owner of a guest thread, and does not queue an answer behind a run', function () {
    YakRequestIntent::fake(['answer']);
    fakeAnswerGitHub();
    $thread = Thread::factory()->create(['owner_user_id' => $this->owner->id]);
    $root = YakTask::factory()->running()->create([
        'thread_id' => $thread->id, 'repo' => 'acme-api', 'branch_name' => 'feature/export', 'pr_url' => ANSWER_PR_URL,
        'pr_number' => 9, 'targets_external_pr' => true, 'author_user_id' => $this->owner->id,
    ]);

    summonAs('sam', '/yak what does this do?');

    expect(YakTask::where('parent_task_id', $root->id)->sole()->answer_only)->toBeTrue()
        ->and(PendingSteeringMessage::count())->toBe(0);
});

it('reuses one guest thread for comments of different people', function () {
    YakRequestIntent::fake(['answer']);
    fakeAnswerGitHub();

    summonAs('riley', '/yak what does this do?');
    YakTask::query()->update(['status' => 'success']);
    summonAs('casey', '/yak and this?');
    summonAs('Jordan', '/yak add a test');

    expect(YakTask::whereNull('parent_task_id')->count())->toBe(1)
        ->and(YakTask::whereNotNull('parent_task_id')->orderBy('id')->get()->pluck('answer_only')->all())->toBe([true, false]);
});

it('works on a guest thread, never on the private thread of the task that owns the pull request', function () {
    YakRequestIntent::fake(['change']);
    fakeAnswerGitHub(['user' => ['login' => 'yak-bot[bot]', 'type' => 'Bot']]);
    [, $privateRoot] = yakOwnedPullRequest($this->owner, isPrivate: true);

    summonAs('riley');

    $guest = YakTask::where('targets_external_pr', true)->sole();
    expect($guest->parent_task_id)->toBeNull()
        ->and($guest->description)->toContain('opened by Yak')
        ->and(YakTask::where('parent_task_id', $privateRoot->id)->exists())->toBeFalse();
});

dataset('who asks for what', [
    'the thread owner' => ['sam', 'answer', false, false],
    'another person asks' => ['riley', 'answer', true, true],
    'another person wants a change' => ['riley', 'change', false, true],
]);

it('changes a pull request of Yak in a batch of comments for the thread owner, and for others only on a clear request', function (string $author, string $verdict, bool $isAnswerOnly, bool $isAsked) {
    YakRequestIntent::fake([$verdict]);
    [, $root] = yakOwnedPullRequest($this->owner);
    FollowUpPendingComment::create(['yak_task_id' => $root->id, 'pr_url' => ANSWER_PR_URL, 'body' => 'rename the column', 'author' => $author]);

    (new FlushFollowUpBatchJob(ANSWER_PR_URL))->handle(app(FollowUpTaskFactory::class), app(AppService::class));

    expect(YakTask::where('parent_task_id', $root->id)->sole()->answer_only)->toBe($isAnswerOnly);
    $isAsked ? YakRequestIntent::assertPrompted(fn (): bool => true) : YakRequestIntent::assertNeverPrompted();
})->with('who asks for what');

it('changes a pull request of Yak on a /yak review for the thread owner, and for others only on a clear request', function (string $reviewer, string $verdict, bool $isAnswerOnly, bool $isAsked, string $state = 'commented') {
    YakRequestIntent::fake([$verdict]);
    [, $root] = yakOwnedPullRequest($this->owner);
    Http::fake(['api.github.com/repos/acme/api/pulls/9/*' => Http::response([])]);

    (new TriageReviewJob($root->id, 500, 9, $state, '/yak rename the field', $reviewer))->handle(app(AppService::class));

    expect(YakTask::where('parent_task_id', $root->id)->sole()->answer_only)->toBe($isAnswerOnly);
    $isAsked ? YakRequestIntent::assertPrompted(fn (): bool => true) : YakRequestIntent::assertNeverPrompted();
})->with('who asks for what')->with([
    'anyone who requests changes' => ['riley', 'answer', false, false, 'changes_requested'],
]);

it('starts a turn on a thread for the owner and the author, and for others only on a clear request', function (string $login, string $verdict, bool $startsTurn, bool $isAsked, bool $isGuestThread = false) {
    YakRequestIntent::fake([$verdict]);
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    [$thread, $root] = yakOwnedPullRequest($this->owner);
    $root->update(['targets_external_pr' => $isGuestThread]);
    $row = ThreadRepository::factory()->for($thread)->changes()->withPullRequest(12)->create(['repo' => 'acme-web', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/web/pull/12']);
    $turns = Mockery::mock(ThreadTurns::class);
    $turns->shouldReceive('start')->times($startsTurn ? 1 : 0);

    (new StartRepositoryTurnJob($row->id, 'Repository: acme/web. Rename the field.', 5, $login, 'jordan', 'rename the field'))->handle($turns, app(HeldEvents::class));

    $isAsked ? YakRequestIntent::assertPrompted(fn (): bool => true) : YakRequestIntent::assertNeverPrompted();
    $answer = YakTask::where('answer_only', true)->first();
    if ($startsTurn) {
        expect($answer)->toBeNull();

        return;
    }
    expect($answer->only(['repo', 'pr_url', 'pr_number', 'branch_name', 'targets_external_pr', 'session_id']))
        ->toBe(['repo' => 'acme-web', 'pr_url' => 'https://github.com/acme/web/pull/12', 'pr_number' => 12, 'branch_name' => 'yak/x', 'targets_external_pr' => true, 'session_id' => null]);
    Queue::assertPushed(RunFollowUpJob::class, fn (RunFollowUpJob $job): bool => $job->task->is($answer));
})->with([
    'the thread owner' => ['sam', 'answer', true, false],
    'the pull request author' => ['Jordan', 'answer', true, false],
    'another person asks' => ['riley', 'answer', false, true],
    'another person wants a change' => ['riley', 'change', true, true],
    'the owner of a guest thread asks' => ['sam', 'answer', false, true, true],
]);

it('keeps people who cannot see a private thread out of it', function (string $login, int $id, bool $isPrivate, bool $isShared, bool $joins) {
    [$thread] = yakOwnedPullRequest($this->owner, $isPrivate);
    if ($isShared) {
        ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->other->id]);
    }
    Http::fake([
        'api.github.com/repos/acme/api/collaborators/*/permission' => Http::response(['role_name' => 'write', 'user' => ['id' => $id]]),
        'api.github.com/repos/acme/api/issues/comments/42/reactions' => Http::response(['id' => 1], 201),
    ]);

    postCommentDelivery('issue_comment', pullRequestCommentEvent('/yak what does this do?', commentAuthor($login, $id), 'acme/api'))->assertOk();

    Queue::assertPushed(HandlePullRequestSummonJob::class, $joins ? 0 : 1);
    expect(FollowUpPendingComment::pluck('author')->all())->toBe($joins ? [$login] : [])
        ->and(YakTask::where('thread_id', $thread->id)->count())->toBe(1);
})->with([
    'a team thread' => ['riley', 1002, false, false, true],
    'the owner' => ['Sam', 1001, true, false, true],
    'a person it is shared with' => ['riley', 1002, true, true, true],
    'another person' => ['riley', 1002, true, false, false],
    'a writer without a Yak user' => ['stranger', 7777, true, false, false],
    'a reused login of a person it is shared with' => ['riley', 9999, true, true, false],
]);

it('keeps reviews of a person who cannot see a private thread out of it', function (string $event, Closure $payload, int $summons) {
    yakOwnedPullRequest($this->owner, isPrivate: true);
    config()->set('yak.followup.github_review_triage_enabled', $event === 'pull_request_review');

    postCommentDelivery($event, $payload(commentAuthor('riley', 1002)))->assertOk();

    Queue::assertPushed(HandlePullRequestSummonJob::class, $summons);
    Queue::assertNotPushed(TriageReviewJob::class);
    Queue::assertNotPushed(FlushFollowUpBatchJob::class);
    $this->assertDatabaseCount('follow_up_pending_comments', 0);
})->with([
    'a review goes to a guest thread' => ['pull_request_review', fn (array $user): array => submittedReviewEvent('/yak why?', $user, 'acme/api'), 1],
    'a line comment is dropped' => ['pull_request_review_comment', fn (array $user): array => lineCommentEvent('/yak why?', user: $user, repo: 'acme/api'), 0],
]);

it('sends a comment on a further repository of a thread to a turn or to a guest thread', function (bool $isPrivate) {
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $thread = $isPrivate ? Thread::factory()->private($this->owner)->create() : Thread::factory()->create(['owner_user_id' => $this->owner->id]);
    YakTask::factory()->awaitingCi()->create(['thread_id' => $thread->id, 'repo' => 'acme-api']);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(9)->create(['repo' => 'acme-web', 'branch' => 'yak/x', 'pull_request_url' => 'https://github.com/acme/web/pull/9']);
    Http::fake(['api.github.com/repos/acme/web/issues/comments/42/reactions' => Http::response(['id' => 1], 201)]);

    postCommentDelivery('issue_comment', pullRequestCommentEvent('/yak what does this do?', commentAuthor('riley', 1002), prAuthor: 'jordan'))->assertOk();

    Queue::assertPushed(HandlePullRequestSummonJob::class, $isPrivate ? 1 : 0);
    Queue::assertPushed(StartRepositoryTurnJob::class, $isPrivate ? 0 : 1);
    Queue::assertPushed($isPrivate ? HandlePullRequestSummonJob::class : StartRepositoryTurnJob::class, fn (object $job): bool => $isPrivate
        ? $job->summonerLogin === 'riley'
        : [$job->commenterLogin, $job->prAuthorLogin, $job->requestText] === ['riley', 'jordan', 'what does this do?']);
})->with(['a team thread' => false, 'a private thread' => true]);
