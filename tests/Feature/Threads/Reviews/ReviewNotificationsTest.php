<?php

use App\Enums\TaskStatus;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Threads\Reviews\ReviewLoop;
use App\Services\Threads\Reviews\ReviewLoopNotices;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/ReviewLoopCaseHelpers.php';

it('sends each kind of notice once per loop, and nothing for a stop by a person, a closed thread or a review without a loop', function (): void {
    Queue::fake();
    ['thread' => $thread, 'review' => $review] = addressScenario();
    $sent = [];
    $this->mock(ThreadPush::class)->shouldReceive('send')->andReturnUsing(function (PushEvent $event, $about, $recipients, string $body, string $tag) use (&$sent): int {
        $sent[] = [$event, $body, $tag];

        return 1;
    });
    $notices = function (?Closure $change = null) use (&$sent): array {
        return loopCaseProbe(function () use ($change, &$sent): array {
            $sent = [];
            $change?->__invoke();
            app(ReviewLoopNotices::class)->send(loopCaseRow());
            app(ReviewLoopNotices::class)->send(loopCaseRow());

            return $sent;
        });
    };
    $row = fn (array $facts) => loopCaseRow()->forceFill($facts)->save();
    $id = loopCaseRow()->id;
    $reviewed = [[PushEvent::PullRequest, 'Yak finished the review of #214.', "review-loop-{$id}-reviewed"]];
    $stuck = [[PushEvent::NeedsYou, 'Yak cannot go on with the review of #214 by itself.', "review-loop-{$id}-stuck"]];

    expect($notices())->toBe([])
        ->and($notices(fn () => $row(['review_rounds' => 2, 'ci_status' => 'passing'])))->toBe($reviewed)
        ->and($notices(fn () => [$row(['review_rounds' => 2, 'ci_status' => 'failing'])]))->toBe($reviewed)
        ->and($notices(fn () => loopCaseReviewTask(TaskStatus::Failed)))->toBe($stuck)
        ->and($notices(fn () => loopCaseReviewTask(TaskStatus::Failed, ['failure_kind' => 'usage_limit', 'resets_at' => now()->addHour()])))->toBe($stuck)
        // A held item without a stored stop is the loop's own business.
        ->and($notices(fn () => loopCasePlan($thread, 'finding:' . addressFinding($review, 'must_fix')->id, 'held')))->toBe([]);

    // Another round sends nothing new; after a person acted the next loop does.
    $sent = [];
    $row(['review_rounds' => 2, 'ci_status' => 'passing']);
    app(ReviewLoopNotices::class)->send(loopCaseRow());
    $row(['review_rounds' => 3]);
    app(ReviewLoopNotices::class)->send(loopCaseRow());
    expect($sent)->toHaveCount(1)->and(loopCaseRow()->review_notified_for)->toBe('reviewed');
    app(ReviewLoop::class)->personActed(LOOP_CASE_URL);
    $row(['review_rounds' => 1]);
    app(ReviewLoopNotices::class)->send(loopCaseRow());
    expect($sent)->toHaveCount(2);

    $row(['review_notified_for' => null]);
    $asked = addressFinding($review, 'should_fix', ['is_question' => true]);
    expect($notices(fn () => loopCaseCard($thread, ["finding:{$asked->id}"])))->toBe([[PushEvent::NeedsYou, 'Yak has a question about the review of #214.', "review-loop-{$id}-question"]]);
    $asked->delete();

    addressFinding($review, 'must_fix');
    expect($notices(fn () => $row(['review_rounds' => 8, 'review_stopped_for' => 'rounds'])))->toBe($stuck)
        ->and($notices(fn () => $row(['review_rounds' => 8, 'review_stopped_for' => 'person'])))->toBe([])
        ->and($notices(fn () => [$row(['review_stopped_for' => 'rounds', 'review_rounds' => 8]), $thread->fresh()->update(['status' => 'closed'])]))->toBe([]);
    $sent = [];
    app(ReviewLoopNotices::class)->send(loopCaseRow()->forceFill(['review_stopped_for' => 'rounds', 'pull_request_url' => null]));
    expect($sent)->toBe([]);
});
