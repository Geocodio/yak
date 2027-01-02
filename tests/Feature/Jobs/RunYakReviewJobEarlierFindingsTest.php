<?php

use App\DataTransferObjects\ParsedPriorFinding;
use App\Enums\TaskStatus;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\ReviewAddressItem;
use Tests\Support\ReviewJobWorld;

/**
 * An incremental review of pull request 42 with three open findings (1001 to 1003, threads A to C).
 */
function reviewJobWithEarlierFindings(): ReviewJobWorld
{
    $world = new ReviewJobWorld(context: ['review_scope' => 'incremental', 'incremental_base_sha' => 'older']);
    $earlier = $world->postedReview(['commit_sha_reviewed' => 'older']);
    foreach ([1001 => ['app/Foo.php', 'must_fix', 'broken'], 1002 => ['app/Bar.php', 'should_fix', 'meh'], 1003 => ['app/Baz.php', 'consider', 'nit']] as $id => [$file, $severity, $body]) {
        PrReviewComment::factory()->create(['pr_review_id' => $earlier->id, 'github_comment_id' => $id, 'file_path' => $file, 'severity' => $severity, 'body' => $body]);
    }
    $world->threads = array_map(fn (int $id, string $thread): array => ['thread_id' => $thread, 'is_resolved' => false, 'comment_database_ids' => [$id]], [1001, 1002, 1003], ['A', 'B', 'C']);
    $world->changed = "app/Foo.php\0app/Bar.php\0";
    $world->priorFindings = [
        new ParsedPriorFinding(1001, 'fixed', 'Fixed in c0ffee1.'),
        new ParsedPriorFinding(1002, 'still_outstanding', 'Still busted on line 9.'),
        new ParsedPriorFinding(1003, 'untouched', ''),
    ];

    return $world;
}

function reviewJobEarlierComment(int $githubId): PrReviewComment
{
    return PrReviewComment::where('github_comment_id', $githubId)->sole();
}

it('answers the earlier findings, resolves the fixed one and sums them up in the body', function () {
    $world = reviewJobWithEarlierFindings();

    $world->run();

    $newReviewId = PrReview::latest('id')->value('id');
    expect($world->replies)->toBe([1001 => 'Fixed in c0ffee1.', 1002 => 'Still busted on line 9.'])
        ->and($world->events)->toBe(['reply 1001', 'reply 1002', 'resolve A'])
        ->and(reviewJobEarlierComment(1001))->resolution_status->toBe('fixed')->resolution_reply_github_id->toBe(71001)->resolved_in_review_id->toBe($newReviewId)
        ->and(reviewJobEarlierComment(1002))->resolution_status->toBe('still_outstanding')->resolved_in_review_id->toBeNull()
        ->and(reviewJobEarlierComment(1003))->resolution_status->toBe('untouched')->resolution_reply_github_id->toBeNull()
        ->and($world->reviews[0][3])->toStartWith('**Status of prior findings:** 1 fixed, 1 still outstanding, 1 untouched.')
        ->and($world->agent->calls[0]->prompt)->toContain('## Prior findings (unresolved threads)', 'id=1001', 'broken');
});

it('resolves fixed and withdrawn threads after every reply, even when GitHub cannot resolve them', function () {
    $world = reviewJobWithEarlierFindings();
    $world->resolveWorks = false;
    $world->priorFindings = [
        new ParsedPriorFinding(1001, 'fixed', 'Fixed in c0ffee1.'),
        new ParsedPriorFinding(1002, 'withdrawn', 'I was wrong about this.'),
        new ParsedPriorFinding(1003, 'still_outstanding', 'Still off.'),
    ];

    $world->run();

    expect($world->events)->toBe(['reply 1001', 'reply 1002', 'reply 1003', 'resolve A', 'resolve B'])
        ->and($world->task->fresh()->status)->toBe(TaskStatus::Success);
});

it('does not repeat itself on a fix an address turn already answered', function () {
    $world = reviewJobWithEarlierFindings();
    PrReviewComment::whereIn('github_comment_id', [1001, 1003])->update(['resolution_status' => 'fixed', 'resolution_reply_github_id' => 99]);

    $world->run();

    expect($world->replies)->toBe([1002 => 'Still busted on line 9.'])
        ->and($world->events)->toBe(['reply 1002', 'resolve A'])
        ->and(reviewJobEarlierComment(1001))->resolution_reply_github_id->toBe(99)->resolved_in_review_id->not->toBeNull()
        // Not looked at again, so a later review still has to confirm it.
        ->and(reviewJobEarlierComment(1003))->resolution_status->toBe('fixed')->resolved_in_review_id->toBeNull();
});

it('answers again when its verdict differs from the address turn', function () {
    $world = reviewJobWithEarlierFindings();
    PrReviewComment::where('github_comment_id', 1002)->update(['resolution_status' => 'fixed', 'resolution_reply_github_id' => 99]);

    $world->run();

    expect($world->replies[1002])->toBe('Still busted on line 9.')
        ->and($world->events)->not->toContain('resolve B')
        ->and(reviewJobEarlierComment(1002))->resolution_status->toBe('still_outstanding')->resolution_reply_github_id->toBe(71002);
});

it('says nothing more about an open finding until it is fixed', function () {
    $world = reviewJobWithEarlierFindings();
    PrReviewComment::whereIn('github_comment_id', [1001, 1002])->update(['resolution_status' => 'still_outstanding', 'resolution_reply_github_id' => 77]);

    $world->run();

    expect($world->replies)->toBe([1001 => 'Fixed in c0ffee1.'])
        ->and(reviewJobEarlierComment(1001))->resolution_status->toBe('fixed')->resolved_in_review_id->not->toBeNull()
        ->and(reviewJobEarlierComment(1002))->resolution_status->toBe('still_outstanding')->resolution_reply_github_id->toBe(77)->resolved_in_review_id->toBeNull();
});

it('does not reply twice when an earlier attempt already replied', function () {
    $world = reviewJobWithEarlierFindings();
    PrReviewComment::where('github_comment_id', 1001)->update(['resolution_status' => 'withdrawn', 'resolution_reply_github_id' => 99]);

    $world->run();

    expect($world->replies)->toBe([1002 => 'Still busted on line 9.'])
        ->and(reviewJobEarlierComment(1001))->resolution_status->toBe('withdrawn')->resolution_reply_github_id->toBe(99);
});

/** The next review of the same pull request, after GitHub refused every reply of the first one. */
function reviewJobAfterFailedReplies(ReviewJobWorld $world): void
{
    $world->replyFails = true;
    $world->run();
    expect($world->replies)->toBe([]);

    $world->replyFails = false;
    $context = ['head_sha' => 'newer', 'incremental_base_sha' => 'abc123'] + $world->context();
    $world->task = $world->task->replicate(['public_id'])->fill(['status' => TaskStatus::Pending, 'context' => json_encode($context)]);
    $world->task->save();
    $world->liveHeads = ['newer'];
}

it('sends a reply that failed with the next review, once', function (array $nextVerdicts, array $replies) {
    $world = reviewJobWithEarlierFindings();
    reviewJobAfterFailedReplies($world);
    expect(reviewJobEarlierComment(1001))->resolution_status->toBe('fixed')->resolution_reply_github_id->toBeNull();
    $world->priorFindings = $nextVerdicts;

    $world->run();

    expect($world->replies)->toBe($replies)
        ->and($world->events)->toContain('resolve A')->not->toContain('resolve B')
        ->and(reviewJobEarlierComment(1001))->resolution_status->toBe('fixed')->resolution_reply_github_id->toBe(71001)->pending_reply->toBeNull()
        ->and(reviewJobEarlierComment(1002))->resolution_status->toBe('still_outstanding')->resolution_reply_github_id->toBe(71002)->pending_reply->toBeNull();

    $world->replies = [];
    $world->task = $world->task->replicate(['public_id'])->fill(['status' => TaskStatus::Pending]);
    $world->task->save();
    $world->run();

    expect($world->replies)->toBe([])
        ->and($world->reviews)->toHaveCount(3);
})->with([
    'the file did not change since' => [[new ParsedPriorFinding(1002, 'untouched', '')], [1001 => 'Fixed in c0ffee1.', 1002 => 'Still busted on line 9.']],
    'still not solved, in newer words' => [[new ParsedPriorFinding(1002, 'still_outstanding', 'Line 12 is still off.')], [1001 => 'Fixed in c0ffee1.', 1002 => 'Line 12 is still off.']],
]);

it('drops a reply that failed when something newer settled the finding', function (array $settled) {
    $world = reviewJobWithEarlierFindings();
    reviewJobAfterFailedReplies($world);
    PrReviewComment::where('github_comment_id', 1001)->update($settled);
    $world->priorFindings = [new ParsedPriorFinding(1002, 'fixed', 'Fixed in beef123.')];

    $world->run();

    expect($world->replies)->toBe([1002 => 'Fixed in beef123.']);
})->with([
    'an address turn answered' => [['resolution_reply_github_id' => 99]],
    'a person will not fix it' => [['resolution_status' => 'wont_fix']],
]);

it('leaves a finding of another pull request alone', function (string $status) {
    $world = reviewJobWithEarlierFindings();
    PrReviewComment::factory()->create(['github_comment_id' => 5005, 'resolution_status' => $status]);
    $world->priorFindings = [new ParsedPriorFinding(5005, 'fixed', 'Fixed in c0ffee1.')];

    $world->run();

    expect($world->replies)->toBe([])
        ->and(reviewJobEarlierComment(5005))->resolution_status->toBe($status)->resolved_in_review_id->toBeNull();
})->with(['untouched', 'withdrawn']);

it('settles findings without a comment thread, only of this pull request', function (?string $before, string $status, ?string $expected) {
    $world = reviewJobWithEarlierFindings();
    $reviewId = reviewJobEarlierComment(1001)->pr_review_id;
    $finding = PrReviewFinding::factory()->create(['pr_review_id' => $reviewId, 'pr_review_comment_id' => null, 'pr_url' => $world->task->pr_url, 'resolution_status' => $before]);
    $elsewhere = PrReviewFinding::factory()->create(['pr_review_comment_id' => null, 'resolution_status' => null]);
    $world->priorFindings = [new ParsedPriorFinding(-$finding->id, $status, ''), new ParsedPriorFinding(-$elsewhere->id, 'fixed', '')];

    $world->run();

    expect($world->replies)->toBe([])
        ->and($finding->fresh()->resolution_status)->toBe($expected)
        ->and($elsewhere->fresh()->resolution_status)->toBeNull();
})->with([
    'fixed' => [null, 'fixed', 'fixed'],
    'untouched keeps the answer that it will not be fixed' => ['wont_fix', 'untouched', 'wont_fix'],
    'fixed replaces it' => ['wont_fix', 'fixed', 'fixed'],
]);

it('keeps on the last fix why the review did not accept it', function () {
    $world = reviewJobWithEarlierFindings();
    $items = collect([1002, 1001])->map(function (int $githubId) use ($world): ReviewAddressItem {
        $comment = reviewJobEarlierComment($githubId);
        $finding = PrReviewFinding::factory()->create(['pr_review_id' => $comment->pr_review_id, 'pr_review_comment_id' => $comment->id, 'repo' => 'acme/widgets', 'pr_number' => 42, 'pr_url' => $world->task->pr_url]);

        return ReviewAddressItem::factory()->create(['repo' => 'acme/widgets', 'pr_number' => 42, 'pr_url' => $world->task->pr_url, 'item_key' => "finding:{$finding->id}", 'status' => 'fixed', 'created_at' => $world->task->created_at->subMinute()]);
    });

    $world->run();

    expect($items[0]->fresh()->review_answer)->toBe('Still busted on line 9.')
        ->and($items[1]->fresh()->review_answer)->toBeNull();
});

it('still reviews without replies when GitHub cannot list the threads', function () {
    $world = reviewJobWithEarlierFindings();
    $world->threads = new RuntimeException('graphql exploded');
    $world->priorFindings = [];

    $world->run();

    expect($world->task->fresh()->status)->toBe(TaskStatus::Success)
        ->and($world->reviews)->toHaveCount(1)
        ->and($world->replies)->toBe([])
        ->and($world->agent->calls[0]->prompt)->not->toContain('id=1001');
});

it('reviews only what changed since the last reviewed commit', function () {
    $world = new ReviewJobWorld(context: ['review_scope' => 'incremental', 'incremental_base_sha' => 'older', 'base_ref' => null]);

    $world->run();

    $diffs = implode("\n", array_filter($world->commands, fn (string $command): bool => str_contains($command, 'git diff')));
    expect($diffs)->toContain("--stat 'older'", "refs/heads/main' 2>/dev/null && git rev-parse FETCH_HEAD || echo 'def456'")
        ->not->toContain("--stat 'def456'")
        ->and($world->review()->review_scope)->toBe('incremental')
        ->and($world->review()->incremental_base_sha)->toBe('older');
});

it('reviews everything when the last reviewed commit is gone or no longer in the branch', function (string $failing) {
    $world = new ReviewJobWorld(context: ['review_scope' => 'incremental', 'incremental_base_sha' => 'older']);
    $world->failingCommand = $failing;

    $world->run();

    expect($world->review()->review_scope)->toBe('full')
        ->and($world->review()->incremental_base_sha)->toBeNull()
        ->and($world->context()['review_scope'])->toBe('full')
        ->and(implode("\n", $world->commands))->toContain("--stat 'def456'");
})->with(["git fetch origin 'older'", "git merge-base --is-ancestor 'older' 'abc123'"]);
