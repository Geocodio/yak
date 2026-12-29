<?php

use App\DataTransferObjects\ParsedPriorFinding;
use App\Enums\TaskStatus;
use App\Jobs\DismissYakApprovalJob;
use App\Models\PrReviewComment;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ReviewJobWorld;

it('approves a clean docs change at level 2 and records why', function () {
    $world = (new ReviewJobWorld)->enforceApproval();

    $world->run();

    [, , , $body, $event, $comments, $commit] = $world->reviews[0];
    $assessment = $world->review()->risk_assessment;
    expect([$event, $comments, $commit])->toBe(['APPROVE', [], 'abc123'])
        ->and($body)->toContain('Mode: enforce. DEFCON 2. Decision: APPROVE.', 'Approval is not merge authorization.')
        ->not->toContain('Yak will look again.')
        ->and($assessment['event'])->toBe('APPROVE')
        ->and($assessment['level'])->toBe(2)
        ->and($assessment['classification']['change_kind'])->toBe('no_runtime_change')
        ->and($assessment['head_sha'])->toBe('abc123')
        ->and($world->dismissals)->toBe([])
        ->and($world->review()->dismissed_at)->toBeNull()
        ->and($world->task->fresh()->error_log)->toBeNull()
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('takes back an approval when new commits arrived while it was submitted', function (bool $canDismiss) {
    $world = (new ReviewJobWorld)->enforceApproval();
    $world->liveHeads = ['abc123', 'newer'];
    $world->failDismiss = $canDismiss ? [] : [7001];

    $world->run();

    $review = $world->review();
    expect($world->reviews[0][4])->toBe('APPROVE')
        ->and($world->dismissals)->toBe($canDismiss ? [[12345, 'acme/widgets', 42, 7001, 'New commits arrived while Yak was approving. Reviewing again.']] : [])
        ->and($review->dismissed_at !== null)->toBe($canDismiss);
    Queue::assertPushedTimes(DismissYakApprovalJob::class, $canDismiss ? 0 : 1);
    if (! $canDismiss) {
        Queue::assertPushed(DismissYakApprovalJob::class, fn (DismissYakApprovalJob $job): bool => $job->prReviewId === $review->id);
    }
})->with(['dismissed' => true, 'GitHub refuses the dismissal' => false]);

it('never approves when the file list cannot be loaded completely', function () {
    $world = (new ReviewJobWorld)->enforceApproval();
    $world->files = new RuntimeException('502');

    $world->run();

    expect($world->reviews[0][4])->toBe('COMMENT')
        ->and($world->dismissals)->toBe([])
        ->and($world->review()->risk_assessment['candidate'])->not->toBe('APPROVE');
});

it('decides a level 2 re-review on whether the earlier must-fix is still open', function (string $status, string $expected) {
    $world = (new ReviewJobWorld)->enforceApproval();
    $previous = $world->earlierReview(['github_review_id' => 11, 'dismissed_at' => now()]);
    PrReviewComment::factory()->create(['pr_review_id' => $previous->id, 'github_comment_id' => 777, 'severity' => 'must_fix']);
    $world->priorFindings = [new ParsedPriorFinding(777, $status, 'reply')];
    $world->threads = [['thread_id' => 't', 'is_resolved' => $status === ParsedPriorFinding::STATUS_FIXED, 'comment_database_ids' => [777]]];

    $world->run();

    expect($world->reviews[0][4])->toBe($expected)
        ->and(in_array('An earlier finding is still open.', $world->review()->risk_assessment['reasons'], true))->toBe($expected === 'REQUEST_CHANGES');
})->with([
    'still outstanding' => [ParsedPriorFinding::STATUS_STILL_OUTSTANDING, 'REQUEST_CHANGES'],
    'fixed' => [ParsedPriorFinding::STATUS_FIXED, 'APPROVE'],
]);

it('holds a level 2 review while an earlier suggestion is still open', function () {
    $world = (new ReviewJobWorld)->enforceApproval();
    $previous = $world->earlierReview(['dismissed_at' => now()]);
    PrReviewComment::factory()->create(['pr_review_id' => $previous->id, 'github_comment_id' => 777, 'severity' => 'consider']);

    $world->run();

    expect($world->reviews[0][4])->toBe('COMMENT')
        ->and($world->review()->risk_assessment['reasons'])->toContain('An earlier Yak finding is still open.');
});

it('promises a second round at level 2 when there are findings', function () {
    $world = (new ReviewJobWorld)->enforceApproval();
    $world->findings = [['file' => 'docs/guide.md', 'line' => 1, 'severity' => 'should_fix', 'category' => 'Docs', 'body' => 'Fix it.']];

    $world->run();

    expect($world->reviews[0][3])->toEndWith('Yak will look again.');
});

it('dismisses the older reviews after a full review and keeps them after an incremental one', function (string $scope, bool $isDismissed) {
    $world = new ReviewJobWorld(context: ['review_scope' => $scope, 'incremental_base_sha' => $scope === 'incremental' ? 'older' : null]);
    $prior = $world->earlierReview();

    $world->run();

    expect($world->dismissals)->toBe($isDismissed ? [[12345, 'acme/widgets', 42, 1234, 'Superseded by newer commits']] : [])
        ->and($prior->fresh()->dismissed_at !== null)->toBe($isDismissed)
        ->and($world->review()->dismissed_at)->toBeNull();
})->with(['full' => ['full', true], 'incremental' => ['incremental', false]]);

it('keeps an older review open when GitHub refuses to dismiss it', function () {
    $world = new ReviewJobWorld;
    $prior = $world->earlierReview();
    $world->failDismiss = [1234];

    $world->run();

    expect($prior->fresh()->dismissed_at)->toBeNull()
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('dismisses only the reviews of a deep-reviewed round that are not comments', function (string $deepEvent, string $fastEvent, array $failing, array $dismissed) {
    $world = new ReviewJobWorld;
    $world->failDismiss = $failing;
    $prior = $world->earlierReview([
        'github_review_id' => 8002,
        'risk_assessment' => ['event' => $deepEvent],
        'deep_review' => ['status' => 'done', 'fast_github_review_id' => 8001, 'fast' => ['decision' => ['event' => $fastEvent]]],
    ]);

    $world->run();

    expect(array_column($world->dismissals, 3))->toBe($dismissed)
        // The round stays open for a later review while a dismissal that was due has failed.
        ->and($prior->fresh()->dismissed_at !== null)->toBe($failing === []);
})->with([
    'a deep comment over a fast change request' => ['COMMENT', 'REQUEST_CHANGES', [], [8001]],
    'both comments' => ['COMMENT', 'COMMENT', [], []],
    'a deep change request over a fast comment' => ['REQUEST_CHANGES', 'COMMENT', [], [8002]],
    'both change requests' => ['REQUEST_CHANGES', 'REQUEST_CHANGES', [], [8002, 8001]],
    'the deep dismissal fails' => ['REQUEST_CHANGES', 'REQUEST_CHANGES', [8002], [8001]],
    'the fast dismissal fails' => ['REQUEST_CHANGES', 'REQUEST_CHANGES', [8001], [8002]],
]);
