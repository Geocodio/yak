<?php

use App\Models\PrReview;
use App\Services\ReviewGraphics\FindingsTable;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Services\ReviewGraphics\ReviewItem;
use App\Services\ReviewGraphics\ReviewPills;
use App\Support\ReviewWording;

const REVIEWS_G4_PULL_URL = 'https://github.com/acme/web/pull/7';
const REVIEWS_G4_VERDICT = '**1 problem blocks this merge.** 1 more should be fixed. The details are inline below, and each proven one shows how it was checked.';
const REVIEWS_G4_RUNNING = '**First check done. A deep check is still running** because the change is large. It checks its findings by running code, so it can take ten minutes or more.';

/**
 * The stored state of a review with one blocking and one should-fix finding, the first with an inline comment.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function reviewsG4State(array $overrides = []): array
{
    return array_replace([
        'github_review_id' => 7001,
        'is_final' => true,
        'status_line' => '',
        'parts' => ['before' => '', 'verdict' => REVIEWS_G4_VERDICT, 'table' => '', 'after' => "<details><summary>For the reviewer</summary>\n\nNotes.\n</details>"],
        'counts' => ['blocking' => 1, 'should_fix' => 1, 'questions' => 0, 'nits' => 0],
        'has_inline_comments' => true,
        'items' => [
            ['file' => 'app/Foo.php', 'line' => 12, 'kind' => 'blocks', 'comment_id' => 7101],
            ['file' => 'app/Foo.php', 'line' => 13, 'kind' => 'should_fix', 'comment_id' => null],
        ],
        'details' => ['proof' => null, 'earlier' => null, 'checked_by' => null],
        'commit' => 'a1b2c3d4e5f6a7b8',
        'yak_opened' => false,
        'applied' => null,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $state
 * @param  array<string, mixed>|null  $deepReview
 */
function reviewsG4Review(array $state, string $which = 'first', ?array $deepReview = null): PrReview
{
    return (new PrReview)->forceFill([
        'repo' => 'acme/web',
        'pr_number' => 7,
        'pr_url' => REVIEWS_G4_PULL_URL,
        'graphics' => [$which => $state],
        'deep_review' => $deepReview,
    ]);
}

/**
 * @return list<ReviewItem>
 */
function reviewsG4Items(): array
{
    return ReviewBodyComposer::items(reviewsG4State());
}

function reviewsG4Card(): array
{
    return ['light' => 'https://yak.test/card-light.png', 'dark' => 'https://yak.test/card-dark.png'];
}

function reviewsG4Map(string $name, string $alt): array
{
    return ['image' => ['light' => "https://yak.test/{$name}-light.png", 'dark' => "https://yak.test/{$name}-dark.png"], 'alt' => $alt];
}

const REVIEWS_G4_AFTER = "<details><summary>For the reviewer</summary>\n\nNotes.\n</details>";

it('is the text form when nothing was applied', function () {
    $state = reviewsG4State();
    $table = FindingsTable::text(reviewsG4Items(), REVIEWS_G4_PULL_URL);

    expect(ReviewBodyComposer::compose(reviewsG4Review([...$state, 'parts' => [...$state['parts'], 'table' => $table]]), 'first'))
        ->toBe(REVIEWS_G4_VERDICT . "\n\n" . $table . "\n\n" . REVIEWS_G4_AFTER)
        ->and($table)->not->toContain('discussion_r');
});

it('is null when the review stored no state', function () {
    expect(ReviewBodyComposer::compose(reviewsG4Review(reviewsG4State()), 'deep'))->toBeNull();
});

it('puts the card, the rest sentence, the pills and the maps in the graphics form', function () {
    $state = reviewsG4State(['applied' => ['card' => reviewsG4Card(), 'pills' => true, 'maps' => [reviewsG4Map('risk', 'High risk: 2 files need attention'), reviewsG4Map('files', '9 files changed, 40 lines added and 3 removed')], 'at' => '2026-12-03T10:00:00+00:00']]);

    $body = ReviewBodyComposer::compose(reviewsG4Review($state), 'first');
    $alt = '1 problem blocks this merge. 1 blocks merge, 1 should fix. Commit a1b2c3d.';

    expect($body)->toStartWith('<picture><source media="(prefers-color-scheme: dark)" srcset="https://yak.test/card-dark.png"><img src="https://yak.test/card-light.png" alt="' . $alt . '"')
        ->toContain("\n\n1 more thing should be fixed. The details are inline below, and each proven one shows how it was checked.\n\n| File | Findings |")
        ->toContain('<a href="' . REVIEWS_G4_PULL_URL . '#discussion_r7101"><img src="' . ReviewPills::url('blocks', 'L12') . '" height="20" alt="Blocks merge, line 12"></a>')
        ->toContain('<a href="https://github.com/acme/web/blob/a1b2c3d4e5f6a7b8/app/Foo.php#L13">')
        ->toContain('alt="High risk: 2 files need attention" width="480" align="top"></picture>&emsp;<picture>')
        ->toEndWith(REVIEWS_G4_AFTER)
        ->not->toContain('**1 problem blocks this merge.**')
        ->not->toContain('[L12](');
});

it('keeps the verdict sentence when the card is missing', function () {
    $body = ReviewBodyComposer::compose(reviewsG4Review(reviewsG4State(['applied' => ['card' => null, 'pills' => true, 'maps' => [], 'at' => 'now']])), 'first');

    expect($body)->toStartWith(REVIEWS_G4_VERDICT . "\n\n| File | Findings |")
        ->not->toContain('<picture>');
});

it('keeps the text table with links to the inline comments when the pills are missing', function () {
    $body = ReviewBodyComposer::compose(reviewsG4Review(reviewsG4State(['applied' => ['card' => reviewsG4Card(), 'pills' => false, 'maps' => [], 'at' => 'now']])), 'first');

    expect($body)->toContain('[L12](' . REVIEWS_G4_PULL_URL . '#discussion_r7101) blocks merge, [L13](' . REVIEWS_G4_PULL_URL . '/files#diff-' . hash('sha256', 'app/Foo.php') . 'R13) should fix')
        ->not->toContain('<sub>Red blocks the merge');
});

it('gives a first review that a deeper review follows neither card nor table, only the maps under its status line', function (string $status, string $line) {
    $state = reviewsG4State(['is_final' => false, 'status_line' => REVIEWS_G4_RUNNING, 'applied' => ['card' => reviewsG4Card(), 'pills' => true, 'maps' => [reviewsG4Map('files', '9 files changed')], 'at' => 'now']]);
    $state['parts']['before'] = '**Status of prior findings:** 1 fixed.';

    $body = ReviewBodyComposer::compose(reviewsG4Review($state, deepReview: ['status' => $status]), 'first');
    $mapsRow = '<picture><source media="(prefers-color-scheme: dark)" srcset="https://yak.test/files-dark.png"><img src="https://yak.test/files-light.png" alt="9 files changed" width="480" align="top"></picture>';

    expect($body)->toBe($line . "\n\n" . $mapsRow . "\n\n**Status of prior findings:** 1 fixed.\n\n" . REVIEWS_G4_VERDICT . "\n\n" . REVIEWS_G4_AFTER);
})->with([
    'pending' => ['pending', REVIEWS_G4_RUNNING],
    'running' => ['running', REVIEWS_G4_RUNNING],
    'done' => ['done', '**First check.** The deep check is finished. See its result below.'],
]);

it('keeps the maps after the findings table on a final first review', function () {
    $state = reviewsG4State(['applied' => ['card' => null, 'pills' => false, 'maps' => [reviewsG4Map('files', '9 files changed')], 'at' => 'now']]);

    expect(ReviewBodyComposer::compose(reviewsG4Review($state), 'first'))
        ->toStartWith(REVIEWS_G4_VERDICT . "\n\n| File | Findings |")
        ->toContain(" should fix |\n\n<picture>")
        ->toEndWith("</picture>\n\n" . REVIEWS_G4_AFTER);
});

it('gives a first review whose deeper review failed the card and the table', function () {
    $state = reviewsG4State(['is_final' => false, 'status_line' => REVIEWS_G4_RUNNING, 'applied' => ['card' => reviewsG4Card(), 'pills' => true, 'maps' => [], 'at' => 'now']]);

    $body = ReviewBodyComposer::compose(reviewsG4Review($state, deepReview: ['status' => 'failed', 'fast' => ['status_line' => 'failed']]), 'first');

    expect($body)->toStartWith(ReviewWording::statusLine('failed', 'plain') . "\n\n<picture>")
        ->toContain('| File | Findings |')
        ->toContain('card-light');
});

it('gives a failed first review the text table before any graphics are applied', function () {
    $state = reviewsG4State(['is_final' => false, 'status_line' => REVIEWS_G4_RUNNING]);

    $body = ReviewBodyComposer::compose(reviewsG4Review($state, deepReview: ['status' => 'failed']), 'first');

    expect($body)->toBe(ReviewWording::statusLine('failed', 'plain') . "\n\n" . REVIEWS_G4_VERDICT . "\n\n" . FindingsTable::text(reviewsG4Items(), REVIEWS_G4_PULL_URL) . "\n\n" . REVIEWS_G4_AFTER);
});

it('opens a first review with its current status line', function (?string $current, string $line) {
    $state = reviewsG4State(['is_final' => false, 'status_line' => REVIEWS_G4_RUNNING]);
    $deepReview = ['status' => $current === 'failed' ? 'failed' : 'running', 'fast' => $current === null ? [] : ['status_line' => $current]];

    expect(ReviewBodyComposer::compose(reviewsG4Review($state, deepReview: $deepReview), 'first'))->toStartWith($line . "\n\n" . REVIEWS_G4_VERDICT);
})->with([
    'running' => [null, REVIEWS_G4_RUNNING],
    'posted' => ['posted', '**First check.** The deep check is finished. See its result below.'],
    'failed' => ['failed', '**First check.** The deep check did not finish, so this check stands alone.'],
]);

it('takes the status line from the deep review state when the status edit has not written one', function (string $status, string $line) {
    $state = reviewsG4State(['is_final' => false, 'status_line' => REVIEWS_G4_RUNNING]);

    expect(ReviewBodyComposer::compose(reviewsG4Review($state, deepReview: ['status' => $status, 'fast' => []]), 'first'))->toStartWith($line . "\n\n" . REVIEWS_G4_VERDICT);
})->with([
    'done' => ['done', '**First check.** The deep check is finished. See its result below.'],
    'failed' => ['failed', '**First check.** The deep check did not finish, so this check stands alone.'],
    'running' => ['running', REVIEWS_G4_RUNNING],
]);

it('gives the deep review no status line and the graphics', function () {
    $state = reviewsG4State(['is_final' => true, 'applied' => ['card' => reviewsG4Card(), 'pills' => true, 'maps' => [], 'at' => 'now']]);

    expect(ReviewBodyComposer::compose(reviewsG4Review($state, 'deep', ['status' => 'done', 'fast' => ['status_line' => 'posted']]), 'deep'))
        ->toStartWith('<picture>');
});
