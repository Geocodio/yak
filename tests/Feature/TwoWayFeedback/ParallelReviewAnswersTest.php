<?php

use App\Ai\Agents\ReviewFeedbackTriage;
use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\Middleware\PreventBranchOverlap;
use App\Jobs\ProcessCIResultJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\TriageReviewJob;
use App\Models\GitHubInstallationToken;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\ReviewFeedbackTriageDecision;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 4242);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    GitHubInstallationToken::create(['installation_id' => 4242, 'token' => 't', 'expires_at' => now()->addHour()]);
});

function reviewedRoot(array $overrides = []): YakTask
{
    return YakTask::factory()->success()->create(array_merge([
        'source' => 'github',
        'repo' => 'acme/web',
        'branch_name' => 'yak/CSV-1',
        'session_id' => 'sess',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9,
        'description' => 'Add CSV export',
    ], $overrides));
}

function triageBodyReview(YakTask $task, string $body = 'Who gets emailed?', ?string $nodeId = 'PRR_node'): void
{
    (new TriageReviewJob($task->id, 500, 9, 'commented', $body, 'alice', $nodeId))->handle(app(AppService::class));
}

function fakeGraphql(): void
{
    Http::fake([
        'api.github.com/graphql' => Http::response(['data' => ['addReaction' => ['reaction' => ['id' => 'R']]]], 200),
        'api.github.com/repos/acme/web/pulls/9/reviews/500/comments*' => Http::response([], 200),
        'api.github.com/*' => Http::response([], 200),
    ]);
}

function graphqlMutations(): array
{
    return Http::recorded()
        ->filter(fn (array $pair): bool => $pair[0]->url() === 'https://api.github.com/graphql')
        ->map(fn (array $pair): array => [
            str_contains($pair[0]['query'], 'removeReaction') ? 'remove' : 'add',
            $pair[0]['variables']['subjectId'],
            $pair[0]['variables']['content'],
        ])
        ->values()
        ->all();
}

it('reacts with eyes on the review body through GraphQL', function () {
    Queue::fake();
    ReviewFeedbackTriage::fake(['act']);
    fakeGraphql();

    triageBodyReview(reviewedRoot());

    expect(graphqlMutations())->toBe([['add', 'PRR_node', 'EYES']]);
});

it('swaps eyes for a thumbs up on the review body when triage says none', function () {
    Queue::fake();
    ReviewFeedbackTriage::fake(['none']);
    fakeGraphql();

    triageBodyReview(reviewedRoot(), 'looks fine');

    expect(graphqlMutations())->toBe([['add', 'PRR_node', 'EYES'], ['add', 'PRR_node', 'THUMBS_UP'], ['remove', 'PRR_node', 'EYES']]);
});

it('does not react to a review without a body or without a node id', function () {
    Queue::fake();
    ReviewFeedbackTriage::fake(['act']);
    fakeGraphql();

    triageBodyReview(reviewedRoot(), '', 'PRR_node');
    triageBodyReview(reviewedRoot(), 'text', null);

    expect(graphqlMutations())->toBe([]);
});

it('does not throw when the GraphQL reaction fails', function () {
    Queue::fake();
    Http::fake(['api.github.com/graphql' => Http::response('boom', 502), 'api.github.com/*' => Http::response([], 200)]);

    expect(app(AppService::class)->addNodeReaction(4242, 'PRR_node', 'EYES'))->toBeFalse();
});

it('starts an answer-only follow-up in its own thread while another run is running', function () {
    Queue::fake();
    ReviewFeedbackTriage::fake(['answer']);
    fakeGraphql();
    $root = reviewedRoot(['status' => TaskStatus::Running]);

    triageBodyReview($root);

    $child = YakTask::where('parent_task_id', $root->id)->firstOrFail();
    expect($child->answer_only)->toBeTrue()
        ->and($child->session_id)->toBeNull()
        ->and($child->thread_id)->not->toBe($root->thread_id)
        ->and(Thread::find($child->thread_id)->branch)->toBe('yak/CSV-1')
        ->and(PendingSteeringMessage::count())->toBe(0);
    Queue::assertPushed(RunFollowUpJob::class);
});

it('starts a follow-up right away when the head already pushed and awaits CI', function () {
    Queue::fake();
    ReviewFeedbackTriage::fake(['act']);
    fakeGraphql();
    $root = reviewedRoot(['status' => TaskStatus::AwaitingCi]);

    triageBodyReview($root);

    expect(YakTask::where('parent_task_id', $root->id)->value('answer_only'))->toBeFalse()
        ->and(PendingSteeringMessage::count())->toBe(0);
    Queue::assertPushed(RunFollowUpJob::class);
});

it('still queues an act review while the head is running', function () {
    Queue::fake();
    ReviewFeedbackTriage::fake(['act']);
    fakeGraphql();
    $root = reviewedRoot(['status' => TaskStatus::Running]);

    triageBodyReview($root);

    expect(PendingSteeringMessage::count())->toBe(1)
        ->and(YakTask::where('parent_task_id', $root->id)->exists())->toBeFalse();
});

it('does not count a running answer-only run as busy', function () {
    Queue::fake();
    ReviewFeedbackTriage::fake(['act']);
    fakeGraphql();
    $root = reviewedRoot();
    YakTask::factory()->running()->create(['parent_task_id' => $root->id, 'answer_only' => true, 'repo' => 'acme/web']);

    triageBodyReview($root);

    expect(PendingSteeringMessage::count())->toBe(0)
        ->and(YakTask::where('parent_task_id', $root->id)->count())->toBe(2);
});

it('falls back to act for an unknown triage word and keeps changes_requested as act', function () {
    ReviewFeedbackTriage::fake(['maybe']);
    expect(app(ReviewFeedbackTriageDecision::class)->decide('t', 'f'))->toBe('act');

    ReviewFeedbackTriage::fake(['answer']);
    expect(app(ReviewFeedbackTriageDecision::class)->decide('t', 'f'))->toBe('answer');
});

it('chooses the newest non-answer-only member as the head for a later follow-up', function () {
    Queue::fake();
    $root = reviewedRoot(['branch_name' => 'yak/head', 'session_id' => 'head-session']);
    $answer = YakTask::factory()->success()->create(['parent_task_id' => $root->id, 'answer_only' => true, 'repo' => 'acme/web', 'branch_name' => 'yak/head', 'pr_url' => $root->pr_url, 'pr_number' => 9]);

    $child = app(FollowUpTaskFactory::class)->create($answer, 'more', 'github');

    expect($child->parent_task_id)->toBe($root->id)
        ->and($child->session_id)->toBe('head-session')
        ->and($child->answer_only)->toBeFalse();
});

it('does not queue an answer-only run behind the code run on the branch', function () {
    $code = YakTask::factory()->create(['repo' => 'acme/web', 'branch_name' => 'yak/CSV-1']);
    $answer = YakTask::factory()->create(['repo' => 'acme/web', 'branch_name' => 'yak/CSV-1', 'answer_only' => true]);

    expect((new PreventBranchOverlap($code))->key)->toBe('acme/web:yak/CSV-1')
        ->and((new PreventBranchOverlap($answer))->key)->toBe('acme/web:task-' . $answer->id);
});

it('hands an older run its CI result to a newer run without retrying or opening a PR', function () {
    Queue::fake();
    $older = reviewedRoot(['status' => TaskStatus::AwaitingCi]);
    YakTask::factory()->running()->create(['parent_task_id' => $older->id, 'repo' => 'acme/web', 'branch_name' => 'yak/CSV-1']);

    (new ProcessCIResultJob($older, passed: false, output: 'boom'))->handle();

    expect($older->fresh()->status)->toBe(TaskStatus::Success)
        ->and(PendingSteeringMessage::where('root_task_id', $older->id)->where('source', 'ci')->value('text'))->toContain('boom');
    Queue::assertNotPushed(RetryYakJob::class);
});

it('queues nothing when a passing CI result is handed to a newer run', function () {
    Queue::fake();
    $older = reviewedRoot(['status' => TaskStatus::AwaitingCi]);
    YakTask::factory()->running()->create(['parent_task_id' => $older->id, 'repo' => 'acme/web', 'branch_name' => 'yak/CSV-1']);

    (new ProcessCIResultJob($older, passed: true))->handle();

    expect($older->fresh()->status)->toBe(TaskStatus::Success)
        ->and(PendingSteeringMessage::where('root_task_id', $older->id)->exists())->toBeFalse();
});

it('keeps the CI result when the newer run already finished', function () {
    Queue::fake();
    $older = reviewedRoot(['status' => TaskStatus::AwaitingCi, 'attempts' => 0]);
    YakTask::factory()->success()->create(['parent_task_id' => $older->id, 'repo' => 'acme/web', 'branch_name' => 'yak/CSV-1']);

    (new ProcessCIResultJob($older, passed: false, output: 'boom'))->handle();

    expect($older->fresh()->status)->toBe(TaskStatus::Retrying);
    Queue::assertPushed(RetryYakJob::class);
});

it('processes the CI result normally when only an answer-only run follows', function () {
    Queue::fake();
    $older = reviewedRoot(['status' => TaskStatus::AwaitingCi, 'attempts' => 0]);
    YakTask::factory()->running()->create(['parent_task_id' => $older->id, 'repo' => 'acme/web', 'answer_only' => true]);

    (new ProcessCIResultJob($older, passed: false, output: 'boom'))->handle();

    expect($older->fresh()->status)->toBe(TaskStatus::Retrying);
    Queue::assertPushed(RetryYakJob::class);
});

it('holds queued messages while a code run is active and flushes once it is not', function () {
    $root = reviewedRoot(['status' => TaskStatus::Running]);
    PendingSteeringMessage::queueFor($root, 'also do this', 'github_review');
    $factory = $this->mock(FollowUpTaskFactory::class);
    $factory->shouldReceive('create')->once()->andReturnUsing(fn () => YakTask::factory()->create(['parent_task_id' => $root->id]));

    (new FlushSteeringMessagesJob($root->id))->handle($factory);
    expect(PendingSteeringMessage::count())->toBe(1);

    $root->update(['status' => TaskStatus::AwaitingCi]);
    (new FlushSteeringMessagesJob($root->id))->handle($factory);
    expect(PendingSteeringMessage::count())->toBe(0);
});

it('does not hold queued messages for a running answer-only run, and an answer-only turn never takes them', function () {
    $root = reviewedRoot();
    $answer = YakTask::factory()->running()->create(['parent_task_id' => $root->id, 'repo' => 'acme/web', 'answer_only' => true]);
    PendingSteeringMessage::queueFor($root, 'also do this', 'github_review');

    expect(PendingSteeringMessage::takeableFor($answer))->toBeEmpty()
        ->and(PendingSteeringMessage::takeableFor($root))->toHaveCount(1);

    $factory = $this->mock(FollowUpTaskFactory::class);
    $factory->shouldReceive('create')->once()->andReturnUsing(fn () => YakTask::factory()->create(['parent_task_id' => $root->id]));
    (new FlushSteeringMessagesJob($root->id))->handle($factory);

    expect(PendingSteeringMessage::count())->toBe(0);
});
