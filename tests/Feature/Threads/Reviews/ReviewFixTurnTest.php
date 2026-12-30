<?php

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\PlacedReviewComments;
use App\DataTransferObjects\ReviewFinding;
use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ToolSource;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Jobs\Threads\FinishAddressRoundJob;
use App\Jobs\Threads\FinishFixTurnJob;
use App\Listeners\DispatchAfterTurnWork;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\ReviewItems;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\ReviewAddressRound;
use App\Models\ReviewQuestionCard;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Push\ThreadPush;
use App\Services\ReviewFindings\ReviewFindingRecorder;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Reviews\ReviewAddressFlow;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewAddressRounds;
use App\Services\Threads\Reviews\ReviewFixTurn;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\Reviews\ReviewReplyBody;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Http\Client\Request;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Mcp\Request as McpRequest;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

const FIX_BEFORE = 'a41c9e2000000000000000000000000000000000';
const FIX_AFTER = 'b72d4f1000000000000000000000000000000000';

beforeEach(function (): void {
    Queue::fake();
    $this->fakes = fakeTurnCollaborators();
    $this->fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt', 'steer')->byDefault();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->thread->update(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet', 'branch' => 'yak/export']);
    $this->url = 'https://github.com/acme/app/pull/214';
    $this->finding = addressFinding($this->review, 'must_fix');
    useGitHubAppKey();
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/app/pulls/214' => Http::sequence([Http::response(['state' => 'open', 'head' => ['sha' => FIX_BEFORE]])])->whenEmpty(fn () => Http::response(test()->pullRequestAfter))]);
    $this->pullRequestAfter = ['state' => 'open', 'head' => ['sha' => FIX_BEFORE]];
    app(ReviewLoop::class)->advance($this->url);
    $this->run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $this->row = fn (): ThreadRepository => ThreadRepository::query()->where('pull_request_url', $this->url)->firstOrFail();
    ($this->row)()->update(['review_fix_is_clean' => true]);
    $this->item = ReviewAddressItem::query()->where('task_run_id', $this->run->id)->sole();
});

/**
 * @param  array<string, mixed>  $pullRequest
 */
function fakeGitHubAfterFixTurn(array $pullRequest = [], int $aheadBy = 1, ?string $committedAt = null, string $status = 'ahead'): void
{
    test()->pullRequestAfter = ['number' => 214, 'state' => 'open', 'head' => ['sha' => FIX_AFTER], ...$pullRequest];
    Http::fake([
        'api.github.com/repos/acme/app/compare/*' => Http::response(['status' => $status, 'merge_base_commit' => ['sha' => FIX_BEFORE], 'ahead_by' => $aheadBy, 'files' => [], 'commits' => [['sha' => FIX_AFTER, 'commit' => ['message' => 'Stream the rows', 'author' => ['name' => 'Yak', 'date' => $committedAt ?? now()->addMinute()->toIso8601String()]]]]]),
    ]);
}

function endFixTurn(object $test, TurnState $state = TurnState::Completed, array $attributes = []): void
{
    $test->run->update(['turn_state' => $state, 'finished_at' => now(), ...$attributes]);
    (new FinishFixTurnJob($test->run->id))->handle(app(AppService::class), app(ReviewAddressRounds::class), app(ThreadReviews::class), app(PullRequestFacts::class));
}

it('puts a person\'s message in its own turn, gives the fix turn one note to finish, and goes on after the person\'s turn', function (): void {
    $this->run->update(['turn_state' => TurnState::Running]);

    $first = app(ThreadMessageSender::class)->send($this->thread->refresh(), $this->jane, new ThreadMessageInput('Please rename the export', null, null, null, MessageDelivery::Steer, null));
    app(ThreadMessageSender::class)->send($this->thread->refresh(), $this->jane, new ThreadMessageInput('And the file name', null, null, null, MessageDelivery::Steer, null));

    expect($first->status)->toBe('queued')
        ->and($this->run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and(PendingSteeringMessage::query()->where('text', 'like', 'A person wrote to this thread%')->count())->toBe(1);

    $this->run->update(['turn_state' => TurnState::Completed]);
    $this->thread->update(['lock_holder' => ThreadLockHolder::None]);
    $janesRun = app(QueuedMessageRunner::class)->afterTurn($this->run->refresh());

    expect($janesRun)->not->toBeNull()
        ->and(ReviewLoop::isFixTurn($janesRun))->toBeFalse()
        ->and(ThreadTurnMessage::query()->where('task_run_id', $janesRun->id)->whereNotNull('author_user_id')->exists())->toBeTrue();

    ($this->row)()->update(['review_rounds' => 2, 'review_stopped_for' => 'no_push']);
    app(ReviewLoop::class)->afterTurn($this->thread->refresh(), $janesRun);

    expect(($this->row)())->review_rounds->toBe(2)->review_stopped_for->toBeNull();
    Queue::assertPushed(AdvanceReviewLoopJob::class);
});

it('is nobody\'s turn: a failed fix turn is no failed request of the thread', function (): void {
    $this->run->update(['turn_state' => TurnState::Failed]);

    expect(ThreadRequestStatus::hasLaterRequestFailed(TaskStatus::Success, $this->run->refresh()))->toBeFalse();
});

it('dispatches the finish job when a fix turn ends', function (): void {
    $this->run->update(['turn_state' => TurnState::Completed]);

    app(ReviewLoop::class)->afterTurn($this->thread->refresh(), $this->run->refresh());

    Queue::assertPushed(FinishFixTurnJob::class, fn (FinishFixTurnJob $job): bool => $job->taskRunId === $this->run->id);
});

it('finishes the round itself when the turn pushed and the agent forgot to ask, and reads the pushed commits from GitHub', function (): void {
    fakeGitHubAfterFixTurn();
    $this->item->update(['status' => 'fixed', 'sha' => 'claimed-by-the-agent']);

    endFixTurn($this);

    $round = ReviewAddressRound::query()->sole();
    expect($round)->state->toBe('requested')->sha->toBe(FIX_AFTER)->pushed_shas->toBe([FIX_AFTER])
        ->and(($this->row)()->review_stopped_for)->toBeNull();
    Queue::assertPushed(FinishAddressRoundJob::class);
    Queue::assertPushed(AdvanceReviewLoopJob::class);
});

it('stores no pushed commits when a person spoke in the turn', function (): void {
    fakeGitHubAfterFixTurn();
    $this->item->update(['status' => 'fixed']);
    ThreadTurnMessage::query()->create(['task_run_id' => $this->run->id, 'uuid' => '3f0c1c52-6f0e-4b1c-9a53-0c8f5a1d2102', 'kind' => TurnMessageKind::Steer, 'state' => 'sent', 'text' => 'Do it differently', 'author_user_id' => $this->jane->id]);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->sole()->pushed_shas)->toBeNull();
});

it('stores no pushed commits when GitHub cuts the list short', function (): void {
    fakeGitHubAfterFixTurn(aheadBy: 150);
    $this->item->update(['status' => 'fixed']);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->sole()->pushed_shas)->toBeNull();
});

it('stores no_push when the turn pushed nothing and items are open', function (): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_BEFORE]]);

    endFixTurn($this);

    expect(($this->row)()->review_stopped_for)->toBe('no_push')->and(ReviewAddressRound::query()->count())->toBe(0);
});

it('stores failed when the fix turn failed, and person when a person stopped it', function (): void {
    endFixTurn($this, TurnState::Failed);
    expect(($this->row)()->review_stopped_for)->toBe('failed');

    ($this->row)()->update(['review_stopped_for' => null, 'review_fix_run_id' => $this->run->id]);
    endFixTurn($this, TurnState::Interrupted, ['stopped_by_user_id' => $this->jane->id]);

    expect(($this->row)()->review_stopped_for)->toBe('person')->and(($this->row)()->review_fix_run_id)->toBeNull();
});

it('opens a fix again when its turn ended before the push', function (TurnState $state): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_BEFORE]], status: 'diverged');
    $item = ReviewAddressItem::query()->where('task_run_id', $this->run->id)->firstOrFail();
    $item->update(['status' => 'fixed', 'sha' => str_repeat('f', 40)]);

    endFixTurn($this, $state, ['finished_at' => now()->subMinutes(5)]);

    expect($item->fresh()->status)->toBe('fixing');
})->with([TurnState::Completed, TurnState::Failed, TurnState::Interrupted]);

it('keeps the fixes that a stopped turn pushed', function (TurnState $state): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_AFTER]]);
    $item = ReviewAddressItem::query()->where('task_run_id', $this->run->id)->firstOrFail();
    $item->update(['status' => 'fixed', 'sha' => str_repeat('f', 40)]);

    endFixTurn($this, $state, ['finished_at' => now()->subMinutes(5)]);

    expect($item->fresh()->status)->toBe('fixed');
})->with([TurnState::Failed, TurnState::Interrupted]);

it('gives a merged pull request no reply and no review', function (): void {
    fakeGitHubAfterFixTurn(['state' => 'closed', 'merged' => true]);
    $this->item->update(['status' => 'fixed']);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->count())->toBe(0);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && ! str_contains($request->url(), 'access_tokens'));
    Queue::assertNotPushed(FinishAddressRoundJob::class);
});

it('is no sub-thread\'s result: the recorder leaves a fix turn alone', function (): void {
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['branch' => 'yak/export']);
    YakTask::factory()->create(['thread_id' => $child->id]);
    $run = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $child->tasks()->first()->id, 'turn_state' => TurnState::Failed]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => '3f0c1c52-6f0e-4b1c-9a53-0c8f5a1d2103', 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Fix', 'source' => 'system', 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);
    app(ChildOutcomeRecorder::class)->recordFinished($child, $run);

    expect(StackThreadMessage::query()->count())->toBe(0)->and($child->refresh()->result_summary)->toBeNull();
});

it('stores the earlier finding a review names as raised again, only when it belongs to the same pull request', function (): void {
    $earlier = addressFinding($this->review, 'must_fix', [], githubCommentId: 7001);
    $otherReview = addressReview(215);
    addressFinding($otherReview, 'must_fix', [], githubCommentId: 7002);
    $next = addressReview(214);
    $recorder = app(ReviewFindingRecorder::class);
    $raw = ['file' => 'app/Exports/UsageCsv.php', 'line' => 3, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Still loads every row.'];

    $recorder->recordFast($next, [ReviewFinding::fromArray([...$raw, 'repeats' => 7001]), ReviewFinding::fromArray([...$raw, 'repeats' => 7002]), ReviewFinding::fromArray($raw)], 3, new PlacedReviewComments, []);

    expect($next->findings()->orderBy('id')->pluck('repeats_finding_id')->all())->toBe([$earlier->id, null, null]);
});

it('stores no pushed commits when one is older than the turn, so an approval never covers earlier work', function (): void {
    fakeGitHubAfterFixTurn(committedAt: now()->subHour()->toIso8601String());
    $this->item->update(['status' => 'fixed']);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->sole()->pushed_shas)->toBeNull();
});

it('does not stop when the turn pushed nothing because it asked a person', function (): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_BEFORE]]);
    $this->item->update(['status' => 'asking']);

    endFixTurn($this);

    expect(($this->row)())->review_stopped_for->toBeNull()->review_fix_run_id->toBeNull();
});

it('treats a reply as public by the repository it goes to, also when the thread has no limits', function (): void {
    expect(ReviewReplyBody::isLimited($this->thread, 'acme/app'))->toBeFalse();

    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => 'public']);

    expect(ReviewReplyBody::isLimited($this->thread, 'acme/app'))->toBeTrue()
        ->and(ReviewReplyBody::isLimited($this->thread, 'acme/unknown'))->toBeTrue();
});

it('stores no pushed commits when another turn started since, or the sandbox held other work', function (Closure $change): void {
    fakeGitHubAfterFixTurn();
    $this->item->update(['status' => 'fixed']);
    $change($this);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->sole()->pushed_shas)->toBeNull();
})->with([
    'another turn' => [fn ($test) => TaskRun::factory()->create(['thread_id' => $test->thread->id])],
    'a turn of another thread on the pull request' => [function ($test): void {
        $other = Thread::factory()->create(['repo' => 'acme/app']);
        addressPullRequest($other, 214);
        TaskRun::factory()->create(['thread_id' => $other->id, 'finished_at' => null]);
    }],
    'a turn of another thread that ended meanwhile' => [function ($test): void {
        $other = Thread::factory()->create(['repo' => 'acme/app']);
        addressPullRequest($other, 214);
        TaskRun::factory()->create(['thread_id' => $other->id, 'finished_at' => now()]);
    }],
    'a request on GitHub' => [fn ($test) => TaskRun::factory()->create(['thread_id' => null, 'yak_task_id' => YakTask::factory()->create(['pr_url' => $test->url])->id, 'finished_at' => null])],
    'other work' => [fn ($test) => ($test->row)()->update(['review_fix_is_clean' => false])],
]);

it('knows at the start whether the sandbox holds only what GitHub has', function (string $output, bool $isClean, bool $isOpenedByYak): void {
    ($this->row)()->update(['pull_request_opened_by_yak' => $isOpenedByYak, 'review_fix_run_id' => null, 'review_fix_is_clean' => null]);
    $this->run->update(['turn_state' => TurnState::Completed]);
    $this->thread->refresh()->update(['lock_holder' => ThreadLockHolder::None]);
    $this->mock(SandboxManager::class)->shouldReceive('exec')->once()->andReturn(new FakeProcessResult(output: $output));

    expect(app(ReviewLoop::class)->advance($this->url))->toBe('fix')
        ->and(($this->row)()->review_fix_is_clean)->toBe($isClean);
})->with([
    'clean' => [FIX_BEFORE . "\n", true],
    'uncommitted work' => [FIX_BEFORE . "\n M app/Exports/UsageCsv.php\n", false],
    'an unpushed commit' => [FIX_AFTER . "\n", false],
])->with(['opened by a person' => [false], 'opened by Yak' => [true]]);

/** A card with one answered step, sent while the fix turn of the scenario runs. */
/** @param array<string, mixed> $answer */
function sendAnswerDuringFixTurn(object $test, array $answer = ['choices' => ['Stream it']]): void
{
    $cards = app(ReviewQuestionCards::class);
    $cards->ask($test->thread, null, [['header' => 'Export', 'question' => 'Stream the rows?', 'item' => "finding:{$test->finding->id}", 'pr' => 214, 'options' => [['label' => 'Stream it', 'recommended' => true], ['label' => 'Leave it']]]]);
    $card = $cards->open($test->thread);
    $cards->saveDraft($card, $test->jane, 's1', $answer);
    $cards->send($test->thread, $card, $test->jane, 1);
}

/** Captures the prompt text of the turns started from now on. */
function capturePrompts(object $test): ArrayObject
{
    $prompts = new ArrayObject;
    $test->fakes['commands']->shouldReceive('turn')->andReturnUsing(function (mixed $thread, string $uuid, string $text) use ($prompts): void {
        $prompts[] = $text;
    });

    return $prompts;
}

function endFirstFixTurnWithoutFinishing(object $test): void
{
    $test->run->update(['turn_state' => TurnState::Completed]);
    $test->thread->refresh()->update(['lock_holder' => ThreadLockHolder::None]);
}

it('delivers an answer given while a fix turn runs in the next fix turn, exactly once', function (): void {
    sendAnswerDuringFixTurn($this);

    $card = ReviewQuestionCard::query()->sole();
    expect($card->steps[0]['sentAt'])->not->toBeNull()->and($card->steps[0]['deliveredAt'] ?? null)->toBeNull();
    Queue::assertPushed(AdvanceReviewLoopJob::class);

    endFirstFixTurnWithoutFinishing($this);
    $prompts = capturePrompts($this);
    $second = app(ReviewFixTurn::class)->start(($this->row)(), [], FIX_BEFORE);

    expect($second)->not->toBeNull()
        ->and($prompts[0])->toContain('Answers to your questions about the findings')->toContain('Stream the rows?')->toContain('Stream it (answered by Jane Cooper)')
        ->and(ThreadTurnMessage::query()->where('task_run_id', $second->id)->where('kind', TurnMessageKind::Prompt)->first()->answered_questions['questions'][0]['question'])->toBe('Stream the rows?')
        ->and(ReviewQuestionCard::query()->sole()->steps[0]['deliveredAt'])->not->toBeNull();

    $second->update(['turn_state' => TurnState::Completed]);
    $this->thread->refresh()->update(['lock_holder' => ThreadLockHolder::None]);
    $third = app(ReviewFixTurn::class)->start(($this->row)(), [], FIX_BEFORE);

    expect($third)->not->toBeNull()->and($prompts[1])->not->toContain('Answers to your questions about the findings');
});

it('keeps an answer for the next try when the fix turn could not start', function (): void {
    sendAnswerDuringFixTurn($this);

    // The first turn still holds the thread, so the start is refused.
    expect(app(ReviewFixTurn::class)->start(($this->row)(), [], FIX_BEFORE))->toBeNull()
        ->and(ReviewQuestionCard::query()->sole()->steps[0]['deliveredAt'] ?? null)->toBeNull();
});

it('says fix when an answer waits, also at the round limit', function (): void {
    endFirstFixTurnWithoutFinishing($this);
    ($this->row)()->update(['review_fix_run_id' => null, 'review_rounds' => ReviewLoop::MAX_ROUNDS]);
    ReviewAddressItem::query()->update(['status' => 'skipped']);
    $this->finding->update(['resolution_status' => 'fixed']);

    expect(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->not->toBe('fix');

    sendAnswerDuringFixTurn($this);

    expect(app(ReviewLoop::class)->nextStep(($this->row)()))->toMatchArray(['step' => 'fix']);
});

it('puts a revert and a picked option in the prompt as their own section, with the commit to revert', function (): void {
    $this->item->update(['status' => 'fixed', 'sha' => 'b72d4f1', 'choice' => ['label' => 'Stream it', 'reason' => 'Low memory.', 'options' => [['label' => 'Chunk it', 'description' => 'Fixed pages.']]]]);
    $this->finding->update(['resolution_status' => 'fixed']);
    app(ReviewAddressItems::class)->request($this->thread, $this->jane, $this->url, $this->item->item_key, 'revert');
    endFirstFixTurnWithoutFinishing($this);
    $prompts = capturePrompts($this);
    $second = app(ReviewFixTurn::class)->start(($this->row)(), [], FIX_BEFORE);
    $text = $prompts[0];

    expect($text)->toContain("{$this->item->item_key}")->toContain('Revert your change (commit b72d4f1)');

    $second->update(['turn_state' => TurnState::Completed]);
    $this->thread->refresh()->update(['lock_holder' => ThreadLockHolder::None]);
    ReviewAddressItem::query()->where('task_run_id', $second->id)->update(['status' => 'fixed', 'request' => null]);
    app(ReviewAddressItems::class)->request($this->thread, $this->jane, $this->url, $this->item->item_key, 'option:Chunk it');
    $third = app(ReviewFixTurn::class)->start(($this->row)(), [], FIX_BEFORE);

    expect($prompts[1])->toContain('The person picked "Chunk it" instead');
});

it('sends an answer in a person\'s own words as their message, never into a turn with Yak\'s rights', function (): void {
    $this->run->update(['turn_state' => TurnState::Running]);
    sendAnswerDuringFixTurn($this, ['choices' => [], 'other' => 'Stream it, and tell the team']);

    expect(PendingSteeringMessage::query()->where('text', 'like', '%tell the team%')->sole()->author_user_id)->toBe($this->jane->id)
        ->and(app(ReviewQuestionCards::class)->undelivered($this->thread))->toBeNull();
});

it('gives the answer back to the person when sending fails for any reason', function (): void {
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('database gone'));

    expect(fn () => sendAnswerDuringFixTurn($this, ['choices' => [], 'other' => 'Stream it, and tell the team']))->toThrow(RuntimeException::class);

    $card = ReviewQuestionCard::query()->sole();
    expect($card)->state->toBe('open')->and($card->steps[0]['sentAt'])->toBeNull()
        ->and($card->drafts[(string) $this->jane->id]['s1']['other'])->toBe('Stream it, and tell the team')
        ->and(app(ReviewQuestionCards::class)->undelivered($this->thread))->toBeNull();
});

it('starts no second fix turn on what the first one just fixed, and reviews the push when the round never did', function (): void {
    fakeGitHubAfterFixTurn();
    $this->item->update(['status' => 'fixed']);
    endFixTurn($this);
    $this->thread->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);

    expect(app(ReviewLoop::class)->nextStep(($this->row)()))->toMatchArray(['step' => 'wait', 'reason' => 'finishing'])
        ->and(($this->row)()->pull_request_head_sha)->toBe(FIX_AFTER);

    $this->travel(6)->minutes();

    expect(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->toBe('review');
});

it('does not believe a fix without a push', function (): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_BEFORE]]);
    $this->item->update(['status' => 'fixed']);

    endFixTurn($this, attributes: ['finished_at' => now()->subMinutes(3)]);

    expect(($this->row)()->review_stopped_for)->toBe('no_push');
});

it('never counts the commits as review fixes when a comment rode into the turn', function (): void {
    fakeGitHubAfterFixTurn();
    $this->item->update(['status' => 'fixed']);
    ThreadComment::factory()->create(['thread_id' => $this->thread->id, 'author_user_id' => null, 'body' => 'Also change the billing export.', 'delivered_task_run_id' => $this->run->id]);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->sole()->pushed_shas)->toBeNull();
});

it('keeps the plan of the fix turn as the loop made it when the agent lists the items', function (): void {
    $off = addressFinding($this->review, 'should_fix');
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'completed'])->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$off->id}", 'status' => 'skipped', 'taken_off_by_user_id' => $this->jane->id]);
    $this->run->update(['turn_state' => TurnState::Running]);

    $text = (string) app(ReviewItems::class)->handle(new McpRequest([]), new ToolCaller($this->jane, $this->thread->refresh(), ToolSource::Thread))->content();

    expect($text)->toContain($this->item->item_key)->not->toContain("finding:{$off->id}")
        ->and(ReviewAddressItem::query()->where('task_run_id', $this->run->id)->count())->toBe(1);
});

it('counts a fix a teammate asked for as a review fix, and not one the author of the pull request asked for', function (array $seen, bool $counts): void {
    fakeGitHubAfterFixTurn();
    ($this->row)()->update(['pull_request_author_login' => 'jane-cooper']);
    $this->item->update(['status' => 'fixed', 'source' => 'teammate', 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'item_key' => 'thread:1', 'author_login' => 'priya-shah']);
    app(ReviewAddressItems::class)->rememberAuthors($this->run, array_map(fn (array $authors): array => ['key' => 'thread:1', 'commentAuthors' => $authors], $seen));

    endFixTurn($this);

    expect(ReviewAddressRound::query()->sole()->pushed_shas)->toBe($counts ? [FIX_AFTER] : null);
})->with([
    'a teammate' => [[['priya-shah']], true],
    'the author' => [[['priya-shah', 'Jane-Cooper']], false],
    'the author, whose comment is gone by now' => [[['priya-shah', 'jane-cooper'], ['priya-shah']], false],
    'nobody on record' => [[], false],
]);

it('stores no pushed commits when a person may have steered the turn or a commit is older than it', function (Closure $change, ?string $committedAt = null): void {
    fakeGitHubAfterFixTurn(committedAt: $committedAt);
    $this->item->update(['status' => 'fixed']);
    $change($this);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->sole()->pushed_shas)->toBeNull();
})->with([
    'a thread comment came along' => [fn ($test) => ThreadComment::factory()->create(['thread_id' => $test->thread->id, 'delivered_task_run_id' => $test->run->id])],
    'a note came along' => [fn ($test) => ThreadTurnMessage::query()->create(['task_run_id' => $test->run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => 'sent', 'text' => 'Also rename it', 'pending_steering_message_id' => PendingSteeringMessage::create(['root_task_id' => $test->thread->headTask()->rootTask()->id, 'mode' => 'queue', 'text' => 'Also rename it', 'source' => 'thread', 'uuid' => (string) Str::uuid()])->id])],
    'a prompt that is not Yak\'s own' => [fn ($test) => ThreadTurnMessage::query()->where('task_run_id', $test->run->id)->where('kind', TurnMessageKind::Prompt)->update(['source' => 'slack'])],
    'an older commit' => [fn ($test) => null, '2020-01-01T00:00:00Z'],
]);

it('leaves a press made while the turn starts to the next turn', function (): void {
    endFirstFixTurnWithoutFinishing($this);
    $other = addressFinding($this->review, 'should_fix');
    $this->fakes['commands']->shouldReceive('turn')->andReturnUsing(function () use ($other): void {
        ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => null, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$other->id}", 'request' => 'revert', 'status' => 'queued']);
    });

    expect(app(ReviewFixTurn::class)->start(($this->row)(), [], FIX_BEFORE))->not->toBeNull()
        ->and(ReviewAddressItem::query()->where('item_key', "finding:{$other->id}")->sole()->task_run_id)->toBeNull();
});

it('lifts the stop of the answered pull request only', function (): void {
    addressPullRequest($this->thread, 215, 'acme/web')->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);
    ($this->row)()->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);

    sendAnswerDuringFixTurn($this);

    expect(($this->row)()->review_stopped_for)->toBeNull()
        ->and(ThreadRepository::query()->where('pull_request_number', 215)->sole())->review_stopped_for->toBe('rounds')->review_rounds->toBe(8);
});

it('stores no pushed commits when the branch was rewritten during the turn', function (): void {
    fakeGitHubAfterFixTurn(status: 'diverged');
    $this->item->update(['status' => 'fixed']);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->sole()->pushed_shas)->toBeNull();
});

it('finishes a fix turn that was stopped at once', function (TurnState $state): void {
    $this->run->update(['turn_state' => $state, 'finished_at' => now()]);

    app(DispatchAfterTurnWork::class)->handle(new TurnCompleted($this->run->refresh()));

    Queue::assertPushed(FinishFixTurnJob::class, fn (FinishFixTurnJob $job): bool => $job->taskRunId === $this->run->id);
})->with([TurnState::Interrupted, TurnState::StoppedByGuard]);

it('finishes a fix turn whose thread was closed, so the thread can ask for a review once it is open again', function (): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_BEFORE]]);
    $this->run->update(['turn_state' => TurnState::Running]);
    // The job must not run while the thread still counts as open: the person who closes it would get a notice.
    app(ThreadSandbox::class)->shouldReceive('destroy')->once()->andReturnUsing(function (): void {
        Queue::assertNotPushed(FinishFixTurnJob::class);
    });
    $this->mock(ThreadPush::class)->shouldNotReceive('send');

    app(ThreadCloser::class)->close($this->thread->refresh(), 'manual');

    Queue::assertPushed(FinishFixTurnJob::class, fn (FinishFixTurnJob $job): bool => $job->taskRunId === $this->run->id);
    (new FinishFixTurnJob($this->run->id))->handle(app(AppService::class), app(ReviewAddressRounds::class), app(ThreadReviews::class), app(PullRequestFacts::class));

    app(ReviewLoop::class)->advance($this->url);

    expect(($this->row)()->review_fix_run_id)->toBeNull()
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe(1);
});

it('keeps a pressed revert on the plan when a teammate writes during the turn', function (): void {
    $settled = addressFinding($this->review, 'should_fix', ['resolution_status' => 'fixed']);
    $revert = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$settled->id}", 'request' => 'revert', 'status' => 'queued']);

    app(ReviewAddressItems::class)->syncPlan($this->thread, $this->run, [], [$this->url]);

    expect($revert->refresh()->status)->toBe('queued')->and($this->item->refresh()->status)->toBe('withdrawn');
});

it('does not stop when the turn ended early for a person\'s message', function (): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_BEFORE]]);
    app(ReviewFixTurn::class)->askToFinish($this->thread->refresh(), $this->run);

    endFixTurn($this);

    expect(($this->row)())->review_stopped_for->toBeNull()->review_fix_run_id->toBeNull();
});

it('gives back what a person pressed when the turn ended before it got to it', function (Closure $end): void {
    $settled = addressFinding($this->review, 'should_fix', ['resolution_status' => 'fixed']);
    $revert = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$settled->id}", 'request' => 'revert', 'status' => 'queued']);

    $end($this);

    expect($revert->refresh())->task_run_id->toBeNull()->status->toBe('queued');
})->with([
    'for a message' => [function ($test): void {
        app(ReviewFixTurn::class)->askToFinish($test->thread->refresh(), $test->run);
        endFixTurn($test);
    }],
    'stopped' => [fn ($test) => endFixTurn($test, TurnState::Interrupted)],
]);

it('keeps the other options of a choice a person switched', function (): void {
    $options = fn (string ...$labels): array => array_map(fn (string $label): array => ['label' => $label, 'description' => "About {$label}"], $labels);
    $this->run->update(['turn_state' => TurnState::Running]);
    $this->item->update(['choice' => ['label' => 'Stream', 'reason' => 'Less memory', 'options' => $options('Chunk', 'Queue')]]);

    $item = app(ReviewAddressItems::class)->mark($this->thread, $this->item->item_key, 'fixed', FIX_AFTER, null, false, ['label' => 'Chunk']);

    expect($item->choice['label'])->toBe('Chunk')->and(array_column($item->choice['options'], 'label'))->toBe(['Stream', 'Queue']);
});

it('never approves a push of a turn that ended early on a fix the author asked for, and gives the press back', function (): void {
    fakeGitHubAfterFixTurn();
    ($this->row)()->update(['pull_request_author_login' => 'priya', 'pull_request_opened_by_yak' => false, 'review_fix_is_clean' => true]);
    $pressed = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => 'thread:77', 'source' => 'teammate', 'comment_authors' => ['Priya'], 'request' => 'fix', 'status' => 'fixing']);
    app(ReviewFixTurn::class)->askToFinish($this->thread->refresh(), $this->run);

    endFixTurn($this);

    expect(ReviewAddressRound::query()->where('task_run_id', $this->run->id)->sole()->pushed_shas)->toBeNull()
        ->and($pressed->refresh())->task_run_id->toBeNull()->status->toBe('queued');
});

it('waits for Continue when the fix turn hit the usage limit', function (): void {
    $this->thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit]);

    endFixTurn($this, TurnState::Failed);

    expect(($this->row)()->review_stopped_for)->toBe('usage_limit');
});

it('gives a press that a finished turn left back once, and then lets a person press again', function (string $request, ?string $status): void {
    fakeGitHubAfterFixTurn();
    $this->item->update(['status' => 'fixed']);
    $press = ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => 'finding:999', 'request' => $request, 'status' => 'queued']);

    endFixTurn($this);
    expect($press->refresh())->task_run_id->toBeNull()->status->toBe('queued');

    $press->update(['task_run_id' => $this->run->id]);
    ($this->row)()->update(['review_fix_run_id' => $this->run->id]);
    endFixTurn($this);
    expect($press->fresh()?->status)->toBe($status);
})->with(['a fix' => ['fix', 'held'], 'a revert' => ['revert', null]]);

it('waits for GitHub to show the push of a fix turn before it decides', function (): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_BEFORE]]);
    ($this->row)()->update(['review_fix_is_clean' => true]);
    $this->item->update(['status' => 'fixed', 'sha' => substr(FIX_AFTER, 0, 9)]);

    endFixTurn($this);
    expect(($this->row)())->review_stopped_for->toBeNull()->review_fix_run_id->toBe($this->run->id);

    $this->pullRequestAfter['head']['sha'] = FIX_AFTER;
    endFixTurn($this);
    expect(($this->row)())->review_stopped_for->toBeNull()->review_fix_run_id->toBeNull()
        ->and(ReviewAddressRound::query()->sole()->pushed_shas)->toBe([FIX_AFTER]);
});

it('goes on when a turn pushed nothing because its fixes are in the head already', function (): void {
    fakeGitHubAfterFixTurn(['head' => ['sha' => FIX_BEFORE]]);
    $left = addressFinding($this->review, 'should_fix');
    $waiting = $this->item->replicate()->fill(['item_key' => "finding:{$left->id}", 'status' => 'queued']);
    $waiting->save();
    $this->item->update(['status' => 'fixed', 'sha' => 'f843641dc']);

    endFixTurn($this, attributes: ['finished_at' => now()->subMinutes(5)]);

    expect(($this->row)()->review_stopped_for)->toBeNull()
        ->and($this->item->refresh()->status)->toBe('fixed')
        ->and(ReviewAddressRound::query()->sole())->state->toBe('done')->pushed_shas->toBe([]);

    $this->finding->update(['resolution_status' => 'fixed']);
    expect(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->not->toBe('stop')
        ->and(array_column(app(ReviewLoop::class)->itemsToFix(($this->row)()), 'key'))->toBe(["finding:{$left->id}"]);
});

it('stores the commit GitHub shows when the agent named another one', function (): void {
    fakeGitHubAfterFixTurn();
    $this->item->update(['status' => 'fixed']);
    ReviewAddressRound::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'pr_url' => $this->url, 'sha' => 'd50ae95b3']);

    endFixTurn($this, attributes: ['finished_at' => now()->subMinutes(5)]);

    expect(ReviewAddressRound::query()->sole()->sha)->toBe(FIX_AFTER);
});

it('gives Yak its rounds again for an answer in a person\'s own words too', function (): void {
    $this->run->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
    $this->thread->update(['lock_holder' => ThreadLockHolder::None]);
    ($this->row)()->update(['review_rounds' => 8, 'review_stopped_for' => 'rounds', 'review_fix_run_id' => null]);

    sendAnswerDuringFixTurn($this, ['choices' => [], 'other' => 'Call it usage.csv']);

    expect(($this->row)())->review_rounds->toBeNull()->review_stopped_for->toBeNull();
});
