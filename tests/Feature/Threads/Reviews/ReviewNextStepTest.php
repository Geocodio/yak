<?php

use App\Enums\ConflictFixState;
use App\Enums\GitHubVisibility;
use App\Enums\QueuePauseReason;
use App\Enums\RepositoryRole;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Jobs\Threads\AdvanceReviewLoopJob;
use App\Models\PendingSteeringMessage;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressRound;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ReviewLoopCaseHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = loopCaseScenario();
    $this->finding = addressFinding($this->review, 'must_fix');
    $this->key = "finding:{$this->finding->id}";
});

function loopCaseSkip(?string $sha = null): void
{
    PrReviewSkip::factory()->create(['pr_url' => LOOP_CASE_URL, 'repo' => 'acme/app', 'pr_number' => 214, 'head_sha' => $sha ?? loopCaseRow()->pull_request_head_sha, 'skipped_at' => now()]);
}

/** The head moved past the reviewed commit, an hour ago. */
function loopCaseBehind(int $minutesAgo = 60): void
{
    loopCaseRow()->forceFill(['pull_request_head_sha' => str_repeat('b', 40), 'pull_request_head_moved_at' => now()->subMinutes($minutesAgo)])->save();
}

it('says closed for anything that is not an open pull request of a thread that changes it, and none without a review', function (): void {
    $loop = app(ReviewLoop::class);
    $closed = fn (array $facts): array => array_intersect_key($loop->nextStep(loopCaseRow()->forceFill($facts)), ['step' => 0, 'reason' => 0]);

    foreach ([['pull_request_state' => 'merged'], ['pull_request_state' => 'closed'], ['role' => RepositoryRole::Context], ['thread_id' => 999999], ['pull_request_url' => null]] as $facts) {
        expect($closed($facts))->toBe(['step' => 'none', 'reason' => 'closed']);
    }

    expect(loopCaseStep())->toBe(['step' => 'fix', 'reason' => null])
        ->and(loopCaseStep(fn () => $this->review->fresh()->delete() && YakTask::query()->where('mode', 'review')->delete()))->toBe(['step' => 'none', 'reason' => null]);
});

it('stops after a failed review until a person acts, and after a usage limit until they act after the reset', function (): void {
    $fail = fn (ReviewFailureKind $kind, ?int $resetsInHours) => loopCaseReviewTask(TaskStatus::Failed, ['failure_kind' => $kind, 'resets_at' => $resetsInHours === null ? null : now()->addHours($resetsInHours)]);
    $acted = fn (int $minutes) => loopCaseRow()->update(['review_acted_at' => now()->addMinutes($minutes)]);
    $step = fn (string $step, ?string $reason = null): array => ['step' => $step, 'reason' => $reason];

    expect(loopCaseStep(fn () => $fail(ReviewFailureKind::Timeout, null)))->toBe($step('stop', 'failed'))
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::Timeout, null), $acted(0)]))->toBe($step('stop', 'failed'))
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::Timeout, null), $acted(1)]))->toBe($step('review'))
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::UsageLimit, 1), $acted(59)]))->toBe($step('stop', 'usage_limit'))
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::UsageLimit, 1), $acted(60)]))->toBe($step('review'))
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::UsageLimit, 1), $this->travel(2)->hours()]))->toBe($step('stop', 'usage_limit'))
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::UsageLimit, 1), $acted(59), $this->travel(2)->hours()]))->toBe($step('stop', 'usage_limit'))
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::UsageLimit, null), $acted(1)]))->toBe($step('review'))
        // The review a person asked for was skipped since they asked, so asking again gives the same answer.
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::Timeout, null), $acted(0), $this->travel(1)->minutes(), $fail(ReviewFailureKind::Timeout, null), $acted(1), loopCaseSkip()]))->toBe($step('review'))
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::Timeout, null), $acted(1), $this->travel(1)->minutes(), loopCaseSkip()]))->toBe($step('none', 'skipped'))
        // A skip of an older head says nothing about this one.
        ->and(loopCaseStep(fn () => [$fail(ReviewFailureKind::Timeout, null), $acted(1), $this->travel(1)->minutes(), loopCaseSkip(str_repeat('f', 40))]))->toBe($step('review'));
});

it('stops on the usage limit of a failed deep review only until a person acts after the reset', function (): void {
    $deepFailed = fn (string $kind) => $this->review->fresh()->update(['deep_review' => ['status' => 'failed', 'failure_kind' => $kind, 'resets_at' => now()->addHour()->toIso8601String()]]);
    $acted = fn (int $minutes) => loopCaseRow()->update(['review_acted_at' => now()->addMinutes($minutes)]);

    expect(loopCaseStep(fn () => $deepFailed('usage_limit')))->toBe(['step' => 'stop', 'reason' => 'usage_limit'])
        ->and(loopCaseStep(fn () => [$deepFailed('usage_limit'), $acted(59)]))->toBe(['step' => 'stop', 'reason' => 'usage_limit'])
        ->and(loopCaseStep(fn () => [$deepFailed('usage_limit'), $acted(61)]))->toBe(['step' => 'fix', 'reason' => null])
        ->and(loopCaseStep(fn () => $deepFailed('timeout')))->toBe(['step' => 'fix', 'reason' => null]);
});

it('waits for whatever runs: a review, a turn, the end of a fix turn, a conflict fix or the replies of a round', function (): void {
    $wait = fn (string $reason): array => ['step' => 'wait', 'reason' => $reason];
    $round = fn (string $state, int $minutesAgo) => ReviewAddressRound::factory()->create(['pr_url' => LOOP_CASE_URL, 'state' => $state, 'created_at' => now()->subMinutes($minutesAgo)]);
    $olderReview = fn () => $this->review->fresh()->forceFill(['created_at' => now()->subHour()])->save();

    foreach ([TaskStatus::Pending, TaskStatus::Running] as $status) {
        expect(loopCaseStep(fn () => loopCaseReviewTask($status)))->toBe($wait('review_running'));
    }

    expect(loopCaseStep(fn () => $this->review->fresh()->update(['deep_review' => ['status' => 'running']])))->toBe($wait('review_running'))
        ->and(loopCaseStep(fn () => loopCaseTurn($this->thread, 'running')))->toBe($wait('turn_running'))
        ->and(loopCaseStep(fn () => loopCaseRow()->update(['review_fix_run_id' => loopCaseTurn($this->thread)->id])))->toBe($wait('finishing'))
        ->and(loopCaseStep(fn () => loopCaseRow()->update(['conflict_fix_state' => ConflictFixState::Noticed])))->toBe($wait('conflicts'))
        ->and(loopCaseStep(fn () => [$olderReview(), $round('requested', 4)]))->toBe($wait('finishing'))
        ->and(loopCaseStep(fn () => [$olderReview(), $round('requested', 5)]))->toBe(['step' => 'fix', 'reason' => null])
        ->and(loopCaseStep(fn () => [$olderReview(), $round('done', 1)]))->toBe(['step' => 'fix', 'reason' => null])
        ->and(loopCaseStep(fn () => $round('requested', 1)))->toBe(['step' => 'fix', 'reason' => null]);
});

it('holds a stored stop, and lets it go only when nothing is left to stop for', function (): void {
    foreach (['person', 'usage_limit', 'returned', 'rounds', 'failed', 'no_push'] as $stop) {
        loopCaseProbe(function () use ($stop): void {
            loopCaseRow()->update(['review_stopped_for' => $stop, 'review_rounds' => ReviewLoop::MAX_ROUNDS]);

            expect(loopCaseStep())->toBe(['step' => 'stop', 'reason' => $stop]);

            $this->finding->fresh()->update(['resolution_status' => 'fixed']);

            expect(loopCaseStep())->toBe(['step' => 'none', 'reason' => null])
                // A stop by a person or by the usage limit also holds back the review of new commits.
                ->and(loopCaseStep(fn () => loopCaseBehind())['step'])->toBe(in_array($stop, ['person', 'usage_limit'], true) ? 'stop' : 'review');
        });
    }
});

it('stops at the round limit for what it takes by itself, but not for what a person pressed', function (): void {
    $rounds = fn (int $rounds) => loopCaseRow()->update(['review_rounds' => $rounds]);

    expect(loopCaseStep(fn () => $rounds(ReviewLoop::MAX_ROUNDS - 1)))->toBe(['step' => 'fix', 'reason' => null])
        ->and(loopCaseStep(fn () => $rounds(ReviewLoop::MAX_ROUNDS)))->toBe(['step' => 'stop', 'reason' => 'rounds'])
        ->and(loopCaseStep(fn () => [$rounds(ReviewLoop::MAX_ROUNDS), loopCasePlan($this->thread, $this->key, 'queued', ['request' => 'fix', 'task_run_id' => null])]))->toBe(['step' => 'fix', 'reason' => null]);
});

it('asks a person about a finding that two fixes did not solve, unless something else can be done', function (): void {
    loopCaseReturned($this->thread, $this->finding);
    TaskRun::query()->update(['finished_at' => now()->subHours(2)]);
    $returned = ['step' => 'stop', 'reason' => 'returned'];
    $base = fn () => loopCaseRow()->update(['review_fix_base_sha' => LOOP_CASE_SHA]);

    expect(loopCaseStep())->toBe($returned)
        ->and(loopCaseStep(fn () => addressFinding($this->review, 'consider')))->toBe($returned)
        ->and(loopCaseStep(fn () => addressFinding($this->review, 'should_fix'))['step'])->toBe('fix')
        // The last review looked at the commit from before the fix, so the new head is read first.
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $base()])['step'])->toBe('review')
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $base(), loopCaseSkip()]))->toBe($returned)
        ->and(loopCaseStep($base))->toBe($returned)
        // New commits that are not from the last fix may hold what a person asked for.
        ->and(loopCaseStep(fn () => loopCaseBehind()))->toBe(['step' => 'review', 'reason' => null])
        ->and(loopCaseStep(fn () => loopCaseBehind(9)))->toBe(['step' => 'wait', 'reason' => 'quiet'])
        ->and(loopCaseStep(fn () => [loopCaseBehind(), loopCaseSkip()]))->toBe($returned);

});

it('reads a push before it fixes again what that push may have solved', function (): void {
    loopCaseReturned($this->thread, $this->finding, 1);
    $base = fn (string $sha) => loopCaseRow()->update(['review_fix_base_sha' => $sha]);

    expect(loopCaseStep(fn () => [loopCaseBehind(), $base(LOOP_CASE_SHA)]))->toBe(['step' => 'review', 'reason' => null])
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $base(str_repeat('c', 40))]))->toBe(['step' => 'fix', 'reason' => null])
        ->and(loopCaseStep(fn () => $base(LOOP_CASE_SHA)))->toBe(['step' => 'fix', 'reason' => null])
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $base(LOOP_CASE_SHA), loopCaseSkip()]))->toBe(['step' => 'fix', 'reason' => null]);
});

it('reviews new commits after ten quiet minutes, counted from the head, the last turn and the last message of a person', function (): void {
    $this->finding->update(['resolution_status' => 'fixed']);
    $turn = fn (int $minutesAgo) => loopCaseTurn($this->thread, 'completed', ['finished_at' => now()->subMinutes($minutesAgo)]);
    $message = fn (?int $author) => ThreadTurnMessage::query()->create(['task_run_id' => $turn(60)->id, 'uuid' => (string) Str::uuid(), 'kind' => TurnMessageKind::Steer, 'state' => 'sent', 'text' => 'Wait', 'author_user_id' => $author]);
    $quiet = ['step' => 'wait', 'reason' => 'quiet'];
    $review = ['step' => 'review', 'reason' => null];

    expect(loopCaseStep())->toBe(['step' => 'none', 'reason' => null])
        ->and(loopCaseStep(fn () => loopCaseBehind(9)))->toBe($quiet)
        ->and(loopCaseStep(fn () => loopCaseBehind(10)))->toBe($review)
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $turn(9)]))->toBe($quiet)
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $turn(10)]))->toBe($review)
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $message($this->jane->id)]))->toBe($quiet)
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $message(null)]))->toBe($review)
        // A push of a fix turn is read at once.
        ->and(loopCaseStep(fn () => [loopCaseBehind(1), ReviewAddressRound::factory()->create(['pr_url' => LOOP_CASE_URL, 'state' => 'done', 'created_at' => now()])]))->toBe($review)
        ->and(loopCaseStep(fn () => [loopCaseBehind(), loopCaseSkip()]))->toBe(['step' => 'none', 'reason' => 'skipped'])
        ->and(loopCaseStep(fn () => [loopCaseBehind(), loopCaseSkip(str_repeat('f', 40))]))->toBe($review)
        ->and(loopCaseStep(fn () => [loopCaseBehind(), $this->review->fresh()->delete(), loopCaseReviewTask(TaskStatus::Success)]))->toBe(['step' => 'none', 'reason' => null]);
});

it('starts no fix on a thread that cannot take one, and says why', function (): void {
    $cases = [
        'nothing' => [null, fn () => null],
        'closed' => ['closed', fn ($test) => $test->thread->update(['status' => ThreadStatus::Closed])],
        'on a computer' => ['on_computer', fn ($test) => $test->thread->update(['owner_side' => ThreadOwnerSide::Device])],
        'a turn runs' => ['busy', fn ($test) => loopCaseTurn($test->thread, 'running')],
        'the runner is not free' => ['busy', fn ($test) => app()->instance(QueuedMessageRunner::class, Mockery::mock(QueuedMessageRunner::class, ['isFree' => false]))],
        'paused' => ['paused', fn ($test) => $test->thread->update(['queue_paused_reason' => QueuePauseReason::Stopped])],
        'paused for a decision' => [null, fn ($test) => $test->thread->update(['queue_paused_reason' => QueuePauseReason::Decision])],
        'a request waits' => ['request_waits', fn ($test) => PendingSteeringMessage::create(['root_task_id' => $test->thread->headTask()->rootTask()->id, 'mode' => 'queue', 'text' => 'Rename it', 'source' => 'thread', 'uuid' => (string) Str::uuid()])],
        'open questions' => ['question', fn ($test) => $test->thread->update(['open_questions' => [['id' => 'q1', 'userId' => $test->jane->id, 'runId' => null, 'questions' => [['text' => 'Which?', 'options' => []]]]]])],
        'a question of the task' => ['question', fn ($test) => YakTask::factory()->withClarificationQuestions()->create(['thread_id' => $test->thread->id, 'repo' => 'acme/app'])],
        'usage limit' => ['usage_limit', fn ($test) => $test->thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit])],
        'account invalid' => ['account', fn ($test) => $test->thread->update(['blocked_reason' => ThreadBlockReason::AccountInvalid])],
        'account expired' => ['account', fn ($test) => $test->thread->update(['blocked_reason' => ThreadBlockReason::AccountExpired])],
        'waiting for an account' => ['account', fn ($test) => $test->thread->update(['blocked_reason' => ThreadBlockReason::WaitingForAccount])],
        'the server is silent' => ['server_unreachable', fn ($test) => $test->thread->update(['blocked_reason' => ThreadBlockReason::ServerUnreachable])],
        'another block' => ['no_push_access', fn ($test) => $test->thread->update(['blocked_reason' => ThreadBlockReason::CredentialExposure])],
        // A repository of unknown visibility counts as public, and this thread has no limits for one.
        'private access lost' => ['no_push_access', fn () => Repository::query()->where('slug', 'acme/app')->update(['github_visibility' => GitHubVisibility::Public])],
    ];

    foreach ($cases as $name => [$reason, $block]) {
        loopCaseProbe(function () use ($name, $reason, $block): void {
            $this->thread = $this->thread->fresh();
            $runner = app(QueuedMessageRunner::class);
            $block($this);
            $thread = $this->thread->fresh();

            expect(app(ReviewLoop::class)->blockedBecause($thread))->toBe($reason, $name);

            $expected = match ($reason) {
                null => ['step' => 'fix', 'reason' => null],
                'usage_limit' => ['step' => 'stop', 'reason' => 'usage_limit'],
                default => ['step' => 'wait', 'reason' => $reason],
            };

            // A running turn is named before the thread is asked whether it is blocked.
            expect(loopCaseStep())->toBe(ThreadTurns::activeTurn($thread) === null ? $expected : ['step' => 'wait', 'reason' => 'turn_running'], $name);
            app()->instance(QueuedMessageRunner::class, $runner);
        });
    }
});

it('works in the thread that owns the pull request, else in the first open one', function (): void {
    $loop = app(ReviewLoop::class);
    $first = loopCaseRow();
    $second = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app']), 214);
    $owner = fn (): ?int => $loop->rowOf(LOOP_CASE_URL)?->id;

    expect($owner())->toBe($first->id)
        ->and(loopCaseProbe(fn () => [YakTask::query()->where('mode', '!=', 'review')->update(['pr_url' => null]), $owner()][1]))->toBe($first->id)
        ->and(loopCaseProbe(fn () => [YakTask::query()->where('mode', '!=', 'review')->update(['pr_url' => null]), $this->thread->fresh()->update(['status' => ThreadStatus::Closed]), $owner()][2]))->toBe($second->id)
        ->and(loopCaseProbe(fn () => [$first->fresh()->update(['role' => RepositoryRole::Context]), $owner()][1]))->toBe($second->id)
        ->and(loopCaseProbe(fn () => [$first->fresh()->update(['pull_request_state' => 'merged']), $owner()][1]))->toBe($second->id)
        ->and($loop->rowOf('https://github.com/acme/app/pull/999'))->toBeNull();

    $second->delete();
    $first->fresh()->update(['pull_request_url' => 'https://github.com/old/app/pull/214']);
    expect($loop->rowOfNumber('acme/app', 214)?->id)->toBe($first->id);
    $first->fresh()->update(['pull_request_state' => 'merged']);
    expect($loop->rowOfNumber('acme/app', 214))->toBeNull();
});

it('holds the walkthrough only while it has a step of its own to take', function (): void {
    $active = fn (?Closure $change = null): bool => loopCaseProbe(function () use ($change): bool {
        $change?->__invoke();

        return app(ReviewLoop::class)->isActive($this->thread);
    });
    $heldBacklog = fn () => loopCaseRow()->forceFill(['pull_request_opened_by_yak' => false, 'pull_request_head_moved_at' => null])->save();

    expect($active())->toBeTrue()
        ->and($active($heldBacklog))->toBeFalse()
        ->and($active(fn () => loopCaseTurn($this->thread, 'running')))->toBeTrue()
        ->and($active(fn () => [$heldBacklog(), loopCaseReviewTask(TaskStatus::Running)]))->toBeTrue()
        ->and($active(fn () => loopCaseRow()->update(['review_stopped_for' => 'person'])))->toBeFalse()
        ->and($active(fn () => $this->finding->update(['resolution_status' => 'fixed'])))->toBeFalse()
        ->and($active(fn () => loopCaseRow()->update(['role' => RepositoryRole::Context])))->toBeFalse()
        ->and($active(fn () => loopCaseRow()->update(['pull_request_state' => 'merged'])))->toBeFalse();

    expect(ReviewLoop::isBacklog(loopCaseRow()->forceFill(['pull_request_head_moved_at' => null])))->toBeTrue()
        ->and(ReviewLoop::isBacklog(loopCaseRow()->forceFill(['pull_request_head_moved_at' => now()])))->toBeFalse()
        ->and(ReviewLoop::isBacklog(loopCaseRow()->forceFill(['pull_request_head_moved_at' => null, 'review_rounds' => 1])))->toBeFalse()
        ->and(ReviewLoop::isBacklog(loopCaseRow()->forceFill(['pull_request_head_moved_at' => null, 'review_acted_at' => now()])))->toBeFalse();
});

it('takes up only what nobody settled, took off or asked about', function (): void {
    $keys = fn (?Closure $change = null): array => loopCaseProbe(function () use ($change): array {
        $change?->__invoke();

        return array_column(app(ReviewLoop::class)->itemsToFix(loopCaseRow()), 'key');
    });
    $plan = fn (string $status, array $attributes = []) => loopCasePlan($this->thread, $this->key, $status, $attributes);

    foreach (['handled', 'wont_fix', 'skipped', 'held'] as $status) {
        expect($keys(fn () => $plan($status)))->toBe([]);
    }

    // A row that only waits in a later plan does not hide what an earlier turn decided, and a later fix reopens a held one.
    expect($keys(fn () => [$plan('held'), $plan('queued')]))->toBe([])
        ->and($keys(fn () => [$plan('handled'), $plan('queued')]))->toBe([])
        ->and($keys(fn () => [$plan('held'), $plan('fixed')]))->toBe([$this->key])
        ->and($keys(fn () => [$plan('fixed'), $plan('queued')]))->toBe([$this->key])
        ->and($keys(fn () => $plan('skipped', ['taken_off_by_user_id' => $this->jane->id])))->toBe([])
        ->and($keys(fn () => $this->finding->fresh()->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX])))->toBe([])
        ->and($keys(fn () => loopCaseCard($this->thread, [$this->key])))->toBe([])
        // A fix whose push no review has read yet is not taken again.
        ->and($keys(fn () => [$plan('fixed', ['created_at' => now()->addMinute()]), loopCaseBehind()]))->toBe([])
        ->and($keys(fn () => $plan('fixed', ['created_at' => now()->addMinute()])))->toBe([$this->key])
        // The same number in another repository is another pull request.
        ->and($keys(fn () => [addressPullRequest($this->thread, 214, 'acme/web'), addressFinding(addressReview(214, repo: 'acme/web'), 'must_fix')]))->toBe([$this->key]);

    $again = fn (): string => 'finding:' . addressFinding($this->review, 'must_fix', ['repeats_finding_id' => $this->finding->id])->id;
    expect(loopCaseProbe(fn () => [$again(), loopCaseCard($this->thread, [$this->key]), $keys()][2]))->toBe([])
        ->and(loopCaseProbe(function () use ($again, $keys): array {
            $later = $again();
            loopCasePlan($this->thread, $later, 'wont_fix');

            return $keys();
        }))->toBe([]);
});

it('takes nits only beside a must-fix or a should-fix, and a teammate thread until it is skipped or held', function (): void {
    $this->finding->update(['resolution_status' => 'fixed']);
    $nit = 'finding:' . addressFinding($this->review, 'consider')->id;
    $loop = app(ReviewLoop::class);
    $keys = fn (): array => array_column($loop->itemsToFix(loopCaseRow()), 'key');

    expect($keys())->toBe([])->and(loopCaseStep())->toBe(['step' => 'none', 'reason' => null]);

    $teammate = PrTeammateReview::factory()->create(['pr_url' => LOOP_CASE_URL, 'author_login' => 'jane', 'author_github_id' => 1, 'state' => 'changes_requested', 'body' => 'Please stream it.', 'author_permitted' => true]);
    expect($keys())->toBe(["review:{$teammate->id}"]);

    foreach (['must_fix', 'should_fix'] as $severity) {
        expect(loopCaseProbe(function () use ($severity, $keys): array {
            addressFinding($this->review, $severity);

            return $keys();
        }))->toContain($nit)->toHaveCount(3);
    }

    $teammate->delete();
    $thread = 'thread:' . PrTeammateReviewThread::factory()->create(['pr_url' => LOOP_CASE_URL, 'repo' => 'acme/app', 'pr_number' => 214, 'author_permitted' => true, 'author_github_id' => 7001, 'comments' => [['id' => 1, 'author' => 'sam', 'authorId' => 7001, 'authorPermitted' => true, 'body' => 'And this.', 'url' => null, 'createdAt' => now()->toIso8601String()]]])->id;
    $plan = fn (string $status): array => loopCaseProbe(fn () => [loopCasePlan($this->thread, $thread, $status, ['kind' => 'teammate_thread', 'source' => 'teammate', 'created_at' => now()->subDay()]), $keys()][1]);

    expect($keys())->toBe([$thread])
        ->and($plan('skipped'))->toBe([])
        ->and($plan('held'))->toBe([])
        ->and($plan('handled'))->toBe([$thread]);
});

it('keeps the eight rounds, and reads no push before it fixes a finding that no fix took yet', function (): void {
    expect(loopCaseStep(fn () => loopCaseRow()->update(['review_rounds' => 7]))['step'])->toBe('fix')
        ->and(loopCaseStep(fn () => [loopCaseBehind(), loopCaseRow()->update(['review_fix_base_sha' => LOOP_CASE_SHA])])['step'])->toBe('fix');
});

it('works in the open thread of the owning family when the thread that started it is closed', function (): void {
    $child = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app', 'parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]), 214);
    $this->thread->update(['status' => ThreadStatus::Closed]);

    expect(app(ReviewLoop::class)->rowOf(LOOP_CASE_URL)?->id)->toBe($child->id);
});

it('keeps a stop while a dismissed item leaves others open, lifts it with the last one and looks again', function (): void {
    loopCaseRow()->update(['review_stopped_for' => 'person', 'review_notified_for' => 'stuck']);
    app(ReviewLoop::class)->itemDismissed(LOOP_CASE_URL);

    expect(loopCaseRow())->review_stopped_for->toBe('person')->review_notified_for->toBe('stuck');
    Queue::assertPushed(AdvanceReviewLoopJob::class, fn (AdvanceReviewLoopJob $job): bool => $job->pullRequestUrl === LOOP_CASE_URL);

    $this->finding->update(['resolution_status' => 'fixed']);
    app(ReviewLoop::class)->itemDismissed(LOOP_CASE_URL);

    expect(loopCaseRow())->review_stopped_for->toBeNull()->review_notified_for->toBeNull();
});

it('keeps what it told when an item is dismissed and nothing was stopped', function (): void {
    $this->finding->update(['resolution_status' => 'fixed']);
    loopCaseRow()->update(['review_notified_for' => 'question']);
    app(ReviewLoop::class)->itemDismissed(LOOP_CASE_URL);

    expect(loopCaseRow()->review_notified_for)->toBe('question');
});

it('names a usage limit only for a stop that has that reason on a thread that hit it', function (): void {
    $is = fn (string $step, string $reason): bool => app(ReviewLoop::class)->isStoppedByUsageLimit($this->thread->fresh(), ['step' => $step, 'reason' => $reason, 'at' => null]);

    expect($is('stop', 'usage_limit'))->toBeFalse();
    $this->thread->update(['blocked_reason' => ThreadBlockReason::UsageLimit]);

    expect($is('stop', 'usage_limit'))->toBeTrue()
        ->and($is('stop', 'failed'))->toBeFalse()
        ->and($is('wait', 'usage_limit'))->toBeFalse();
});

it('keeps a stop by a person, or after a failed review, while there is no review to show', function (): void {
    $this->review->delete();
    YakTask::query()->where('mode', 'review')->delete();
    $step = fn (string $stop, ?Closure $change = null): array => loopCaseStep(fn () => [loopCaseRow()->update(['review_stopped_for' => $stop]), $change?->__invoke()]);

    expect($step('person'))->toBe(['step' => 'stop', 'reason' => 'person'])
        ->and($step('rounds', fn () => loopCaseReviewTask(TaskStatus::Failed)))->toBe(['step' => 'stop', 'reason' => 'rounds']);
});

it('lifts a stop when a later review run succeeded without a new review of its own', function (): void {
    $this->finding->update(['resolution_status' => 'fixed']);
    loopCaseRow()->update(['review_stopped_for' => 'failed']);
    loopCaseReviewTask(TaskStatus::Success);

    expect(loopCaseStep())->toBe(['step' => 'none', 'reason' => null]);
});

it('holds the walkthrough while a review of new commits is due', function (): void {
    $this->finding->update(['resolution_status' => 'fixed']);
    loopCaseBehind();

    expect(app(ReviewLoop::class)->isActive($this->thread))->toBeTrue();
});

it('takes a nit that came back beside another finding, and no returned one in what it takes itself', function (): void {
    $loop = app(ReviewLoop::class);
    loopCaseReturned($this->thread, addressFinding($this->review, 'consider'));
    $keys = array_column($loop->itemsToFix(loopCaseRow()), 'key');

    expect($keys)->toHaveCount(2)
        ->and(array_column($loop->fixableItems(loopCaseRow(), $loop->itemsToFix(loopCaseRow())), 'key'))->toBe($keys);
});

it('leaves out of a stop what the running turn fixed, also when it was the first item', function (): void {
    addressFinding($this->review, 'must_fix');
    $loop = app(ReviewLoop::class);
    $run = loopCaseTurn($this->thread, 'running');
    loopCasePlan($this->thread, $this->key, 'fixed', ['task_run_id' => $run->id]);
    $stopped = $loop->stoppedItems(loopCaseRow(), $loop->itemsToFix(loopCaseRow()));

    expect($stopped)->toHaveCount(1)
        ->and(array_is_list($stopped))->toBeTrue();
});
