<?php

use App\DataTransferObjects\ParsedPriorFinding;
use App\Enums\TaskMode;
use App\Jobs\AddReviewGraphicsJob;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\YakTask;
use App\Services\ReviewGraphics\FindingsTable;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Services\ReviewGraphics\ReviewBodyParts;
use App\Services\ReviewGraphics\ReviewItem;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ReviewJobWorld;

const REVIEW_PLAIN_RUNNING = '**First check done. A deep check is still running** because the first check found a problem that blocks the merge. It checks its findings by running code, so it can take ten minutes or more. Watch *Yak check* on this pull request.';
const REVIEW_PLAIN_VERDICT = '**1 problem blocks this merge.** 2 more should be fixed. There is also 1 nit.';

/**
 * Four findings on one file: three on diff lines and one outside the diff.
 */
function reviewJobInStyle(string $style = 'plain', bool $deepEnabled = false): ReviewJobWorld
{
    $world = new ReviewJobWorld(['pr_review_comment_style' => $style, 'pr_review_deep_enabled' => $deepEnabled]);
    $world->findings = [
        ReviewJobWorld::finding(12, 'must_fix', 'Null check missing.'),
        ReviewJobWorld::finding(13, 'should_fix', 'The loop reads twice.', 'Data'),
        ReviewJobWorld::finding(14, 'consider', 'nit: rename this.', 'Conventions'),
        ReviewJobWorld::finding(99, 'should_fix', 'No test covers the retry.', 'Tests'),
    ];

    return $world;
}

function reviewJobParts(PrReview $review, string $pass = 'first'): ReviewBodyParts
{
    return ReviewBodyParts::fromArray($review->graphics[$pass]['parts']);
}

it('posts a final first review in plain words with a findings table, and keeps its parts', function () {
    $world = reviewJobInStyle();

    $world->run();

    [, , , $body, , $comments] = $world->reviews[0];
    $first = $world->review()->graphics['first'];
    $parts = reviewJobParts($world->review());
    $link = fn (int $line): string => '[L' . $line . '](https://github.com/acme/widgets/pull/42/files#diff-' . hash('sha256', 'app/Foo.php') . 'R' . $line . ')';

    expect(array_column($comments, 'body'))->toBe([
        "**Blocks merge.** Null check missing.\n\n<sub>Correctness</sub>",
        "**Should fix.** The loop reads twice.\n\n<sub>Data</sub>",
        "**Nit.** Rename this.\n\n<sub>Conventions</sub>",
    ])
        ->and($body)->toBe($parts->text())
        ->toContain('- `app/Foo.php:99` **Should fix.** No test covers the retry.', '<summary>For the reviewer</summary>')
        ->not->toContain('LGTM')->not->toContain('**[')
        ->and($parts->before)->toBe('')
        ->and($parts->verdict)->toBe(REVIEW_PLAIN_VERDICT . ' The details are inline below, and each proven one shows how it was checked.')
        ->and($parts->table)->toBe("| File | Findings |\n| --- | --- |\n| `app/Foo.php` | {$link(12)} blocks merge, {$link(13)} should fix, {$link(99)} should fix, {$link(14)} nit |")
        ->and($parts->after)->toStartWith("## Findings outside the diff\n\n")
        ->and($first)->toMatchArray([
            'github_review_id' => 7001, 'is_final' => true, 'status_line' => '',
            'counts' => ['blocking' => 1, 'should_fix' => 2, 'questions' => 0, 'nits' => 1],
            'has_inline_comments' => true, 'commit' => 'abc123', 'yak_opened' => false, 'applied' => null,
            'details' => ['proof' => null, 'earlier' => null, 'checked_by' => null],
        ])
        // The double returns one inline comment, the one of the first line comment.
        ->and($first['items'])->toBe([
            ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101],
            ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
            ['file' => 'app/Foo.php', 'line' => 14, 'kind' => 'nit', 'comment_id' => null],
            ['file' => 'app/Foo.php', 'line' => 99, 'kind' => 'should_fix', 'comment_id' => null],
        ])
        ->and(ReviewBodyComposer::compose($world->review(), 'first'))->toBe($body);
    Queue::assertPushedTimes(AddReviewGraphicsJob::class, 1);
});

it('says LGTM when the first review has no findings', function (string $style) {
    $world = reviewJobInStyle($style);
    $world->findings = [];

    $world->run();

    expect($world->reviews[0][3])->toStartWith('LGTM')
        ->and($world->review()->graphics === null)->toBe($style === 'labels');
})->with(['plain', 'labels']);

it('stores no graphics and posts no table in labels style', function () {
    $world = reviewJobInStyle('labels');

    $world->run();

    expect($world->review()->graphics)->toBeNull()
        ->and($world->reviews[0][3])->not->toContain('| File | Findings |');
    Queue::assertNotPushed(AddReviewGraphicsJob::class);
});

it('leaves the table to the deep review and posts it over the findings of both', function () {
    $world = reviewJobInStyle(deepEnabled: true);
    $world->repository->setApproval(2, 'enforce', null);
    $world->findings = [ReviewJobWorld::finding()];

    $world->run();

    $review = $world->review();
    $job = Queue::pushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->which === 'deep')->sole();
    Queue::assertPushedTimes(AddReviewGraphicsJob::class, 2);
    Queue::assertPushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->which === 'first' && $job->prReviewId === $review->id);
    // The graphics job stores the state the publisher handed it.
    $review->update(['graphics' => [...$review->graphics, 'deep' => $job->state]]);

    $first = $review->graphics['first'];
    $parts = reviewJobParts($review);
    $deep = $review->graphics['deep'];
    expect($job->prReviewId)->toBe($review->id)
        ->and($world->reviews[0][3])->toBe(REVIEW_PLAIN_RUNNING . "\n\n" . $parts->text())->not->toContain('| File | Findings |')
        ->and($review->deep_review['fast']['body'])->toBe($parts->text())
        ->and($parts->table)->toBe('')
        ->and($first)->toMatchArray(['is_final' => false, 'status_line' => REVIEW_PLAIN_RUNNING, 'github_review_id' => 7001])
        ->and($first['items'])->toBe([['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101]])
        ->and($world->reviews[1][3])->toBe(reviewJobParts($review, 'deep')->text())
        ->and(reviewJobParts($review, 'deep')->table)->toStartWith("| File | Findings |\n| --- | --- |\n| `app/Foo.php` | [L12]")
        ->and($deep)->toMatchArray([
            'github_review_id' => 7002, 'is_final' => true, 'status_line' => '',
            'counts' => ['blocking' => 2, 'should_fix' => 0, 'questions' => 0, 'nits' => 0],
            'has_inline_comments' => true, 'commit' => 'abc123', 'yak_opened' => false, 'applied' => null,
            'details' => ['proof' => '1 reproduced by running code', 'earlier' => null, 'checked_by' => 'logic'],
        ])
        ->and($deep['items'])->toBe([
            ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101],
            ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7102],
        ]);

    // Both posted texts and the edited first one can be built again from what is stored.
    $running = (clone $review)->forceFill(['deep_review' => [...$review->deep_review, 'status' => 'running', 'fast' => array_diff_key($review->deep_review['fast'], ['status_line' => true])]]);
    expect(ReviewBodyComposer::compose($review, 'deep'))->toBe($world->reviews[1][3])
        ->and(ReviewBodyComposer::compose($running, 'first'))->toBe($world->reviews[0][3])
        ->and(ReviewBodyComposer::compose($review, 'first'))->toBe($world->statusEdits[0][4]);
});

it('adds the table to the first review when its deeper review fails', function () {
    $world = reviewJobInStyle(deepEnabled: true);
    $world->repository->setApproval(2, 'enforce', null);
    $world->deep = ReviewJobWorld::result('s-deep', isError: true);

    $world->run();

    $review = $world->review();
    $parts = reviewJobParts($review);
    $table = FindingsTable::text(array_map(ReviewItem::fromArray(...), $review->graphics['first']['items']), 'https://github.com/acme/widgets/pull/42');
    expect($world->reviews[0][3])->toBe(REVIEW_PLAIN_RUNNING . "\n\n" . $parts->text())
        ->and($table)->toStartWith('| File | Findings |')
        ->and($world->statusEdits[0][4])->toBe('**First check.** The deep check did not finish, so this check stands alone.' . "\n\n" . $parts->with($parts->verdict, $table))
        ->and(ReviewBodyComposer::compose($review, 'first'))->toBe($world->statusEdits[0][4]);
    // The graphics job of the first review has not started, so the one the failure queues is the same unique job.
    Queue::assertPushedTimes(AddReviewGraphicsJob::class, 1);
    Queue::assertNotPushed(AddReviewGraphicsJob::class, fn (AddReviewGraphicsJob $job): bool => $job->which === 'deep');
});

it('stores the parts without comment links when GitHub rejects the line comments', function () {
    $world = reviewJobInStyle();
    $world->rejectLineComments = true;

    $world->run();

    $review = $world->review();
    $first = $review->graphics['first'];
    $parts = reviewJobParts($review);
    expect($world->reviews)->toHaveCount(2)
        ->and($world->reviews[1][3])->toBe($parts->text())
        ->and($parts->verdict)->toBe(REVIEW_PLAIN_VERDICT)
        ->and($parts->table)->toContain('| `app/Foo.php` |')
        ->and($parts->after)->toContain('GitHub rejected the original comments; posted as a comment only.')
        ->and($first['github_review_id'])->toBe(7002)
        ->and($first['has_inline_comments'])->toBeFalse()
        ->and(array_column($first['items'], 'comment_id'))->toBe([null, null, null, null])
        ->and(ReviewBodyComposer::compose($review, 'first'))->toBe($world->reviews[1][3]);

    $withPills = (clone $review)->forceFill(['graphics' => ['first' => [...$first, 'applied' => ['card' => null, 'pills' => true, 'maps' => [], 'at' => 'now']]]]);
    expect(ReviewBodyComposer::compose($withPills, 'first'))
        ->toContain('<a href="https://github.com/acme/widgets/blob/abc123/app/Foo.php#L12"><img', '<a href="https://github.com/acme/widgets/blob/abc123/app/Foo.php#L99"><img')
        ->not->toContain('discussion_r')
        ->toEndWith('GitHub rejected the original comments; posted as a comment only.');
});

it('remembers that Yak opened the pull request, and assumes so when it cannot tell', function (bool $lookupFails) {
    $world = reviewJobInStyle();
    if ($lookupFails) {
        DB::listen(function (QueryExecuted $query): void {
            if (str_contains($query->sql, 'thread_repositories')) {
                throw new RuntimeException('The database went away');
            }
        });
    } else {
        YakTask::factory()->create(['repo' => 'acme/widgets', 'pr_number' => 42, 'mode' => TaskMode::Fix]);
    }

    $world->run();

    expect($world->review()->graphics['first']['yak_opened'])->toBeTrue()
        ->and($world->reviews)->toHaveCount(1);
})->with(['Yak opened it' => false, 'the lookup fails' => true]);

it('posts a plain re-review as its status line and parts, with the rollup, the policy note and the second round hint', function (bool $deepEnabled) {
    $world = reviewJobInStyle(deepEnabled: $deepEnabled);
    $world->repository->setApproval(2, 'enforce', null);
    $world->deep = new RuntimeException('stop here');
    $earlier = $world->earlierReview(['dismissed_at' => now()]);
    PrReviewComment::factory()->create(['pr_review_id' => $earlier->id, 'github_comment_id' => 777, 'file_path' => 'app/Foo.php', 'line_number' => 3, 'severity' => 'should_fix']);
    $world->priorFindings = [new ParsedPriorFinding(777, ParsedPriorFinding::STATUS_FIXED, 'Fixed.')];
    $world->threads = [['thread_id' => 'A', 'is_resolved' => false, 'comment_database_ids' => [777]]];

    $world->run();

    $review = $world->review();
    $first = $review->graphics['first'];
    $parts = reviewJobParts($review);
    $posted = $world->reviews[0][3];
    // The deeper review stopped after the post; the review as posted still had it running.
    $asPosted = $deepEnabled
        ? (clone $review)->forceFill(['deep_review' => [...$review->deep_review, 'status' => 'running', 'fast' => array_diff_key($review->deep_review['fast'], ['status_line' => true])]])
        : $review;

    expect($posted)->toBe(($deepEnabled ? $first['status_line'] . "\n\n" : '') . $parts->text())
        ->and($first['status_line'] === '')->toBe(! $deepEnabled)
        ->and($parts->before)->toStartWith('**Status of prior findings:**')
        ->and($parts->after)->toContain('<summary>Yak check policy</summary>')
        ->toEndWith('When you have addressed these, resolve the threads or comment /yak check, and Yak will look again.')
        ->and($world->events)->toContain('resolve A')
        ->and(ReviewBodyComposer::compose($asPosted, 'first'))->toBe($posted);
})->with(['with a deeper review planned' => true, 'as the final review' => false]);
