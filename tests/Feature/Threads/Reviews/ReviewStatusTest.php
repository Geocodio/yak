<?php

use App\Enums\ConflictFixState;
use App\Enums\ReviewFailureKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadOwnerSide;
use App\Http\Resources\ReviewStatusData;
use App\Http\Resources\ThreadReviewsData;
use App\Models\CiFailureClaim;
use App\Models\PendingSteeringMessage;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\PrReviewSkip;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PullRequests\PullRequestFacts;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Support\ReviewWording;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ReviewLoopCaseHelpers.php';

beforeEach(function (): void {
    Queue::fake();
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = loopCaseScenario();
    $this->review->update(['verdict' => 'Approve']);
});

/** @return array<string, mixed> the status after the change, with every row taken back again */
function loopCaseStatus(?Closure $change = null): array
{
    return loopCaseProbe(function () use ($change): array {
        $change?->__invoke();

        return ReviewStatusData::for(loopCaseRow());
    });
}

/** @param array<string, mixed> $facts */
function loopCaseFacts(array $facts): void
{
    loopCaseRow()->forceFill(['ci_status' => 'passing', 'pull_request_review_decision' => 'none', ...$facts])->save();
}

it('says where a pull request without an open item stands', function (): void {
    $key = fn (Closure $change): array => array_intersect_key(loopCaseStatus($change), ['key' => 0, 'tone' => 0, 'reason' => 0, 'at' => 0]);
    $is = fn (string $key, string $tone, ?string $reason = null, ?string $at = null): array => ['key' => $key, 'tone' => $tone, 'at' => $at, 'reason' => $reason];
    $noReview = fn () => PrReview::query()->delete();
    $behind = fn () => loopCaseRow()->forceFill(['pull_request_head_sha' => str_repeat('b', 40), 'pull_request_head_moved_at' => now()])->save();
    $skip = fn () => PrReviewSkip::query()->create(['pr_url' => LOOP_CASE_URL, 'repo' => 'acme/app', 'pr_number' => 214, 'head_sha' => str_repeat('b', 40), 'code' => 'draft', 'reason' => 'It is a draft', 'skipped_at' => now()->addMinute()]);
    $held = fn () => $this->review->fresh()->update(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Shared', 'percent' => 91, 'until' => '2030-01-01T00:00:00+00:00']]]);

    expect($key(fn () => loopCaseRow()->update(['pull_request_state' => 'merged'])))->toBe($is('merged', 'idle'))
        ->and($key(fn () => loopCaseRow()->update(['pull_request_state' => 'closed'])))->toBe($is('closed', 'idle'))
        ->and($key(fn () => [$noReview(), Repository::query()->update(['pr_review_enabled' => false])]))->toBe($is('off', 'idle'))
        ->and($key($noReview))->toBe($is('not_reviewed', 'idle'))
        ->and($key(fn () => [$noReview(), $skip()]))->toBe($is('skipped', 'idle', 'It is a draft'))
        ->and($key(fn () => loopCaseReviewTask(TaskStatus::Running)))->toBe($is('reviewing', 'work'))
        ->and($key(fn () => loopCaseRow()->update(['conflict_fix_state' => ConflictFixState::Noticed])))->toBe($is('resolving', 'work'))
        ->and($key(fn () => loopCaseRow()->update(['review_fix_run_id' => loopCaseTurn($this->thread)->id, 'pull_request_head_sha' => str_repeat('b', 40)])))->toBe($is('checking', 'work'))
        ->and($key($behind))->toBe($is('unreviewed_commits', 'idle', at: now()->addMinutes(10)->toIso8601String()))
        ->and($key(fn () => [$behind(), $skip()]))->toBe($is('unreviewed_commits', 'idle'))
        ->and(loopCaseStatus($behind)['counts']['newCommits'])->toBe(1)
        ->and($key($held))->toBe($is('deep_waiting', 'work', at: '2030-01-01T00:00:00+00:00'));
});

it('names why a fix that is due does not start', function (): void {
    addressFinding($this->review, 'must_fix');
    $status = fn (Closure $change): array => array_values(array_intersect_key(loopCaseStatus($change), ['key' => 0, 'reason' => 0]));
    $thread = fn (array $facts) => fn () => $this->thread->fresh()->update($facts);

    expect($status(fn () => null))->toBe(['fixing', null])
        ->and($status($thread(['status' => 'closed'])))->toBe(['blocked', 'The thread is closed'])
        ->and($status($thread(['owner_side' => ThreadOwnerSide::Device])))->toBe(['blocked', 'The thread runs on a computer'])
        ->and($status($thread(['queue_paused_reason' => 'stopped'])))->toBe(['blocked', 'The queue is paused'])
        ->and($status($thread(['blocked_reason' => ThreadBlockReason::AccountExpired])))->toBe(['blocked', 'Waits for a Claude account'])
        ->and($status($thread(['blocked_reason' => ThreadBlockReason::ServerUnreachable])))->toBe(['blocked', 'The server of its sandbox does not answer'])
        ->and($status($thread(['blocked_reason' => ThreadBlockReason::CredentialExposure])))->toBe(['blocked', 'Yak cannot push'])
        ->and($status($thread(['open_questions' => ['Which format?']])))->toBe(['blocked', 'The thread waits for an answer'])
        ->and($status(function (): void {
            $asked = addressFinding($this->review, 'should_fix', ['is_question' => true]);
            loopCaseCard($this->thread->fresh(), ["finding:{$asked->id}"]);
            $this->thread->fresh()->update(['open_questions' => ['Which format?']]);
        }))->toBe(['needs_you', null])
        ->and($status(fn () => PendingSteeringMessage::create(['root_task_id' => $this->thread->headTask()->rootTask()->id, 'mode' => 'queue', 'text' => 'Rename it', 'source' => 'thread', 'uuid' => (string) Str::uuid()])))->toBe(['fixing', 'After your message'])
        ->and($status(fn () => app()->instance(QueuedMessageRunner::class, Mockery::mock(QueuedMessageRunner::class, ['isFree' => false]))))->toBe(['fixing', null]);
    app()->forgetInstance(QueuedMessageRunner::class);

    $running = fn () => loopCaseTurn($this->thread->fresh(), 'running');
    expect($status($running))->toBe(['fixing', null])
        ->and(loopCaseStatus($running)['tone'])->toBe('work')
        ->and($status(fn () => [$running(), PrReviewFinding::query()->update(['resolution_status' => 'fixed'])]))->toBe(['ready', null])
        ->and($status(fn () => [$running(), loopCaseRow()->forceFill(['pull_request_opened_by_yak' => false, 'pull_request_head_moved_at' => null])->save()]))->toBe(['blocked', null]);

    $backlog = fn () => loopCaseRow()->forceFill(['pull_request_opened_by_yak' => false, 'pull_request_head_moved_at' => null])->save();
    expect($status($backlog))->toBe(['blocked', null])
        ->and($status(fn () => [$backlog(), loopCaseRow()->update(['review_acted_at' => now()])]))->toBe(['fixing', null])
        ->and($status(fn () => loopCaseRow()->update(['review_stopped_for' => 'person'])))->toBe(['blocked', 'Stopped by a person']);
});

it('says paused or failed with the review, and stops with what it gave up on', function (): void {
    $finding = addressFinding($this->review, 'must_fix');
    $fail = fn (ReviewFailureKind $kind) => loopCaseReviewTask(TaskStatus::Failed, ['failure_kind' => $kind, 'resets_at' => now()->addHour()]);
    $stop = fn (string $reason, int $rounds = 8) => loopCaseRow()->update(['review_stopped_for' => $reason, 'review_rounds' => $rounds]);

    expect(loopCaseStatus(fn () => $fail(ReviewFailureKind::UsageLimit)))->toMatchArray(['key' => 'paused', 'tone' => 'you', 'at' => now()->addHour()->toIso8601String()])
        ->and(loopCaseStatus(fn () => $fail(ReviewFailureKind::Timeout)))->toMatchArray(['key' => 'failed', 'tone' => 'you'])
        // A person asked again, and the review was skipped since.
        ->and(loopCaseStatus(fn () => [$fail(ReviewFailureKind::Timeout), loopCaseRow()->update(['review_acted_at' => now()->addMinute()]), PrReviewSkip::factory()->create(['pr_url' => LOOP_CASE_URL, 'head_sha' => LOOP_CASE_SHA, 'skipped_at' => now()->addMinutes(2)])])['key'])->toBe('failed');

    foreach (['rounds', 'no_push', 'failed'] as $reason) {
        expect(loopCaseStatus(fn () => $stop($reason)))->toMatchArray(['key' => 'needs_you', 'tone' => 'you', 'stop' => ['reason' => $reason, 'count' => 1, 'rounds' => 8]]);
    }

    expect(loopCaseStatus(fn () => $stop('rounds'))['counts']['stuck'])->toBe(1)
        ->and(loopCaseStatus(function () use ($finding, $stop): void {
            loopCaseReturned($this->thread, $finding);
            $stop('returned', 2);
        }))->toMatchArray(['key' => 'needs_you', 'stop' => ['reason' => 'returned', 'count' => 1, 'rounds' => 2]]);

    // A review of the whole pull request replaced the one before it, and the number counts both.
    expect(loopCaseStatus(fn () => [$this->review->fresh()->update(['dismissed_at' => now()]), addressReview(214)])['counts']['round'])->toBe(2);

    // A problem counts once, and what a running turn has taken up does not count.
    $again = addressFinding($this->review, 'must_fix', ['repeats_finding_id' => $finding->id]);
    $other = addressFinding($this->review, 'must_fix');
    $stop('rounds');
    expect(loopCaseStatus()['stop']['count'])->toBe(2);
    $run = loopCaseTurn($this->thread, 'running');
    loopCasePlan($this->thread, "finding:{$again->id}", 'fixing', ['task_run_id' => $run->id]);
    expect(loopCaseStatus()['stop']['count'])->toBe(1);
    loopCasePlan($this->thread, "finding:{$other->id}", 'fixing', ['task_run_id' => $run->id]);
    expect(loopCaseStatus()['key'])->toBe('fixing');
});

it('counts questions, stuck items, replies and settled items, and asks for a person', function (): void {
    $asked = addressFinding($this->review, 'should_fix', ['is_question' => true]);
    $held = addressFinding($this->review, 'must_fix');
    $heldKey = "finding:{$held->id}";
    $card = fn () => loopCaseCard($this->thread, ["finding:{$asked->id}"]);
    $plan = fn (string $status, array $attributes = []) => loopCasePlan($this->thread, $heldKey, $status, $attributes);

    $both = loopCaseStatus(fn () => [$plan('held'), $card()]);
    expect($both)->toMatchArray(['key' => 'needs_you', 'tone' => 'you', 'hasOpenQuestion' => true])
        ->and($both['counts'])->toMatchArray(['questions' => 1, 'stuck' => 1, 'done' => 1, 'total' => 1, 'round' => 1]);

    $stuck = fn (Closure $settle): int => loopCaseStatus(fn () => [$plan('held'), $settle()])['counts']['stuck'];
    expect($stuck(fn () => $plan('wont_fix')))->toBe(0)
        ->and($stuck(fn () => $held->fresh()->update(['resolution_status' => 'fixed'])))->toBe(0)
        ->and($stuck(fn () => ReviewAddressItem::query()->update(['taken_off_by_user_id' => $this->jane->id])))->toBe(0)
        ->and(loopCaseStatus(fn () => loopCasePlan($this->thread, $heldKey, 'held', ['severity' => 'consider']))['counts']['stuck'])->toBe(0)
        ->and(loopCaseStatus(fn () => $plan('asking'))['counts']['done'])->toBe(0);

    // A teammate item counts once, a finding of another pull request never, a finding that is closed never.
    $questions = fn (array $keys, ?Closure $before = null): int => loopCaseStatus(fn () => [$before?->__invoke(), loopCaseCard($this->thread, $keys)])['counts']['questions'];
    $elsewhere = addressFinding(addressReview(215), 'must_fix');
    expect($questions(['thread:9', "finding:{$elsewhere->id}"], fn () => [loopCasePlan($this->thread, 'thread:9', 'asking'), loopCasePlan($this->thread, 'thread:9', 'asking')]))->toBe(1)
        ->and($questions([$heldKey], fn () => $held->fresh()->update(['resolution_status' => 'fixed'])))->toBe(0);

    // A finding that raises an asked one again waits for the same answer.
    $second = addressFinding($this->review, 'must_fix', ['repeats_finding_id' => $asked->id]);
    $held->delete();
    $card();
    loopCaseRow()->update(['review_stopped_for' => 'rounds', 'review_rounds' => 8]);
    expect(loopCaseStatus())->toMatchArray(['key' => 'needs_you', 'stop' => null])
        ->and(loopCaseStatus()['counts'])->toMatchArray(['questions' => 1, 'stuck' => 0]);
});

it('counts only a reply that a person can post, and names who it is to', function (): void {
    User::factory()->create(['name' => 'Priya Shah', 'github_login' => 'Priya-Shah']);
    loopCaseFacts([]);
    $reply = fn (string $status, string $replyStatus = 'ready', array $attributes = []) => loopCasePlan($this->thread, 'thread:9', $status, ['kind' => 'teammate_thread', 'source' => 'teammate', 'author_login' => 'priya-shah', 'reply_status' => $replyStatus, 'reply_body' => 'It stays.', ...$attributes]);

    $declined = loopCaseStatus(fn () => $reply('wont_fix'));
    expect($declined)->toMatchArray(['key' => 'reply', 'tone' => 'you'])
        ->and($declined['counts']['replies'])->toBe(1)
        ->and($declined['people'])->toMatchArray(['replyTo' => ['Priya'], 'isDecline' => true])
        ->and(loopCaseStatus(fn () => $reply('wont_fix', 'failed'))['people']['isDecline'])->toBeFalse()
        ->and(loopCaseStatus(fn () => $reply('fixed'))['people']['isDecline'])->toBeFalse()
        ->and(loopCaseStatus(fn () => $reply('fixed', 'posted'))['key'])->toBe('ready')
        ->and(loopCaseStatus(fn () => $reply('wont_fix', attributes: ['taken_off_by_user_id' => $this->jane->id]))['key'])->toBe('ready')
        // Yak's own reply posts by itself.
        ->and(loopCaseStatus(fn () => loopCasePlan($this->thread, 'finding:1', 'handled', ['reply_status' => 'ready', 'reply_body' => 'Fixed.']))['counts']['replies'])->toBe(0);
});

it('names what stands before the merge, the thing to act on first', function (): void {
    $blockers = fn (array $facts, ?Closure $more = null): array => loopCaseStatus(fn () => [loopCaseFacts($facts), $more?->__invoke()]);
    $kinds = fn (array $facts): array => array_column($blockers($facts)['blockers'], 'kind');

    expect($blockers([]))->toMatchArray(['key' => 'ready', 'tone' => 'good', 'blockers' => []])
        ->and($blockers(['ci_status' => 'failing']))->toMatchArray(['key' => 'reviewed', 'tone' => 'you', 'blockers' => [['kind' => 'checks', 'name' => null]]])
        ->and($blockers(['ci_status' => 'failing', 'ci_checks' => [['name' => ReviewWording::CHECK_NAME, 'state' => 'failing']]])['blockers'])->toBe([['kind' => 'checks', 'name' => null]])
        ->and($blockers(['ci_status' => 'failing', 'ci_checks' => [
            ['name' => 'tests', 'state' => 'failing', 'url' => 'https://github.com/acme/app/actions/runs/1/job/2'],
            ['name' => 'lint', 'state' => 'passing'], ['name' => ReviewWording::CHECK_NAME, 'state' => 'failing'], ['name' => 'phpstan', 'state' => 'failing'],
        ]])['blockers'])->toBe([['kind' => 'checks', 'name' => 'tests', 'url' => 'https://github.com/acme/app/actions/runs/1/job/2'], ['kind' => 'checks', 'name' => 'phpstan', 'url' => LOOP_CASE_URL . '/checks']])
        ->and($blockers(['ci_status' => 'running']))->toMatchArray(['tone' => 'idle', 'blockers' => [['kind' => 'checks_running', 'name' => null]]])
        ->and($kinds(['ci_status' => 'running', 'pull_request_mergeable_state' => 'dirty']))->toBe(['conflict', 'checks_running'])
        ->and($kinds(['ci_status' => 'running', 'pull_request_review_decision' => 'review_required']))->toBe(['approval', 'checks_running'])
        ->and($kinds(['ci_status' => null, 'pull_request_mergeable_state' => 'blocked', 'base_has_required_checks' => true]))->toBe(['checks_running'])
        ->and($kinds(['pull_request_mergeable_state' => 'blocked']))->toBe(['github'])
        ->and($kinds(['pull_request_mergeable_state' => 'blocked', 'pull_request_review_decision' => null]))->toBe(['approval'])
        ->and($kinds(['pull_request_mergeable_state' => 'blocked', 'pull_request_review_decision' => null, 'ci_status' => 'failing']))->toBe(['checks'])
        ->and($kinds(['pull_request_mergeable_state' => 'behind']))->toBe(['behind'])
        ->and($kinds(['pull_request_is_draft' => true, 'pull_request_review_decision' => 'review_required']))->toBe(['draft', 'approval'])
        ->and($kinds(['ci_status' => 'failing', 'pull_request_mergeable_state' => 'dirty', 'pull_request_is_draft' => true, 'pull_request_requested_reviewers' => ['priya'], 'pull_request_review_decision' => 'review_required']))->toBe(['checks', 'conflict', 'draft', 'teammate']);

    $teammate = fn (string $state, bool $hasOpenThread = false, array $asked = []): array => $blockers(
        ['pull_request_reviews' => ['priya' => ['state' => $state]], 'pull_request_requested_reviewers' => $asked],
        fn () => $hasOpenThread ? PrTeammateReviewThread::factory()->create(['pr_url' => LOOP_CASE_URL, 'author_login' => 'priya']) : null,
    )['blockers'];
    $priya = [['kind' => 'teammate', 'name' => 'priya']];

    expect($teammate('changes_requested'))->toBe($priya)
        ->and($teammate('commented', true))->toBe($priya)
        ->and($teammate('commented'))->toBe([])
        ->and($teammate('approved', true))->toBe([])
        ->and($teammate('approved', asked: ['priya']))->toBe($priya)
        ->and($blockers(['pull_request_requested_reviewers' => ['priya']])['tone'])->toBe('idle');
});

it('is not held back by a finding that Yak or a person settled, only by one nobody works on', function (): void {
    $finding = addressFinding($this->review, 'should_fix', ['resolution_status' => 'still_outstanding']);
    $nit = addressFinding($this->review, 'consider');
    loopCaseFacts([]);
    YakTask::query()->where('thread_id', $this->thread->id)->update(['targets_external_pr' => true]);
    $plan = fn (string $status, array $attributes = []) => loopCasePlan($this->thread, "finding:{$finding->id}", $status, $attributes);
    $open = [['kind' => 'findings', 'name' => null]];

    expect(loopCaseStatus())->toMatchArray(['key' => 'reviewed', 'tone' => 'idle', 'blockers' => $open])
        ->and(loopCaseStatus(fn () => $plan('fixed'))['blockers'])->toBe($open)
        ->and(loopCaseStatus(fn () => $plan('handled'))['key'])->toBe('ready')
        ->and(loopCaseStatus(fn () => $plan('queued', ['taken_off_by_user_id' => $this->jane->id]))['key'])->toBe('ready')
        ->and(loopCaseStatus(fn () => [$finding->fresh()->delete(), loopCasePlan($this->thread, "finding:{$nit->id}", 'handled')])['key'])->toBe('ready');
});

it('asks for a reviewer only when somebody else who can see the thread could review', function (): void {
    loopCaseFacts(['pull_request_mergeable_state' => 'blocked', 'pull_request_review_decision' => 'review_required', 'pull_request_required_approvals' => 1]);
    $people = fn (?Closure $change = null): array => loopCaseStatus($change)['people'];

    expect($people())->toMatchArray(['canAssign' => false, 'approvalsNeeded' => 1, 'isAsked' => false, 'askedAt' => null]);

    $priya = User::factory()->create(['name' => 'Priya Shah', 'github_login' => 'Priya-Shah']);

    expect($people()['canAssign'])->toBeTrue()
        ->and($people(fn () => loopCaseRow()->update(['pull_request_author_login' => 'priya-shah']))['canAssign'])->toBeFalse()
        ->and($people(fn () => $priya->fresh()->update(['github_login' => null]))['canAssign'])->toBeFalse()
        ->and($people(fn () => $this->thread->fresh()->update(['visibility' => 'private']))['canAssign'])->toBeFalse()
        ->and($people(fn () => loopCaseFacts(['pull_request_mergeable_state' => 'dirty']))['canAssign'])->toBeFalse()
        ->and($people(fn () => loopCaseFacts(['pull_request_mergeable_state' => 'clean']))['canAssign'])->toBeTrue();

    app(PullRequestFacts::class)->recordReviewRequest('acme/app', 214, 'Priya-Shah', true);
    $asked = loopCaseStatus();
    expect($asked)->toMatchArray(['key' => 'reviewed', 'tone' => 'idle', 'blockers' => [['kind' => 'teammate', 'name' => 'Priya']]])
        ->and($asked['people'])->toMatchArray(['isAsked' => true, 'askedAt' => now()->toIso8601String()]);

    app(PullRequestFacts::class)->recordReview(['user' => ['login' => 'Priya-Shah'], 'state' => 'approved', 'commit_id' => 'a41c9e2'], 'submitted', 'acme/app', 214);
    loopCaseFacts(['pull_request_mergeable_state' => 'clean', 'pull_request_review_decision' => 'approved']);

    expect(loopCaseStatus())->toMatchArray(['key' => 'ready', 'tone' => 'good'])
        ->and($people())->toMatchArray(['approvedBy' => ['Priya'], 'isAsked' => false, 'canAssign' => false]);
});

it('names the fix of a failed check in another thread, linked only for a viewer who can open it, in the same queries for any number of checks', function (): void {
    $fix = YakTask::factory()->running()->create(['repo' => 'acme/app', 'source' => 'ci-failure', 'thread_id' => Thread::factory()->create(['repo' => 'acme/app'])]);
    foreach (['audit', 'shard'] as $job) {
        CiFailureClaim::factory()->create(['repo' => 'acme/app', 'job_name' => $job, 'yak_task_id' => $fix->id]);
    }
    $checks = fn (array $names) => loopCaseFacts(['ci_status' => 'failing', 'ci_checks' => array_map(fn (string $name): array => ['name' => $name, 'state' => 'failing', 'testClasses' => []], $names)]);
    $checks(['audit']);
    $this->actingAs($this->jane);
    $shown = fn (): ?array => loopCaseStatus()['blockers'][0]['fix'] ?? null;
    $queries = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        ReviewStatusData::for(loopCaseRow());

        return count(DB::getQueryLog());
    };

    expect($shown())->toMatchArray(['state' => 'working', 'number' => null, 'isAwaited' => false])
        ->and($shown()['url'])->toContain($fix->thread->public_id);

    $one = $queries();
    $checks(['audit', 'shard']);
    expect($queries())->toBe($one);

    $fix->thread->update(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id]);
    expect($shown())->toMatchArray(['state' => 'working', 'url' => null]);

    $fix->update(['pr_url' => 'https://github.com/acme/app/pull/9', 'pr_number' => 9]);
    expect($shown())->toMatchArray(['state' => 'open', 'number' => 9, 'url' => 'https://github.com/acme/app/pull/9'])
        ->and(loopCaseStatus()['tone'])->toBe('you');

    loopCaseRow()->forceFill(['waiting_on_default_branch_at' => now(), 'awaited_fix_task_ids' => [$fix->id]])->save();
    $fix->update(['pr_merged_at' => now()]);
    expect($shown())->toMatchArray(['state' => 'merged', 'isAwaited' => true])
        ->and(loopCaseStatus()['tone'])->toBe('work');
});

it('has one status for every thread that holds the pull request, that of the thread that works on it', function (): void {
    YakTask::query()->where('mode', '!=', 'review')->update(['pr_url' => null]);
    $finding = addressFinding($this->review, 'must_fix');
    $other = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app']), 214);
    $child = addressPullRequest(Thread::factory()->create(['repo' => 'acme/app', 'parent_thread_id' => $this->thread->id, 'root_thread_id' => $this->thread->id]), 214);
    $in = fn (ThreadRepository $row): array => array_values(array_intersect_key(ReviewStatusData::for($row->fresh()), ['key' => 0, 'reason' => 0]));

    expect($in($other))->toBe(['fixing', 'In another thread'])
        ->and($in($child))->toBe(['fixing', null])
        ->and(app(ReviewLoop::class)->isActive($other->thread))->toBeFalse();

    // A fix that is due keeps an open question beside it.
    $asking = loopCaseStatus(function (): void {
        $asked = addressFinding($this->review, 'should_fix', ['is_question' => true]);
        loopCaseCard($this->thread, ["finding:{$asked->id}"]);
    });
    expect($asking)->toMatchArray(['key' => 'fixing', 'hasOpenQuestion' => true])
        ->and($asking['counts'])->toMatchArray(['questions' => 1, 'toFix' => 1, 'total' => 1]);

    // A stopped review reads the same in another thread, and a thread of the same family sees no other thread.
    foreach (['usage_limit' => 'paused', 'timeout' => 'failed'] as $kind => $key) {
        loopCaseProbe(function () use ($kind, $key, $in, $other, $child): void {
            loopCaseReviewTask(TaskStatus::Failed, ['failure_kind' => $kind, 'resets_at' => now()->addHour()]);

            expect($in($other))->toBe([$key, 'In another thread'])
                ->and($in($child))->toBe([$key, null]);
        });
    }

    loopCaseProbe(function () use ($in, $other): void {
        $this->thread->fresh()->update(['open_questions' => ['Which format?']]);

        expect($in(loopCaseRow()))->toBe(['blocked', 'The thread waits for an answer'])
            ->and($in($other))->toBe(['blocked', 'In another thread'])
            ->and(ReviewStatusData::for($other->fresh())['counts']['toFix'])->toBe(1);
    });

    // Every thread lists what a teammate wrote; only the owner waits for the next review.
    loopCaseProbe(function () use ($finding, $other): void {
        $finding->fresh()->delete();
        PrTeammateReviewThread::factory()->create(['pr_url' => LOOP_CASE_URL, 'repo' => 'acme/app', 'pr_number' => 214, 'author_github_id' => 7001, 'author_permitted' => true]);

        foreach ([$this->thread, $other->thread] as $holder) {
            expect(array_column(ThreadReviewsData::for($holder, $this->jane)['tabs'][0]['items'], 'source'))->toBe(['teammate']);
        }

        PrTeammateReviewThread::query()->delete();
        ThreadRepository::query()->update(['pull_request_head_sha' => str_repeat('b', 40), 'pull_request_head_moved_at' => now()->subHour()]);

        expect(app(ReviewLoop::class)->isActive($this->thread))->toBeTrue()
            ->and(app(ReviewLoop::class)->isActive($other->thread))->toBeFalse();
    });

    $finding->update(['resolution_status' => 'fixed']);
    loopCaseFacts(['pull_request_review_decision' => 'review_required']);
    expect($in($other))->toBe(['reviewed', null])
        ->and(ReviewStatusData::for($other->fresh())['blockers'])->toBe([['kind' => 'approval', 'name' => null]]);

    loopCaseFacts([]);
    expect($in($other))->toBe(['ready', null]);
});

it('puts one status on the pull request and its tab, and offers a review again', function (): void {
    addressFinding($this->review, 'must_fix');
    YakTask::query()->where('thread_id', $this->thread->id)->update(['pr_number' => null]);
    loopCaseRow()->update(['role' => 'primary']);
    Repository::query()->update(['github_visibility' => 'private']);

    $reviews = ThreadReviewsData::for($this->thread, $this->jane);

    expect($reviews['pullRequests'][0]['status']['key'])->toBe('fixing')
        ->and($reviews['tabs'][0]['status'])->toBe($reviews['pullRequests'][0]['status'])
        ->and($reviews['pullRequests'][0]['canRequestReview'])->toBeTrue();
});

it('words the check without a failure, counts or times, and passes it only for a clean review', function (): void {
    $checks = ['reviewing' => ['in_progress', null], 'fixing' => ['in_progress', null], 'ready' => ['completed', 'success'], 'reviewed' => ['completed', 'success'],
        'needs_you' => ['completed', 'neutral'], 'reply' => ['completed', 'neutral'], 'blocked' => ['completed', 'neutral'], 'failed' => ['completed', 'neutral'], 'paused' => ['completed', 'neutral']];

    foreach ($checks as $key => [$status, $conclusion]) {
        $check = ReviewWording::checkFor($key);
        expect($check)->toMatchArray(['status' => $status, 'conclusion' => $conclusion])
            ->and($check['title'] . $check['summary'])->not->toMatch('/\d/');
    }

    expect(ReviewWording::checkFor('reviewed', false)['conclusion'])->toBe('neutral')
        ->and(ReviewWording::checkFor('ready', true)['conclusion'])->toBe('success');
});

it('says exactly who is waited for, with nobody and no question where there is none', function (): void {
    $nobody = ['approvedBy' => [], 'isAsked' => false, 'askedAt' => null, 'approvalsNeeded' => null, 'canAssign' => false, 'replyTo' => [], 'isDecline' => false];
    loopCaseFacts([]);
    $status = loopCaseStatus(fn () => [PrReview::query()->delete(), loopCaseRow()->update(['pull_request_state' => 'merged'])]);

    expect($status['people'])->toBe($nobody)
        ->and($status['hasOpenQuestion'])->toBeFalse()
        ->and($status['counts'])->toMatchArray(['round' => 0, 'newCommits' => 0])
        ->and(loopCaseStatus()['hasOpenQuestion'])->toBeFalse()
        ->and(loopCaseStatus()['counts']['newCommits'])->toBe(0)
        ->and(loopCaseStatus(fn () => PrReview::query()->delete()))->toMatchArray(['key' => 'not_reviewed', 'hasOpenQuestion' => false]);

    // A reply that failed to post still waits for a person.
    expect(loopCaseStatus(fn () => loopCasePlan($this->thread, 'thread:8', 'fixed', ['kind' => 'teammate_thread', 'source' => 'teammate', 'author_login' => 'sam', 'reply_status' => 'failed', 'reply_body' => 'Done.']))['counts']['replies'])->toBe(1);

    $reply = fn (string $login) => loopCasePlan($this->thread, "thread:{$login}", 'wont_fix', ['kind' => 'teammate_thread', 'source' => 'teammate', 'author_login' => $login, 'reply_status' => 'ready', 'reply_body' => 'It stays.']);
    User::factory()->create(['name' => 'Priya Shah', 'github_login' => 'priya-shah']);
    User::factory()->create(['name' => ' Priya Rao', 'github_login' => 'Priya-Rao']);

    expect(loopCaseStatus(fn () => [$reply('priya-shah'), $reply('PRIYA-RAO')])['people'])->toBe([...$nobody, 'replyTo' => ['Priya'], 'isDecline' => true])
        ->and(ReviewStatusData::names(['PRIYA-RAO', 'sam']))->toBe(['PRIYA-RAO' => 'Priya', 'sam' => 'sam']);

    $teammates = ['pull_request_reviews' => ['ana' => ['state' => 'commented'], 'zed' => ['state' => 'approved']]];
    expect(loopCaseStatus(fn () => loopCaseFacts($teammates))['people'])->toBe([...$nobody, 'approvedBy' => ['zed']]);
});

it('asks a person for every blocker that is theirs to act on', function (string $kind, array $facts, string $tone): void {
    $status = loopCaseStatus(fn () => loopCaseFacts($facts));

    expect($status['blockers'])->toBe([['kind' => $kind, 'name' => null]])
        ->and($status['tone'])->toBe($tone);
})->with([
    'checks' => ['checks', ['ci_status' => 'failing'], 'you'],
    'conflict' => ['conflict', ['pull_request_mergeable_state' => 'dirty'], 'you'],
    'draft' => ['draft', ['pull_request_is_draft' => true], 'you'],
    'approval' => ['approval', ['pull_request_review_decision' => 'review_required'], 'you'],
    'behind' => ['behind', ['pull_request_mergeable_state' => 'behind'], 'you'],
    'a rule of GitHub' => ['github', ['pull_request_mergeable_state' => 'blocked'], 'you'],
    'a required check that does not block yet' => ['github', ['pull_request_mergeable_state' => 'blocked', 'base_has_required_checks' => true], 'you'],
    'running checks' => ['checks_running', ['ci_status' => 'running'], 'idle'],
]);

it('waits for required checks only while GitHub blocks the merge', function (): void {
    expect(loopCaseStatus(fn () => loopCaseFacts(['ci_status' => null, 'base_has_required_checks' => true]))['blockers'])->toBe([]);
});

it('names a teammate blocker and open findings', function (): void {
    addressFinding($this->review, 'should_fix', ['resolution_status' => 'still_outstanding']);
    YakTask::query()->where('thread_id', $this->thread->id)->update(['targets_external_pr' => true]);

    expect(loopCaseStatus(fn () => loopCaseFacts(['pull_request_requested_reviewers' => ['priya']]))['blockers'])
        ->toBe([['kind' => 'teammate', 'name' => 'priya'], ['kind' => 'findings', 'name' => null]]);
});

it('counts every settled item of the last turn, and of the turn that runs', function (): void {
    loopCaseRow()->update(['review_stopped_for' => 'person']);
    $last = loopCaseTurn($this->thread);
    foreach (['fixed', 'handled', 'skipped', 'wont_fix', 'held'] as $number => $status) {
        loopCasePlan($this->thread, 'finding:' . (9100 + $number), $status, ['task_run_id' => $last->id]);
    }

    expect(loopCaseStatus()['counts'])->toMatchArray(['done' => 5, 'total' => 5]);

    $current = loopCaseTurn($this->thread);
    loopCasePlan($this->thread, 'finding:9200', 'queued', ['task_run_id' => $current->id]);
    loopCaseRow()->update(['review_fix_run_id' => $last->id]);

    expect(loopCaseStatus()['counts'])->toMatchArray(['done' => 5, 'total' => 5]);
});

it('counts the plan of the running turn, and what a person pressed once beside the rest', function (): void {
    addressFinding($this->review, 'must_fix');
    $key = 'finding:' . PrReviewFinding::query()->value('id');
    $press = fn () => loopCasePlan($this->thread, $key, 'queued', ['request' => 'fix', 'task_run_id' => null]);

    expect(loopCaseStatus($press)['counts']['total'])->toBe(1)
        ->and(loopCaseStatus(fn () => [addressFinding($this->review, 'must_fix'), $press()])['counts']['total'])->toBe(2);

    $running = loopCaseStatus(function () use ($key): void {
        $run = loopCaseTurn($this->thread, 'running');
        loopCasePlan($this->thread, $key, 'fixed', ['task_run_id' => $run->id]);
        loopCasePlan($this->thread, 'finding:9300', 'fixing', ['task_run_id' => $run->id]);
    });

    expect($running['key'])->toBe('fixing')
        ->and($running['counts'])->toMatchArray(['done' => 1, 'total' => 2, 'retries' => 0]);
});

it('counts the earlier fix of an item that the next turn takes', function (): void {
    $finding = addressFinding($this->review, 'must_fix');
    loopCaseReturned($this->thread, $finding, 1);

    expect(loopCaseStatus()['counts'])->toMatchArray(['done' => 0, 'total' => 1, 'retries' => 1]);
});

it('keeps the counts of the plan in a status that fixes nothing', function (): void {
    addressFinding($this->review, 'must_fix');
    loopCasePlan($this->thread, 'finding:9100', 'handled');
    $this->thread->update(['queue_paused_reason' => 'stopped']);

    expect(loopCaseStatus())->toMatchArray(['key' => 'blocked'])
        ->and(loopCaseStatus()['counts'])->toMatchArray(['done' => 1, 'total' => 1]);
});

it('keeps a stop by a person or a usage limit while the running turn holds every item', function (string $reason, string $key): void {
    $finding = addressFinding($this->review, 'must_fix');
    addressFinding($this->review, 'consider');
    loopCaseRow()->update(['review_stopped_for' => $reason]);

    expect(loopCaseStatus()['counts']['toFix'])->toBe(2);

    $run = loopCaseTurn($this->thread, 'running');
    loopCasePlan($this->thread, "finding:{$finding->id}", 'fixing', ['task_run_id' => $run->id]);

    expect(loopCaseStatus()['key'])->toBe($key);
})->with([['person', 'blocked'], ['usage_limit', 'paused']]);

it('counts in a stop for returned findings only those, and in a stop for rounds all of them', function (): void {
    loopCaseReturned($this->thread, addressFinding($this->review, 'must_fix'));
    addressFinding($this->review, 'should_fix');
    $count = function (string $reason): int {
        loopCaseRow()->update(['review_stopped_for' => $reason, 'review_rounds' => ReviewLoop::MAX_ROUNDS]);

        return loopCaseStatus()['stop']['count'];
    };

    expect($count('returned'))->toBe(1)
        ->and($count('rounds'))->toBe(2);
});

it('offers the start of a review on an older pull request instead of saying that Yak reviews', function (): void {
    loopCaseRow()->forceFill(['pull_request_opened_by_yak' => false, 'pull_request_head_moved_at' => null, 'pull_request_head_sha' => str_repeat('b', 40)])->save();
    TaskRun::query()->delete();

    expect(app(ReviewLoop::class)->nextStep(loopCaseRow())['step'])->toBe('review')
        ->and(loopCaseStatus()['key'])->toBe('unreviewed_commits');
});

it('asks a person for one open question, and counts an asked finding once', function (): void {
    $asked = addressFinding($this->review, 'should_fix', ['is_question' => true]);
    loopCaseCard($this->thread, ["finding:{$asked->id}"]);
    loopCasePlan($this->thread, "finding:{$asked->id}", 'asking');

    expect(loopCaseStatus())->toMatchArray(['key' => 'needs_you', 'hasOpenQuestion' => true])
        ->and(loopCaseStatus()['counts'])->toMatchArray(['questions' => 1, 'stuck' => 0]);
});

it('asks nobody to review when the owner of the thread is the only one left', function (): void {
    loopCaseFacts(['pull_request_mergeable_state' => 'blocked', 'pull_request_review_decision' => 'review_required']);
    $priya = User::factory()->create(['github_login' => 'priya-shah']);
    $this->jane->update(['github_login' => 'Jane-Doe']);
    $this->thread->update(['owner_user_id' => $priya->id]);
    loopCaseRow()->update(['pull_request_author_login' => 'JANE-DOE']);

    expect(loopCaseStatus()['people']['canAssign'])->toBeFalse()
        // Written by somebody outside Yak, so Jane can be asked.
        ->and(loopCaseStatus(fn () => loopCaseRow()->update(['pull_request_author_login' => 'octocat']))['people']['canAssign'])->toBeTrue();
});

it('asks a person for one item whose fix did not work', function (): void {
    loopCasePlan($this->thread, 'thread:9', 'held', ['kind' => 'teammate_thread', 'source' => 'teammate']);

    expect(loopCaseStatus())->toMatchArray(['key' => 'needs_you'])
        ->and(loopCaseStatus()['counts'])->toMatchArray(['questions' => 0, 'stuck' => 1]);
});
