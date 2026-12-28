<?php

use App\Enums\ReviewFailureKind;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Enums\TeleportState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Http\Resources\Redesign\ThreadOpenQuestionsData;
use App\Http\Resources\ReviewStatusData;
use App\Models\PrReviewFinding;
use App\Models\PrTeammateReview;
use App\Models\ReviewAddressItem;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\Widgets\WidgetFingerprint;
use App\Services\Threads\NeedsYouCount;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewWork;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane, 'review' => $this->review] = addressScenario();
    $this->url = 'https://github.com/acme/app/pull/214';
    $this->row = ThreadRepository::query()->where('pull_request_url', $this->url)->sole();
});

/** @return array{0: array<int, string>, 1: int} what is left by row id, and how many queries it took */
function reviewWorkOf(ThreadRepository ...$rows): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();
    $work = ReviewWork::for(new Collection(array_map(fn (ThreadRepository $row): ThreadRepository => $row->fresh(), $rows)));

    return [$work, count(DB::getQueryLog()) - count($rows)];
}

it('asks nothing more about a pull request that a teammate only commented on', function (): void {
    [, $queries] = reviewWorkOf($this->row);
    PrTeammateReview::factory()->create(['pr_url' => $this->url, 'repo' => 'acme/app', 'pr_number' => 214, 'state' => 'commented', 'author_login' => 'priya']);

    expect(reviewWorkOf($this->row))->toBe([[], $queries]);
});

it('waits for a deep review on hold, also on an older pull request that Yak did not open', function (): void {
    $this->review->update(['deep_review' => ['status' => 'pending', 'held' => ['account' => 'Team', 'percent' => 91, 'until' => now()->addHour()->toIso8601String()]]]);
    $this->row->forceFill(['pull_request_opened_by_yak' => false, 'pull_request_head_moved_at' => null, 'review_rounds' => null, 'review_acted_at' => null])->save();

    expect(ReviewLoop::isHeldBacklog($this->row->fresh()))->toBeTrue()
        ->and(ReviewStatusData::for($this->row->fresh())['key'])->toBe('deep_waiting')
        ->and(reviewWorkOf($this->row)[0])->toBe([$this->row->id => 'reviewing']);
});

it('reports no review while the branch only waits for the update with a merged fix', function (): void {
    $fix = YakTask::factory()->create(['repo' => 'acme/app', 'source' => 'ci-failure', 'pr_url' => 'https://github.com/acme/app/pull/9', 'pr_merged_at' => now()]);
    PrTeammateReview::factory()->create(['pr_url' => $this->url, 'repo' => 'acme/app', 'pr_number' => 214, 'state' => 'changes_requested', 'author_login' => 'priya']);
    addressFinding($this->review, 'consider');
    $this->row->forceFill(['ci_status' => 'failing', 'ci_checks' => [['name' => 'audit', 'state' => 'failing', 'testClasses' => []]], 'waiting_on_default_branch_at' => now(), 'awaited_fix_task_ids' => [$fix->id], 'review_stopped_for' => 'person'])->save();

    expect(ReviewStatusData::for($this->row->fresh()))->toMatchArray(['key' => 'reviewed', 'tone' => 'work'])
        ->and(reviewWorkOf($this->row)[0])->toBe([]);
});

it('reads the thread that owns the pull request when an older thread holds it too', function (): void {
    $older = $this->row;
    $older->thread->update(['status' => ThreadStatus::Closed]);
    $older->update(['review_stopped_for' => 'person']);
    $owner = Thread::factory()->create(['repo' => 'acme/app', 'created_by_user_id' => $this->jane->id, 'started_from_pull_request' => 214]);
    YakTask::factory()->create(['thread_id' => $owner->id, 'repo' => 'acme/app', 'pr_url' => $this->url]);
    $owned = addressPullRequest($owner, 214);
    $owned->update(['review_fix_run_id' => 1]);

    expect(reviewWorkOf($older, $owned)[0])->toBe([$older->id => 'reviewing', $owned->id => 'reviewing']);

    $owned->update(['review_fix_run_id' => null]);
    addressFinding($this->review);

    expect(reviewWorkOf($owned)[0])->toBe([$owned->id => 'fixing']);
});

it('is not read for the badge count, the widgets and the open questions, which show no state', function (): void {
    addressFinding($this->review);
    $main = Thread::factory()->create(['created_by_user_id' => $this->jane->id]);
    $this->thread->update(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id, 'open_questions' => [['id' => 'q1', 'userId' => $this->jane->id, 'questions' => [['text' => 'Which plan?', 'options' => []]]]]]);
    $reviewQueries = function (callable $read): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $read();

        return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'pr_reviews') || str_contains($query['query'], 'review_address_items')));
    };

    expect($reviewQueries(fn () => ThreadList::for($this->jane)))->toBeGreaterThan(0)
        ->and($reviewQueries(fn () => NeedsYouCount::for($this->jane)))->toBe(0)
        ->and($reviewQueries(fn () => WidgetFingerprint::snapshot($this->jane)))->toBe(0)
        ->and(ThreadOpenQuestionsData::for($main->fresh(), $this->jane))->toHaveCount(1)
        ->and($reviewQueries(fn () => ThreadOpenQuestionsData::for($main->fresh(), $this->jane)))->toBe(0);
});

it('reads any number of pull requests with open findings in the same number of queries', function (): void {
    $rows = [$this->row];
    addressFinding($this->review);
    $few = [reviewWorkOf(...$rows), reviewWorkOf(...$rows)][1];

    foreach ([215, 216, 217] as $number) {
        $thread = Thread::factory()->create(['created_by_user_id' => $this->jane->id, 'repo' => 'acme/app']);
        $rows[] = addressPullRequest($thread, $number);
        addressFinding(addressReview($number));
    }

    reviewWorkOf(...$rows);
    [$work, $queries] = reviewWorkOf(...$rows);

    expect($work)->toHaveCount(4)->each->toBe('fixing')
        ->and($queries)->toBe($few[1])
        ->and($queries)->toBeLessThan(20);
});

it('stays open after a pushed fix whose review never came', function (Closure $stop, string $key): void {
    $finding = addressFinding($this->review);
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$finding->id}", 'status' => 'fixed']);
    $this->row->update(['pull_request_head_sha' => 'def456']);
    $stop($this->row, fn (array $attributes) => YakTask::factory()->create(['mode' => TaskMode::Review, 'thread_id' => null, 'repo' => 'acme/app', 'pr_url' => $this->url, 'status' => TaskStatus::Failed, ...$attributes]));
    $status = ReviewStatusData::for($this->row->fresh());

    expect([$status['key'], $status['counts']['toFix']])->toBe([$key, 0])
        ->and(reviewWorkOf($this->row)[0])->toBe([$this->row->id => 'left_open']);

    $finding->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]);

    expect(reviewWorkOf($this->row)[0])->toBe([]);
})->with([
    'the review failed' => [fn (ThreadRepository $row, Closure $review) => $review([]), 'failed'],
    'the review hit the usage limit' => [fn (ThreadRepository $row, Closure $review) => $review(['failure_kind' => ReviewFailureKind::UsageLimit, 'resets_at' => now()->addHour()]), 'paused'],
    'a person stopped it' => [fn (ThreadRepository $row) => $row->update(['review_stopped_for' => 'person']), 'blocked'],
]);

it('keeps its answer longer than a poll while nothing changes, also where Yak stopped', function (?string $stop, string $state): void {
    addressFinding($this->review);
    $this->row->update(['review_stopped_for' => $stop]);
    reviewWorkOf($this->row);
    [, $kept] = reviewWorkOf($this->row);

    $this->travel(30)->minutes();

    expect(reviewWorkOf($this->row))->toBe([[$this->row->id => $state], $kept]);
})->with([[null, 'fixing'], ['person', 'left_open']]);

it('gives nobody the answer that was worked out for a person who sees other threads', function (): void {
    // Commits of a person after the review wait for a quiet time, and only who may see the private thread sees its turn end.
    $this->thread->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->jane->id]);
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'yak_task_id' => $this->thread->tasks()->sole()->id, 'turn_state' => TurnState::Completed, 'finished_at' => now()->subMinutes(2)]);
    $this->row->forceFill(['pull_request_head_sha' => 'def456', 'pull_request_head_moved_at' => now()->subHour()])->save();
    $priya = User::factory()->create();

    $this->actingAs($priya);
    expect(reviewWorkOf($this->row)[0])->toBe([$this->row->id => 'reviewing']);

    $this->actingAs($this->jane);
    expect(reviewWorkOf($this->row)[0])->toBe([]);

    $this->actingAs($priya);
    expect(reviewWorkOf($this->row)[0])->toBe([$this->row->id => 'reviewing']);
});

it('leaves nothing open when the review stopped without any finding', function (Closure $stop, string $key): void {
    $this->row->update(['pull_request_head_sha' => 'def456']);
    $stop($this->row, $this->url);

    expect(ReviewStatusData::for($this->row->fresh())['key'])->toBe($key)
        ->and(reviewWorkOf($this->row)[0])->toBe([]);
})->with([
    'a person stopped it' => [fn (ThreadRepository $row) => $row->update(['review_stopped_for' => 'person']), 'blocked'],
    'the review failed' => [fn (ThreadRepository $row, string $url) => YakTask::factory()->create(['mode' => TaskMode::Review, 'thread_id' => null, 'repo' => 'acme/app', 'pr_url' => $url, 'status' => TaskStatus::Failed]), 'failed'],
]);

it('leaves nothing open when only nits are left and Yak settled one of them', function (): void {
    $nit = addressFinding($this->review, 'consider');
    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$nit->id}", 'status' => 'wont_fix']);
    $this->row->update(['review_stopped_for' => 'person']);

    $this->actingAs($this->jane)->getJson(route('threads.list'))->assertOk();
    expect(reviewWorkOf($this->row)[0])->toBe([]);
});

it('forgets its answer as soon as something behind it changes', function (): void {
    $finding = addressFinding($this->review);
    $state = fn (): ?string => reviewWorkOf($this->row)[0][$this->row->id] ?? null;
    expect($state())->toBe('fixing');

    $this->row->update(['review_stopped_for' => 'person']);
    expect($state())->toBe('left_open');

    $this->row->update(['review_stopped_for' => null]);
    $this->thread->update(['blocked_reason' => ThreadBlockReason::AccountInvalid]);
    expect($state())->toBe('left_open');

    $this->thread->update(['blocked_reason' => null]);
    expect($state())->toBe('fixing');

    $teleport = Teleport::factory()->create(['thread_id' => $this->thread->id, 'state' => TeleportState::Preparing]);
    expect($state())->toBe('left_open');

    $teleport->delete();
    expect($state())->toBe('fixing');

    ReviewAddressItem::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'pr_number' => 214, 'pr_url' => $this->url, 'item_key' => "finding:{$finding->id}", 'status' => 'wont_fix']);
    expect($state())->toBeNull();
});
