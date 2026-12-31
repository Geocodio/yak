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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Mcp\Request as McpRequest;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';
require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

const FIX_TURN_BEFORE = 'a41c9e2000000000000000000000000000000000';
const FIX_TURN_AFTER = 'b72d4f1000000000000000000000000000000000';

beforeEach(function (): void {
    Queue::fake();
    $this->fakes = fakeTurnCollaborators();
    $this->fakes['commands']->shouldReceive('startRunner', 'turn', 'interrupt', 'steer')->byDefault();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->thread->update(['claude_account_id' => ClaudeAccount::factory()->create()->id, 'model' => 'sonnet', 'branch' => 'yak/export']);
    $this->url = 'https://github.com/acme/app/pull/214';
    $this->finding = addressFinding($this->review, 'must_fix');
    useGitHubAppKey();
    $this->pullRequestAfter = ['state' => 'open', 'head' => ['sha' => FIX_TURN_BEFORE]];
    Http::fake([
        ...gitHubTokenFake(),
        'api.github.com/repos/acme/app/pulls/214' => Http::sequence([Http::response(['state' => 'open', 'head' => ['sha' => FIX_TURN_BEFORE]])])->whenEmpty(fn () => Http::response(test()->pullRequestAfter)),
        'api.github.com/repos/acme/app/compare/*' => fn () => Http::response(test()->comparison),
    ]);
    app(ReviewLoop::class)->advance($this->url);
    $this->run = TaskRun::query()->where('thread_id', $this->thread->id)->sole();
    $this->row = fn (): ThreadRepository => ThreadRepository::query()->where('pull_request_url', $this->url)->firstOrFail();
    ($this->row)()->update(['review_fix_is_clean' => true]);
    $this->item = ReviewAddressItem::query()->where('task_run_id', $this->run->id)->sole();
});

/**
 * What GitHub answers once the fix turn ran.
 *
 * @param  array<string, mixed>  $pullRequest
 */
function fixTurnGitHub(array $pullRequest = [], int $aheadBy = 1, ?string $committedAt = null, string $status = 'ahead'): void
{
    test()->pullRequestAfter = ['number' => 214, 'state' => 'open', 'head' => ['sha' => FIX_TURN_AFTER], ...$pullRequest];
    test()->comparison = ['status' => $status, 'merge_base_commit' => ['sha' => FIX_TURN_BEFORE], 'ahead_by' => $aheadBy, 'files' => [], 'commits' => [['sha' => FIX_TURN_AFTER, 'commit' => ['message' => 'Stream the rows', 'author' => ['name' => 'Yak', 'date' => $committedAt ?? now()->addMinute()->toIso8601String()]]]]];
}

/** @param array<string, mixed> $attributes */
function finishFixTurn(object $test, TurnState $state = TurnState::Completed, array $attributes = []): void
{
    TaskRun::query()->findOrFail($test->run->id)->update(['turn_state' => $state, 'finished_at' => now(), ...$attributes]);
    (new FinishFixTurnJob($test->run->id))->handle(app(AppService::class), app(ReviewAddressRounds::class), app(ThreadReviews::class), app(PullRequestFacts::class));
}

/** Runs one variant and takes back all it wrote, so the next starts from the scenario. */
function inFixTurnVariant(Closure $variant): void
{
    DB::beginTransaction();
    $variant();
    DB::rollBack();
    Cache::flush();
    test()->run->refresh();
    test()->item->refresh();
}

/** @return list<string>|null */
function pushedByFixTurn(): ?array
{
    return ReviewAddressRound::query()->sole()->pushed_shas;
}

function releaseFixTurnThread(object $test): void
{
    TaskRun::query()->findOrFail($test->run->id)->update(['turn_state' => TurnState::Completed]);
    $test->thread->refresh()->update(['lock_holder' => ThreadLockHolder::None]);
}

/** @param array<string, mixed> $attributes */
function extraFixTurnItem(object $test, array $attributes): ReviewAddressItem
{
    return ReviewAddressItem::factory()->create(['thread_id' => $test->thread->id, 'task_run_id' => $test->run->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $test->url, ...$attributes]);
}

/** @param array<string, mixed> $answer */
function answerDuringFixTurn(object $test, array $answer = ['choices' => ['Stream it']]): void
{
    $cards = app(ReviewQuestionCards::class);
    $cards->ask($test->thread, null, [['header' => 'Export', 'question' => 'Stream the rows?', 'item' => "finding:{$test->finding->id}", 'pr' => 214, 'options' => [['label' => 'Stream it', 'recommended' => true], ['label' => 'Leave it']]]]);
    $card = $cards->open($test->thread);
    $cards->saveDraft($card, $test->jane, 's1', $answer);
    $cards->send($test->thread, $card, $test->jane, 1);
}

/** Captures the prompt text of the turns started from now on. */
function fixTurnPrompts(object $test): ArrayObject
{
    $prompts = new ArrayObject;
    $test->fakes['commands']->shouldReceive('turn')->andReturnUsing(function (mixed $thread, string $uuid, string $text) use ($prompts): void {
        $prompts[] = $text;
    });

    return $prompts;
}

function startNextFixTurn(object $test): ?TaskRun
{
    return app(ReviewFixTurn::class)->start(($test->row)(), [], FIX_TURN_BEFORE);
}

it('puts a person\'s message in its own turn, gives the fix turn one note to finish, and goes on after it', function (): void {
    $send = fn (string $text) => app(ThreadMessageSender::class)->send($this->thread->refresh(), $this->jane, new ThreadMessageInput($text, null, null, null, MessageDelivery::Steer, null));
    $this->run->update(['turn_state' => TurnState::Running]);

    $first = $send('Please rename the export');
    $send('And the file name');

    expect($first->status)->toBe('queued')
        ->and($this->run->refresh()->turn_state)->toBe(TurnState::Running)
        ->and(PendingSteeringMessage::query()->where('text', 'like', 'A person wrote to this thread%')->count())->toBe(1);

    releaseFixTurnThread($this);
    $janesRun = app(QueuedMessageRunner::class)->afterTurn($this->run->refresh());

    expect($janesRun)->not->toBeNull()
        ->and(ReviewLoop::isFixTurn($janesRun))->toBeFalse()
        ->and(ThreadTurnMessage::query()->where('task_run_id', $janesRun->id)->whereNotNull('author_user_id')->exists())->toBeTrue();

    ($this->row)()->update(['review_rounds' => 2, 'review_stopped_for' => 'no_push']);
    Queue::fake();
    app(ReviewLoop::class)->afterTurn($this->thread->refresh(), $janesRun);

    expect(($this->row)())->review_rounds->toBe(2)->review_stopped_for->toBeNull();
    Queue::assertPushed(AdvanceReviewLoopJob::class);
});

it('is nobody\'s turn: it fails no request of the thread and gives no sub-thread result, but is finished when it ends', function (): void {
    $this->run->update(['turn_state' => TurnState::Failed]);
    $plain = TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Failed]);

    expect(ThreadRequestStatus::hasLaterRequestFailed(TaskStatus::Success, $this->run->refresh()))->toBeFalse()
        ->and(ThreadRequestStatus::hasLaterRequestFailed(TaskStatus::Success, $plain))->toBeTrue();

    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create(['branch' => 'yak/export']);
    $childRun = TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => YakTask::factory()->create(['thread_id' => $child->id])->id, 'turn_state' => TurnState::Failed]);
    $prompt = ThreadTurnMessage::query()->create(['task_run_id' => $childRun->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Prompt, 'state' => 'sent', 'text' => 'Fix', 'source' => ReviewFixTurn::SOURCE, 'intent' => ReviewAddressFlow::INTENT_ADDRESS]);

    app(ChildOutcomeRecorder::class)->recordFailed($child, $childRun);
    app(ChildOutcomeRecorder::class)->recordFinished($child, $childRun);

    expect(StackThreadMessage::query()->count())->toBe(0)->and($child->refresh()->result_summary)->toBeNull();

    $prompt->delete();
    app(ChildOutcomeRecorder::class)->recordFailed($child, $childRun->fresh());
    expect(StackThreadMessage::query()->count())->toBe(1);

    app(ReviewLoop::class)->afterTurn($this->thread->refresh(), $this->run->refresh());
    Queue::assertPushed(FinishFixTurnJob::class, fn (FinishFixTurnJob $job): bool => $job->taskRunId === $this->run->id);

    foreach ([TurnState::Interrupted, TurnState::StoppedByGuard] as $state) {
        Queue::fake();
        $this->run->update(['turn_state' => $state, 'finished_at' => now()]);
        app(DispatchAfterTurnWork::class)->handle(new TurnCompleted($this->run->refresh()));
        Queue::assertPushed(FinishFixTurnJob::class, fn (FinishFixTurnJob $job): bool => $job->taskRunId === $this->run->id);
    }
});

it('finishes the round itself when the turn pushed and forgot to ask, with the commits GitHub shows', function (): void {
    fixTurnGitHub();
    $this->item->update(['status' => 'fixed', 'sha' => 'claimed-by-the-agent']);

    finishFixTurn($this);

    expect(ReviewAddressRound::query()->sole())->state->toBe('requested')->sha->toBe(FIX_TURN_AFTER)->pushed_shas->toBe([FIX_TURN_AFTER])
        ->and(($this->row)()->review_stopped_for)->toBeNull();
    Queue::assertPushed(FinishAddressRoundJob::class);
    Queue::assertPushed(AdvanceReviewLoopJob::class);

    $this->thread->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    expect(app(ReviewLoop::class)->nextStep(($this->row)()))->toMatchArray(['step' => 'wait', 'reason' => 'finishing'])
        ->and(($this->row)()->pull_request_head_sha)->toBe(FIX_TURN_AFTER);

    $this->travel(6)->minutes();
    expect(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->toBe('review');
});

it('counts no pushed commits as review fixes when a person may have spoken or the list is uncertain', function (): void {
    $this->item->update(['status' => 'fixed']);
    $message = fn (array $attributes) => ThreadTurnMessage::query()->create(['task_run_id' => $this->run->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => 'sent', 'text' => 'Also rename it', ...$attributes]);
    $comment = fn (array $attributes = []) => ThreadComment::factory()->create(['thread_id' => $this->thread->id, 'delivered_task_run_id' => $this->run->id, ...$attributes]);
    $otherThread = function (array $attributes): void {
        $other = Thread::factory()->create(['repo' => 'acme/app']);
        addressPullRequest($other, 214);
        TaskRun::factory()->create(['thread_id' => $other->id, ...$attributes]);
    };

    $variants = [
        // The control: with nothing in the way the commits do count.
        'nothing in the way' => fn () => null,
        'a person steered' => fn () => $message(['author_user_id' => $this->jane->id]),
        'a prompt that is not Yak\'s own' => fn () => ThreadTurnMessage::query()->where('task_run_id', $this->run->id)->where('kind', TurnMessageKind::Prompt)->update(['source' => 'slack']),
        'a thread comment came along' => fn () => $comment(),
        'a comment without an author' => fn () => $comment(['author_user_id' => null]),
        'a queued note came along' => fn () => $message(['pending_steering_message_id' => PendingSteeringMessage::create(['root_task_id' => $this->thread->headTask()->rootTask()->id, 'mode' => 'queue', 'text' => 'Also rename it', 'source' => 'thread', 'uuid' => (string) Str::uuid()])->id]),
        'a later turn' => fn () => TaskRun::factory()->create(['thread_id' => $this->thread->id]),
        'a running turn of another thread' => fn () => $otherThread(['finished_at' => null]),
        'a turn of another thread that ended meanwhile' => fn () => $otherThread(['finished_at' => now()]),
        'a request on GitHub' => fn () => TaskRun::factory()->create(['thread_id' => null, 'yak_task_id' => YakTask::factory()->create(['pr_url' => $this->url])->id, 'finished_at' => null]),
        'other work in the sandbox' => fn () => ($this->row)()->update(['review_fix_is_clean' => false]),
        'a list GitHub cuts short' => fn () => fixTurnGitHub(aheadBy: 150),
        'a commit older than the turn' => fn () => fixTurnGitHub(committedAt: now()->subHour()->toIso8601String()),
        'a rewritten branch' => fn () => fixTurnGitHub(status: 'diverged'),
    ];

    foreach ($variants as $name => $change) {
        inFixTurnVariant(function () use ($name, $change): void {
            fixTurnGitHub();
            $change();

            finishFixTurn($this);

            expect(pushedByFixTurn())->toBe($name === 'nothing in the way' ? [FIX_TURN_AFTER] : null, $name);
        });
    }
});

it('counts a fix a teammate asked for as a review fix, and not one the author of the pull request asked for', function (): void {
    fixTurnGitHub();
    ($this->row)()->update(['pull_request_author_login' => 'jane-cooper']);
    $this->item->update(['status' => 'fixed', 'source' => 'teammate', 'kind' => ReviewAddressItem::KIND_TEAMMATE_THREAD, 'item_key' => 'thread:1', 'author_login' => 'priya-shah']);
    $cases = [
        'a teammate' => [[['priya-shah']], [FIX_TURN_AFTER]],
        'the author' => [[['priya-shah', 'Jane-Cooper']], null],
        'the author, whose comment is gone by now' => [[['priya-shah', 'jane-cooper'], ['priya-shah']], null],
        'nobody on record' => [[], null],
    ];

    foreach ($cases as $name => [$seen, $expected]) {
        inFixTurnVariant(function () use ($name, $seen, $expected): void {
            foreach ($seen as $authors) {
                app(ReviewAddressItems::class)->rememberAuthors($this->run, [['key' => 'thread:1', 'commentAuthors' => $authors]]);
            }

            finishFixTurn($this);

            expect(pushedByFixTurn())->toBe($expected, $name);
        });
    }
});

it('stops for a turn that failed, was stopped, hit the limit or pushed nothing with items open', function (): void {
    fixTurnGitHub(['head' => ['sha' => FIX_TURN_BEFORE]], status: 'diverged');
    $variants = [
        'pushed nothing' => ['no_push', fn () => finishFixTurn($this)],
        'claims a fix without a push' => ['no_push', function (): void {
            $this->item->update(['status' => 'fixed']);
            finishFixTurn($this, attributes: ['finished_at' => now()->subMinutes(3)]);
        }],
        'failed' => ['failed', fn () => finishFixTurn($this, TurnState::Failed)],
        'interrupted by a person' => ['person', fn () => finishFixTurn($this, TurnState::Interrupted, ['stopped_by_user_id' => $this->jane->id])],
        'usage limit' => ['usage_limit', function (): void {
            $this->thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit]);
            finishFixTurn($this, TurnState::Failed);
        }],
        'asked a person' => [null, function (): void {
            $this->item->update(['status' => 'asking']);
            finishFixTurn($this);
        }],
        'ended early for a message' => [null, function (): void {
            app(ReviewFixTurn::class)->askToFinish($this->thread->refresh(), $this->run);
            finishFixTurn($this);
        }],
    ];

    foreach ($variants as $name => [$stop, $end]) {
        inFixTurnVariant(function () use ($name, $stop, $end): void {
            $end();

            expect(($this->row)()->review_stopped_for)->toBe($stop, $name)
                ->and(($this->row)()->review_fix_run_id)->toBeNull($name)
                // Only a turn that waits on a person counts as a finished round.
                ->and(ReviewAddressRound::query()->count())->toBe($name === 'asked a person' ? 1 : 0, $name);
        });
    }
});

it('opens a fix again when its turn ended before the push, and keeps one that was pushed', function (): void {
    $cases = [
        [TurnState::Completed, FIX_TURN_BEFORE, 'fixing'],
        [TurnState::Failed, FIX_TURN_BEFORE, 'fixing'],
        [TurnState::Interrupted, FIX_TURN_BEFORE, 'fixing'],
        [TurnState::Failed, FIX_TURN_AFTER, 'fixed'],
        [TurnState::Interrupted, FIX_TURN_AFTER, 'fixed'],
    ];

    foreach ($cases as [$state, $head, $expected]) {
        inFixTurnVariant(function () use ($state, $head, $expected): void {
            fixTurnGitHub(['head' => ['sha' => $head]], status: 'diverged');
            $this->item->update(['status' => 'fixed', 'sha' => str_repeat('f', 40)]);

            finishFixTurn($this, $state, ['finished_at' => now()->subMinutes(5)]);

            expect($this->item->fresh()->status)->toBe($expected, "{$state->value} at {$head}");
        });
    }
});

it('gives a merged pull request no reply and no review', function (): void {
    fixTurnGitHub(['state' => 'closed', 'merged' => true]);
    $this->item->update(['status' => 'fixed']);

    finishFixTurn($this);

    expect(ReviewAddressRound::query()->count())->toBe(0);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && ! str_contains($request->url(), 'access_tokens'));
    Queue::assertNotPushed(FinishAddressRoundJob::class);
});

it('waits for GitHub to show the push of a fix turn before it decides', function (): void {
    fixTurnGitHub(['head' => ['sha' => FIX_TURN_BEFORE]]);
    $this->item->update(['status' => 'fixed', 'sha' => substr(FIX_TURN_AFTER, 0, 9)]);

    finishFixTurn($this);
    expect(($this->row)())->review_stopped_for->toBeNull()->review_fix_run_id->toBe($this->run->id);

    $this->pullRequestAfter = [...$this->pullRequestAfter, 'head' => ['sha' => FIX_TURN_AFTER]];
    finishFixTurn($this);
    expect(($this->row)())->review_stopped_for->toBeNull()->review_fix_run_id->toBeNull()
        ->and(pushedByFixTurn())->toBe([FIX_TURN_AFTER]);
});

it('goes on when a turn pushed nothing because its fixes are in the head already', function (): void {
    fixTurnGitHub(['head' => ['sha' => FIX_TURN_BEFORE]]);
    $left = addressFinding($this->review, 'should_fix');
    extraFixTurnItem($this, ['item_key' => "finding:{$left->id}", 'status' => 'queued']);
    $this->item->update(['status' => 'fixed', 'sha' => 'f843641dc']);

    finishFixTurn($this, attributes: ['finished_at' => now()->subMinutes(5)]);

    expect(($this->row)()->review_stopped_for)->toBeNull()
        ->and($this->item->refresh()->status)->toBe('fixed')
        ->and(ReviewAddressRound::query()->sole())->state->toBe('done')->pushed_shas->toBe([]);

    $this->finding->update(['resolution_status' => 'fixed']);
    expect(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->not->toBe('stop')
        ->and(array_column(app(ReviewLoop::class)->itemsToFix(($this->row)()), 'key'))->toBe(["finding:{$left->id}"]);
});

it('stores the commit GitHub shows when the agent named another one', function (): void {
    fixTurnGitHub();
    $this->item->update(['status' => 'fixed']);
    ReviewAddressRound::factory()->create(['thread_id' => $this->thread->id, 'task_run_id' => $this->run->id, 'pr_url' => $this->url, 'sha' => 'd50ae95b3']);

    finishFixTurn($this, attributes: ['finished_at' => now()->subMinutes(5)]);

    expect(ReviewAddressRound::query()->sole()->sha)->toBe(FIX_TURN_AFTER);
});

it('gives back what a person pressed when the turn ended before it got to it', function (): void {
    fixTurnGitHub();
    $pressed = extraFixTurnItem($this, ['item_key' => 'thread:77', 'source' => 'teammate', 'comment_authors' => ['Priya'], 'request' => 'fix', 'status' => 'fixing']);
    ($this->row)()->update(['pull_request_author_login' => 'priya', 'pull_request_opened_by_yak' => false]);
    $variants = [
        'for a message' => function (): void {
            app(ReviewFixTurn::class)->askToFinish($this->thread->refresh(), $this->run);
            finishFixTurn($this);
            // The author asked for this push, so it is never approved as a review fix.
            expect(pushedByFixTurn())->toBeNull();
        },
        'interrupted' => fn () => finishFixTurn($this, TurnState::Interrupted),
    ];

    foreach ($variants as $name => $end) {
        inFixTurnVariant(function () use ($name, $end, $pressed): void {
            $end();

            expect($pressed->fresh())->task_run_id->toBeNull($name)->status->toBe('queued', $name);
        });
    }
});

it('gives a press that a finished turn left back once, and then lets a person press again', function (): void {
    fixTurnGitHub();
    $this->item->update(['status' => 'fixed']);

    foreach (['fix' => 'held', 'revert' => null] as $request => $status) {
        inFixTurnVariant(function () use ($request, $status): void {
            $press = extraFixTurnItem($this, ['item_key' => 'finding:999', 'request' => $request, 'status' => 'queued']);

            finishFixTurn($this);
            expect($press->refresh())->task_run_id->toBeNull($request)->status->toBe('queued', $request);

            $press->update(['task_run_id' => $this->run->id]);
            ($this->row)()->update(['review_fix_run_id' => $this->run->id]);
            finishFixTurn($this);
            expect($press->fresh()?->status)->toBe($status, $request);
        });
    }
});

it('stores the earlier finding a review names as raised again, only when it belongs to the same pull request', function (): void {
    $earlier = addressFinding($this->review, 'must_fix', [], githubCommentId: 7001);
    addressFinding(addressReview(215), 'must_fix', [], githubCommentId: 7002);
    $next = addressReview(214);
    $raw = ['file' => 'app/Exports/UsageCsv.php', 'line' => 3, 'severity' => 'must_fix', 'category' => 'Correctness', 'body' => 'Still loads every row.'];

    app(ReviewFindingRecorder::class)->recordFast($next, [ReviewFinding::fromArray([...$raw, 'repeats' => 7001]), ReviewFinding::fromArray([...$raw, 'repeats' => 7002]), ReviewFinding::fromArray($raw)], 3, new PlacedReviewComments, []);

    expect($next->findings()->orderBy('id')->pluck('repeats_finding_id')->all())->toBe([$earlier->id, null, null]);
});

it('treats a reply as public by the repository it goes to, also when the thread has no limits', function (): void {
    expect(ReviewReplyBody::isLimited($this->thread, 'acme/app'))->toBeFalse()
        ->and(ReviewReplyBody::isLimited($this->thread, 'acme/unknown'))->toBeTrue();

    Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => 'public']);

    expect(ReviewReplyBody::isLimited($this->thread, 'acme/app'))->toBeTrue();
});

it('knows at the start whether the sandbox holds only what GitHub has', function (): void {
    $output = '';
    $this->mock(SandboxManager::class)->shouldReceive('exec')->andReturnUsing(function () use (&$output) {
        return new FakeProcessResult(output: $output);
    });
    releaseFixTurnThread($this);
    $cases = [
        'clean' => [FIX_TURN_BEFORE . "\n", true],
        'uncommitted work' => [FIX_TURN_BEFORE . "\n M app/Exports/UsageCsv.php\n", false],
        'an unpushed commit' => [FIX_TURN_AFTER . "\n", false],
    ];

    foreach ($cases as $name => [$answer, $isClean]) {
        foreach ([false, true] as $isOpenedByYak) {
            inFixTurnVariant(function () use (&$output, $name, $answer, $isClean, $isOpenedByYak): void {
                $output = $answer;
                ($this->row)()->update(['pull_request_opened_by_yak' => $isOpenedByYak, 'review_fix_run_id' => null, 'review_fix_is_clean' => null]);

                expect(app(ReviewLoop::class)->advance($this->url))->toBe('fix', $name)
                    ->and(($this->row)()->review_fix_is_clean)->toBe($isClean, $name);
            });
        }
    }
});

it('delivers an answer given while a fix turn runs in the next fix turn, exactly once', function (): void {
    answerDuringFixTurn($this);

    $card = ReviewQuestionCard::query()->sole();
    expect($card->steps[0]['sentAt'])->not->toBeNull()->and($card->steps[0]['deliveredAt'] ?? null)->toBeNull();
    Queue::assertPushed(AdvanceReviewLoopJob::class);

    // The first turn still holds the thread, so the start is refused and the answer waits.
    expect(startNextFixTurn($this))->toBeNull()
        ->and(ReviewQuestionCard::query()->sole()->steps[0]['deliveredAt'] ?? null)->toBeNull();

    releaseFixTurnThread($this);
    $prompts = fixTurnPrompts($this);
    $second = startNextFixTurn($this);

    expect($second)->not->toBeNull()
        ->and($prompts[0])->toContain('Answers to your questions about the findings')->toContain('Stream the rows?')->toContain('Stream it (answered by Jane Cooper)')
        ->and(ThreadTurnMessage::query()->where('task_run_id', $second->id)->where('kind', TurnMessageKind::Prompt)->first()->answered_questions['questions'][0]['question'])->toBe('Stream the rows?')
        ->and(ReviewQuestionCard::query()->sole()->steps[0]['deliveredAt'])->not->toBeNull();

    $second->update(['turn_state' => TurnState::Completed]);
    $this->thread->refresh()->update(['lock_holder' => ThreadLockHolder::None]);

    expect(startNextFixTurn($this))->not->toBeNull()
        ->and($prompts[1])->not->toContain('Answers to your questions about the findings');
});

it('says fix when an answer waits, also at the round limit', function (): void {
    releaseFixTurnThread($this);
    ($this->row)()->update(['review_fix_run_id' => null, 'review_rounds' => ReviewLoop::MAX_ROUNDS]);
    ReviewAddressItem::query()->update(['status' => 'skipped']);
    $this->finding->update(['resolution_status' => 'fixed']);

    expect(app(ReviewLoop::class)->nextStep(($this->row)())['step'])->not->toBe('fix');

    answerDuringFixTurn($this);

    expect(app(ReviewLoop::class)->nextStep(($this->row)()))->toMatchArray(['step' => 'fix']);
});

it('puts a revert and a picked option in the prompt as their own section, with the commit to revert', function (): void {
    $this->item->update(['status' => 'fixed', 'sha' => 'b72d4f1', 'choice' => ['label' => 'Stream it', 'reason' => 'Low memory.', 'options' => [['label' => 'Chunk it', 'description' => 'Fixed pages.']]]]);
    $this->finding->update(['resolution_status' => 'fixed']);
    app(ReviewAddressItems::class)->request($this->thread, $this->jane, $this->url, $this->item->item_key, 'revert');
    releaseFixTurnThread($this);
    $prompts = fixTurnPrompts($this);
    $second = startNextFixTurn($this);

    expect($prompts[0])->toContain($this->item->item_key)->toContain('Revert your change (commit b72d4f1)');

    $second->update(['turn_state' => TurnState::Completed]);
    $this->thread->refresh()->update(['lock_holder' => ThreadLockHolder::None]);
    ReviewAddressItem::query()->where('task_run_id', $second->id)->update(['status' => 'fixed', 'request' => null]);
    app(ReviewAddressItems::class)->request($this->thread, $this->jane, $this->url, $this->item->item_key, 'option:Chunk it');
    startNextFixTurn($this);

    expect($prompts[1])->toContain('The person picked "Chunk it" instead');
});

it('sends an answer in a person\'s own words as their message, never into a turn with Yak\'s rights', function (): void {
    $this->run->update(['turn_state' => TurnState::Running]);

    answerDuringFixTurn($this, ['choices' => [], 'other' => 'Stream it, and tell the team']);

    expect(PendingSteeringMessage::query()->where('text', 'like', '%tell the team%')->sole()->author_user_id)->toBe($this->jane->id)
        ->and(app(ReviewQuestionCards::class)->undelivered($this->thread))->toBeNull();
});

it('gives Yak its rounds again for an answer in a person\'s own words, on that pull request only', function (): void {
    releaseFixTurnThread($this);
    addressPullRequest($this->thread, 215, 'acme/web')->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);
    ($this->row)()->update(['review_rounds' => 8, 'review_stopped_for' => 'rounds', 'review_fix_run_id' => null]);

    answerDuringFixTurn($this, ['choices' => [], 'other' => 'Call it usage.csv']);

    expect(($this->row)())->review_rounds->toBeNull()->review_stopped_for->toBeNull()
        ->and(ThreadRepository::query()->where('pull_request_number', 215)->sole())->review_stopped_for->toBe('rounds')->review_rounds->toBe(8);
});

it('gives the answer back to the person when sending fails for any reason', function (): void {
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andThrow(new RuntimeException('database gone'));

    expect(fn () => answerDuringFixTurn($this, ['choices' => [], 'other' => 'Stream it, and tell the team']))->toThrow(RuntimeException::class);

    $card = ReviewQuestionCard::query()->sole();
    expect($card)->state->toBe('open')->and($card->steps[0]['sentAt'])->toBeNull()
        ->and($card->drafts[(string) $this->jane->id]['s1']['other'])->toBe('Stream it, and tell the team')
        ->and(app(ReviewQuestionCards::class)->undelivered($this->thread))->toBeNull();
});

it('keeps the plan of the fix turn as the loop made it when the agent lists the items', function (): void {
    $off = addressFinding($this->review, 'should_fix');
    extraFixTurnItem($this, ['task_run_id' => TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => 'completed'])->id, 'item_key' => "finding:{$off->id}", 'status' => 'skipped', 'taken_off_by_user_id' => $this->jane->id]);
    $this->run->update(['turn_state' => TurnState::Running]);

    $text = (string) app(ReviewItems::class)->handle(new McpRequest([]), new ToolCaller($this->jane, $this->thread->refresh(), ToolSource::Thread))->content();

    expect($text)->toContain($this->item->item_key)->not->toContain("finding:{$off->id}")
        ->and(ReviewAddressItem::query()->where('task_run_id', $this->run->id)->count())->toBe(1);
});

it('leaves a press made while the turn starts to the next turn', function (): void {
    releaseFixTurnThread($this);
    $other = addressFinding($this->review, 'should_fix');
    $this->fakes['commands']->shouldReceive('turn')->andReturnUsing(function () use ($other): void {
        extraFixTurnItem($this, ['task_run_id' => null, 'item_key' => "finding:{$other->id}", 'request' => 'revert', 'status' => 'queued']);
    });

    expect(startNextFixTurn($this))->not->toBeNull()
        ->and(ReviewAddressItem::query()->where('item_key', "finding:{$other->id}")->sole()->task_run_id)->toBeNull();
});

it('keeps a pressed revert on the plan when a teammate writes during the turn', function (): void {
    $settled = addressFinding($this->review, 'should_fix', ['resolution_status' => 'fixed']);
    $revert = extraFixTurnItem($this, ['item_key' => "finding:{$settled->id}", 'request' => 'revert', 'status' => 'queued']);

    app(ReviewAddressItems::class)->syncPlan($this->thread, $this->run, [], [$this->url]);

    expect($revert->refresh()->status)->toBe('queued')->and($this->item->refresh()->status)->toBe('withdrawn');
});

it('keeps the other options of a choice a person switched', function (): void {
    $options = fn (string ...$labels): array => array_map(fn (string $label): array => ['label' => $label, 'description' => "About {$label}"], $labels);
    $this->run->update(['turn_state' => TurnState::Running]);
    $this->item->update(['choice' => ['label' => 'Stream', 'reason' => 'Less memory', 'options' => $options('Chunk', 'Queue')]]);

    $item = app(ReviewAddressItems::class)->mark($this->thread, $this->item->item_key, 'fixed', FIX_TURN_AFTER, null, false, ['label' => 'Chunk']);

    expect($item->choice['label'])->toBe('Chunk')->and(array_column($item->choice['options'], 'label'))->toBe(['Stream', 'Queue']);
});

it('finishes a fix turn whose thread was closed, so the thread can ask for a review once it is open again', function (): void {
    fixTurnGitHub(['head' => ['sha' => FIX_TURN_BEFORE]]);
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
