<?php

use App\Ai\Agents\ReviewFeedbackTriage;
use App\Ai\Agents\YakRequestIntent;
use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Jobs\RunFollowUpJob;
use App\Jobs\TriageReviewJob;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 4242);
    config()->set('yak.followup.github_prefixes', '/yak,@yak-bot[bot],yak:');
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    GitHubInstallationToken::factory()->create(['installation_id' => 4242, 'token' => 't', 'expires_at' => now()->addHour()]);
    ReviewFeedbackTriage::fake(['act']);
});

function followupsReviewRoot(array $attributes = []): YakTask
{
    return YakTask::factory()->success()->create([
        'source' => 'github', 'repo' => 'acme/web', 'branch_name' => 'yak/CSV-1', 'session_id' => 'sess',
        'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9, 'description' => 'Add CSV export', ...$attributes,
    ]);
}

function followupsInline(int $id, string $body, ?int $line = 3): array
{
    return ['id' => $id, 'body' => $body, 'path' => 'a.php', 'line' => $line, 'original_line' => 8, 'diff_hunk' => '@@ -1 +1 @@', 'user' => ['login' => 'alice']];
}

function followupsReviewApi(array $comments = [], int $status = 200): void
{
    Http::fake([
        'api.github.com/repos/acme/web/pulls/9/reviews/500/comments*' => Http::response($status === 200 ? $comments : ['message' => 'Not Found'], $status),
        'api.github.com/repos/acme/web/pulls/comments/*/reactions' => Http::response(['id' => 777], 201),
        'api.github.com/repos/acme/web/pulls/comments/*/reactions/*' => Http::response('', 204),
        'api.github.com/graphql' => Http::response(['data' => []], 200),
    ]);
}

function followupsTriage(YakTask $task, string $state = 'commented', string $body = '', ?string $nodeId = null): void
{
    (new TriageReviewJob($task->id, 500, 9, $state, $body, 'alice', $nodeId))->handle(app(AppService::class));
}

/** The reaction calls in order, without the listing of comments. */
function followupsReactions(): array
{
    return Http::recorded()
        ->map(fn (array $pair): array => [$pair[0], str_replace('https://api.github.com/', '', $pair[0]->url())])
        ->reject(fn (array $pair): bool => str_contains($pair[1], '/reviews/'))
        ->map(fn (array $pair): string => match (true) {
            $pair[1] === 'graphql' => (str_contains($pair[0]['query'], 'removeReaction') ? 'remove ' : 'add ') . $pair[0]['variables']['subjectId'] . ' ' . $pair[0]['variables']['content'],
            $pair[0]->method() === 'DELETE' => 'remove ' . basename(dirname($pair[1], 2)),
            default => 'add ' . basename(dirname($pair[1])) . ' ' . $pair[0]['content'],
        })
        ->values()
        ->all();
}

it('swaps eyes for a thumbs up and starts nothing when the agent says none', function () {
    ReviewFeedbackTriage::fake(['none']);
    followupsReviewApi([followupsInline(1, 'nice'), followupsInline(2, 'lgtm', null)]);
    $task = followupsReviewRoot();

    followupsTriage($task, 'commented', 'Looks good.', 'PRR_node');

    expect(followupsReactions())->toBe([
        'add 1 eyes', 'add 2 eyes', 'add PRR_node EYES',
        'add PRR_node THUMBS_UP', 'remove PRR_node EYES',
        'add 1 +1', 'remove 1', 'add 2 +1', 'remove 2',
    ])
        ->and(YakTask::count())->toBe(1)
        ->and(PendingSteeringMessage::count())->toBe(0);
    Queue::assertNotPushed(RunFollowUpJob::class);
});

it('reacts on the review summary only when it has a body and a node id', function (string $body, ?string $nodeId, array $expected) {
    followupsReviewApi();

    followupsTriage(followupsReviewRoot(), 'commented', $body, $nodeId);

    expect(followupsReactions())->toBe($expected);
})->with([
    'both' => ['Who gets emailed?', 'PRR_node', ['add PRR_node EYES']],
    'no body' => ['', 'PRR_node', []],
    'no node id' => ['text', null, []],
]);

it('acts on requested changes without asking the agent and stores the review', function () {
    ReviewFeedbackTriage::fake(['none']);
    followupsReviewApi([followupsInline(4683388661, 'Please fix this', null)]);
    $task = followupsReviewRoot();

    followupsTriage($task, 'changes_requested', 'Two things.');

    $child = YakTask::where('parent_task_id', $task->id)->sole();
    expect($child->only(['source', 'author_name', 're_request_review_from', 'answer_only']))->toBe(['source' => 'github', 'author_name' => 'alice', 're_request_review_from' => ['alice'], 'answer_only' => false])
        ->and($child->description)->toContain('@alice submitted a review (changes requested)', '> Two things.', '- [c:4683388661] a.php:8 — Please fix this', '@@ -1 +1 @@')
        ->and($child->review_feedback)->toBe([
            'reviewer' => 'alice',
            'state' => 'changes_requested',
            'summary' => 'Two things.',
            'url' => 'https://github.com/acme/web/pull/9#pullrequestreview-500',
            'comments' => [[
                'id' => 4683388661, 'author' => 'alice', 'body' => 'Please fix this', 'file' => 'a.php', 'line' => 8,
                'diff_hunk' => '@@ -1 +1 @@', 'url' => 'https://github.com/acme/web/pull/9#discussion_r4683388661',
            ]],
        ]);
    ReviewFeedbackTriage::assertNeverPrompted();
    Queue::assertPushed(RunFollowUpJob::class);
});

it('lets a /yak review change code only for the thread owner or a clear request for a change', function (string $login, string $intent, bool $isAnswerOnly) {
    ReviewFeedbackTriage::fake(['none']);
    YakRequestIntent::fake([$intent]);
    followupsReviewApi([followupsInline(1, '/yak add a test for this')]);
    $owner = User::factory()->create(['github_login' => $login]);
    $task = followupsReviewRoot(['thread_id' => Thread::factory()->create(['owner_user_id' => $owner->id])->id]);

    followupsTriage($task);

    expect(YakTask::where('parent_task_id', $task->id)->sole()->answer_only)->toBe($isAnswerOnly);
    ReviewFeedbackTriage::assertNeverPrompted();
})->with([
    'someone else with a question' => ['bob', 'question', true],
    'someone else asking for a change' => ['bob', 'change', false],
    'the owner' => ['alice', 'question', false],
]);

it('answers a question in a thread of its own while the code run works', function () {
    ReviewFeedbackTriage::fake(['answer']);
    followupsReviewApi();
    $root = followupsReviewRoot(['status' => TaskStatus::Running]);

    followupsTriage($root, 'commented', 'Who gets emailed?');

    $child = YakTask::where('parent_task_id', $root->id)->sole();
    expect($child->answer_only)->toBeTrue()
        ->and($child->session_id)->toBeNull()
        ->and($child->thread_id)->not->toBe($root->thread_id)
        ->and(Thread::find($child->thread_id)->branch)->toBe('yak/CSV-1')
        ->and(PendingSteeringMessage::count())->toBe(0);
    Queue::assertPushed(RunFollowUpJob::class);
});

it('queues the review behind a code run that is working', function () {
    followupsReviewApi();
    $alice = User::factory()->create(['github_login' => 'alice']);
    $root = followupsReviewRoot();
    YakTask::factory()->running()->create(['parent_task_id' => $root->id, 'repo' => 'acme/web', 'branch_name' => 'yak/CSV-1']);

    followupsTriage($root, 'commented', 'Also handle the empty state.');

    $message = PendingSteeringMessage::query()->sole();
    expect($message->only(['root_task_id', 'source', 'reviewer_login', 'author_name', 'author_user_id']))->toBe(['root_task_id' => $root->id, 'source' => 'github_review', 'reviewer_login' => 'alice', 'author_name' => 'alice', 'author_user_id' => $alice->id])
        ->and($message->text)->toContain('Also handle the empty state.')
        ->and($message->review_feedback['summary'])->toBe('Also handle the empty state.')
        ->and(YakTask::where('parent_task_id', $root->id)->count())->toBe(1);
    Queue::assertNotPushed(RunFollowUpJob::class);
});

it('queues behind a later turn of a finished thread task', function () {
    followupsReviewApi();
    $thread = Thread::factory()->create();
    $root = followupsReviewRoot(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $root->id, 'turn_state' => TurnState::Running]);

    followupsTriage($root, 'commented', 'Also handle the empty state.');

    expect(YakTask::where('parent_task_id', $root->id)->count())->toBe(0)
        ->and(PendingSteeringMessage::query()->sole()->source)->toBe('github_review');
});

it('starts at once when no run holds the branch', function (Closure $arrange) {
    followupsReviewApi();
    $root = followupsReviewRoot();
    $arrange($root);

    followupsTriage($root, 'commented', 'hmm');

    expect(YakTask::where('parent_task_id', $root->id)->where('answer_only', false)->count())->toBe(1)
        ->and(PendingSteeringMessage::count())->toBe(0);
    Queue::assertPushed(RunFollowUpJob::class);
})->with([
    'the head awaits CI' => [fn () => fn (YakTask $root) => $root->update(['status' => TaskStatus::AwaitingCi])],
    'only an answer only run is running' => [fn () => fn (YakTask $root) => YakTask::factory()->running()->create(['parent_task_id' => $root->id, 'answer_only' => true, 'repo' => 'acme/web'])],
    'the agent fails' => [fn () => fn () => ReviewFeedbackTriage::fake(fn () => throw new RuntimeException('down'))],
    'the agent says an unknown word' => [fn () => fn () => ReviewFeedbackTriage::fake(['maybe'])],
]);

it('does nothing for a pull request that is no longer open', function () {
    followupsReviewApi();
    $task = followupsReviewRoot(['pr_merged_at' => now()]);

    followupsTriage($task, 'changes_requested', 'too late');

    expect(YakTask::count())->toBe(1);
    Http::assertNothingSent();
});

it('goes on with the review body when GitHub will not list the comments', function () {
    followupsReviewApi(status: 404);
    $task = followupsReviewRoot();

    followupsTriage($task, 'changes_requested', 'The retry loop is wrong.');

    expect(YakTask::where('parent_task_id', $task->id)->exists())->toBeTrue()
        ->and(followupsReactions())->toBe([]);
});

it('is unique per review', function () {
    $job = new TriageReviewJob(1, 500, 9, 'commented', '', 'alice');

    expect([$job->uniqueId(), $job->uniqueFor()])->toBe(['review:500', 120]);
});

function followupsHeldPullRequest(): void
{
    ThreadRepository::factory()->for(Thread::factory())->create(['repo' => 'acme/web', 'pull_request_number' => 9, 'pull_request_url' => 'https://github.com/acme/web/pull/9']);
}

it('leaves a review on a pull request a thread holds to the address flow', function (string $state) {
    followupsReviewApi([followupsInline(1, 'rename this')]);
    followupsHeldPullRequest();

    followupsTriage(followupsReviewRoot(), $state, 'The retry loop is wrong.', 'PRR_node');

    expect(YakTask::count())->toBe(1);
    ReviewFeedbackTriage::assertNeverPrompted();
    Queue::assertNotPushed(RunFollowUpJob::class);
    Http::assertSentCount(1);
})->with(['changes_requested', 'commented']);

it('still acts on a /yak review of a pull request a thread holds', function (string $body, array $comments) {
    YakRequestIntent::fake(['change']);
    followupsReviewApi($comments);
    followupsHeldPullRequest();
    $task = followupsReviewRoot();

    followupsTriage($task, 'commented', $body);

    expect(YakTask::where('parent_task_id', $task->id)->exists())->toBeTrue();
})->with([
    'in the review body' => ['/yak rename the helper', []],
    'in an inline comment' => ['', [followupsInline(1, '/yak rename this')]],
]);
