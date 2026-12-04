<?php

use App\Models\PrReview;
use App\Services\ReviewGraphics\FindingsTable;
use App\Services\ReviewGraphics\ReviewBodyComposer;
use App\Services\ReviewGraphics\ReviewItem;
use App\Services\ReviewGraphics\ReviewPills;
use App\Support\ReviewWording;
use Tests\TestCase;

uses(TestCase::class);

const COMPOSER_PULL_URL = 'https://github.com/acme/web/pull/7';
const COMPOSER_VERDICT = '**1 problem blocks this merge.** 1 more should be fixed. The details are inline below, and each proven one shows how it was checked.';
const COMPOSER_RUNNING = '**First pass done. A deeper review is still running** because the change is large. It checks its findings by running code, so it can take ten minutes or more.';

/**
 * The stored state of a review with one blocking and one should-fix finding, the first with an inline comment.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function composerState(array $overrides = []): array
{
    return array_replace([
        'github_review_id' => 7001,
        'is_final' => true,
        'status_line' => '',
        'parts' => ['before' => '', 'verdict' => COMPOSER_VERDICT, 'table' => '', 'after' => "<details><summary>For the reviewer</summary>\n\nNotes.\n</details>"],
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
function composerReview(array $state, string $which = 'first', ?array $deepReview = null): PrReview
{
    return (new PrReview)->forceFill([
        'repo' => 'acme/web',
        'pr_number' => 7,
        'pr_url' => COMPOSER_PULL_URL,
        'graphics' => [$which => $state],
        'deep_review' => $deepReview,
    ]);
}

/**
 * @return list<ReviewItem>
 */
function composerItems(): array
{
    return ReviewBodyComposer::items(composerState());
}

function composerCard(): array
{
    return ['light' => 'https://yak.test/card-light.png', 'dark' => 'https://yak.test/card-dark.png'];
}

function composerMap(string $name, string $alt): array
{
    return ['image' => ['light' => "https://yak.test/{$name}-light.png", 'dark' => "https://yak.test/{$name}-dark.png"], 'alt' => $alt];
}

const COMPOSER_AFTER = "<details><summary>For the reviewer</summary>\n\nNotes.\n</details>";

it('is the text form when nothing was applied', function () {
    $state = composerState();
    $table = FindingsTable::text(composerItems(), COMPOSER_PULL_URL);

    expect(ReviewBodyComposer::compose(composerReview([...$state, 'parts' => [...$state['parts'], 'table' => $table]]), 'first'))
        ->toBe(COMPOSER_VERDICT . "\n\n" . $table . "\n\n" . COMPOSER_AFTER)
        ->and($table)->not->toContain('discussion_r');
});

it('is null when the review stored no state', function () {
    expect(ReviewBodyComposer::compose(composerReview(composerState()), 'deep'))->toBeNull();
});

it('puts the card, the rest sentence, the pills and the maps in the graphics form', function () {
    $state = composerState(['applied' => ['card' => composerCard(), 'pills' => true, 'maps' => [composerMap('risk', 'High risk: 2 files need attention'), composerMap('files', '9 files changed, 40 lines added and 3 removed')], 'at' => '2026-12-03T10:00:00+00:00']]);

    $body = ReviewBodyComposer::compose(composerReview($state), 'first');
    $alt = '1 problem blocks this merge. 1 blocks merge, 1 should fix. Commit a1b2c3d.';

    expect($body)->toStartWith('<picture><source media="(prefers-color-scheme: dark)" srcset="https://yak.test/card-dark.png"><img src="https://yak.test/card-light.png" alt="' . $alt . '"')
        ->toContain("\n\n1 more thing should be fixed. The details are inline below, and each proven one shows how it was checked.\n\n| File | Findings |")
        ->toContain('<a href="' . COMPOSER_PULL_URL . '#discussion_r7101"><img src="' . ReviewPills::url('blocks', 'L12') . '" height="20" alt="Blocks merge, line 12"></a>')
        ->toContain('<a href="https://github.com/acme/web/blob/a1b2c3d4e5f6a7b8/app/Foo.php#L13">')
        ->toContain('alt="High risk: 2 files need attention" width="480" align="top"></picture>&emsp;<picture>')
        ->toEndWith(COMPOSER_AFTER)
        ->not->toContain('**1 problem blocks this merge.**')
        ->not->toContain('[L12](');
});

it('keeps the verdict sentence when the card is missing', function () {
    $body = ReviewBodyComposer::compose(composerReview(composerState(['applied' => ['card' => null, 'pills' => true, 'maps' => [], 'at' => 'now']])), 'first');

    expect($body)->toStartWith(COMPOSER_VERDICT . "\n\n| File | Findings |")
        ->not->toContain('<picture>');
});

it('keeps the text table with links to the inline comments when the pills are missing', function () {
    $body = ReviewBodyComposer::compose(composerReview(composerState(['applied' => ['card' => composerCard(), 'pills' => false, 'maps' => [], 'at' => 'now']])), 'first');

    expect($body)->toContain('[L12](' . COMPOSER_PULL_URL . '#discussion_r7101) blocks merge, [L13](' . COMPOSER_PULL_URL . '/files#diff-' . hash('sha256', 'app/Foo.php') . 'R13) should fix')
        ->not->toContain('<sub>Red blocks the merge');
});

it('gives a first review that a deeper review follows neither card nor table, only the maps under its status line', function (string $status, string $line) {
    $state = composerState(['is_final' => false, 'status_line' => COMPOSER_RUNNING, 'applied' => ['card' => composerCard(), 'pills' => true, 'maps' => [composerMap('files', '9 files changed')], 'at' => 'now']]);
    $state['parts']['before'] = '**Status of prior findings:** 1 fixed.';

    $body = ReviewBodyComposer::compose(composerReview($state, deepReview: ['status' => $status]), 'first');
    $mapsRow = '<picture><source media="(prefers-color-scheme: dark)" srcset="https://yak.test/files-dark.png"><img src="https://yak.test/files-light.png" alt="9 files changed" width="480" align="top"></picture>';

    expect($body)->toBe($line . "\n\n" . $mapsRow . "\n\n**Status of prior findings:** 1 fixed.\n\n" . COMPOSER_VERDICT . "\n\n" . COMPOSER_AFTER);
})->with([
    'pending' => ['pending', COMPOSER_RUNNING],
    'running' => ['running', COMPOSER_RUNNING],
    'done' => ['done', '**First pass.** The deeper review is finished. See the review below.'],
]);

it('keeps the maps after the findings table on a final first review', function () {
    $state = composerState(['applied' => ['card' => null, 'pills' => false, 'maps' => [composerMap('files', '9 files changed')], 'at' => 'now']]);

    expect(ReviewBodyComposer::compose(composerReview($state), 'first'))
        ->toStartWith(COMPOSER_VERDICT . "\n\n| File | Findings |")
        ->toContain(" should fix |\n\n<picture>")
        ->toEndWith("</picture>\n\n" . COMPOSER_AFTER);
});

it('gives a first review whose deeper review failed the card and the table', function () {
    $state = composerState(['is_final' => false, 'status_line' => COMPOSER_RUNNING, 'applied' => ['card' => composerCard(), 'pills' => true, 'maps' => [], 'at' => 'now']]);

    $body = ReviewBodyComposer::compose(composerReview($state, deepReview: ['status' => 'failed', 'fast' => ['status_line' => 'failed']]), 'first');

    expect($body)->toStartWith(ReviewWording::statusLine('failed', 'plain') . "\n\n<picture>")
        ->toContain('| File | Findings |')
        ->toContain('card-light');
});

it('gives a failed first review the text table before any graphics are applied', function () {
    $state = composerState(['is_final' => false, 'status_line' => COMPOSER_RUNNING]);

    $body = ReviewBodyComposer::compose(composerReview($state, deepReview: ['status' => 'failed']), 'first');

    expect($body)->toBe(ReviewWording::statusLine('failed', 'plain') . "\n\n" . COMPOSER_VERDICT . "\n\n" . FindingsTable::text(composerItems(), COMPOSER_PULL_URL) . "\n\n" . COMPOSER_AFTER);
});

it('opens a first review with its current status line', function (?string $current, string $line) {
    $state = composerState(['is_final' => false, 'status_line' => COMPOSER_RUNNING]);
    $deepReview = ['status' => $current === 'failed' ? 'failed' : 'running', 'fast' => $current === null ? [] : ['status_line' => $current]];

    expect(ReviewBodyComposer::compose(composerReview($state, deepReview: $deepReview), 'first'))->toStartWith($line . "\n\n" . COMPOSER_VERDICT);
})->with([
    'running' => [null, COMPOSER_RUNNING],
    'posted' => ['posted', '**First pass.** The deeper review is finished. See the review below.'],
    'failed' => ['failed', '**First pass.** The deeper review did not finish, so this review stands alone.'],
]);

it('takes the status line from the deep review state when the status edit has not written one', function (string $status, string $line) {
    $state = composerState(['is_final' => false, 'status_line' => COMPOSER_RUNNING]);

    expect(ReviewBodyComposer::compose(composerReview($state, deepReview: ['status' => $status, 'fast' => []]), 'first'))->toStartWith($line . "\n\n" . COMPOSER_VERDICT);
})->with([
    'done' => ['done', '**First pass.** The deeper review is finished. See the review below.'],
    'failed' => ['failed', '**First pass.** The deeper review did not finish, so this review stands alone.'],
    'running' => ['running', COMPOSER_RUNNING],
]);

it('gives the deep review no status line and the graphics', function () {
    $state = composerState(['is_final' => true, 'applied' => ['card' => composerCard(), 'pills' => true, 'maps' => [], 'at' => 'now']]);

    expect(ReviewBodyComposer::compose(composerReview($state, 'deep', ['status' => 'done', 'fast' => ['status_line' => 'posted']]), 'deep'))
        ->toStartWith('<picture>');
});

it('draws the card from the counts the verdict used', function (array $counts, string $verdict, string $headline, array $labels) {
    $props = ReviewBodyComposer::cardProps(composerState(['counts' => $counts]));

    expect($props['verdict'])->toBe($verdict)
        ->and($props['headline'])->toBe($headline)
        ->and($props['headline'])->toBe(ReviewWording::plainVerdict($counts['blocking'], $counts['should_fix'], $counts['questions']))
        ->and(array_column($props['counts'], 'label'))->toBe($labels)
        ->and($props['commit'])->toBe('a1b2c3d');
})->with([
    'one blocking' => [['blocking' => 1, 'should_fix' => 2, 'questions' => 1, 'nits' => 2], 'blocks', '1 problem blocks this merge', ['1 blocks merge', '2 should fix', '2 nits', '1 question']],
    'two blocking' => [['blocking' => 2, 'should_fix' => 0, 'questions' => 2, 'nits' => 1], 'blocks', '2 problems block this merge', ['2 block merge', '1 nit', '2 questions']],
    'should fix only' => [['blocking' => 0, 'should_fix' => 1, 'questions' => 0, 'nits' => 0], 'should_fix', 'Nothing blocks this merge', ['1 should fix']],
    'nits only' => [['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 3], 'clean', 'LGTM', ['3 nits']],
    'questions only' => [['blocking' => 0, 'should_fix' => 0, 'questions' => 1, 'nits' => 0], 'clean', 'No problems found', ['1 question']],
    'clean' => [['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 0], 'clean', 'LGTM', []],
]);

it('lists the detail lines that apply, in order', function () {
    $props = ReviewBodyComposer::cardProps(composerState(['details' => ['proof' => '1 traced', 'earlier' => null, 'checked_by' => 'logic and security']]));
    $all = ReviewBodyComposer::cardProps(composerState(['details' => ['proof' => '2 reproduced by running code', 'earlier' => '1 finding fixed', 'checked_by' => 'logic']]));

    expect($props['details'])->toBe([['label' => 'Proof', 'value' => '1 traced'], ['label' => 'Checked by', 'value' => 'logic and security']])
        ->and(array_column($all['details'], 'label'))->toBe(['Proof', 'Earlier', 'Checked by'])
        ->and(ReviewBodyComposer::cardProps(composerState())['details'])->toBe([]);
});

it('writes the alt text of a clean card without counts', function () {
    expect(ReviewBodyComposer::cardAlt(composerState(['counts' => ['blocking' => 0, 'should_fix' => 0, 'questions' => 0, 'nits' => 0]])))
        ->toBe('LGTM. Commit a1b2c3d.');
});

it('names on the card the same counts as the check title, under the verdict headline', function (int $blocking, int $shouldFix, int $questions, int $nits) {
    $props = ReviewBodyComposer::cardProps(composerState(['counts' => ['blocking' => $blocking, 'should_fix' => $shouldFix, 'questions' => $questions, 'nits' => $nits]]));
    $title = ReviewWording::checkTitle($blocking, $shouldFix, $questions, $nits);
    $titleCounts = $title === 'Done · no problems found' ? [] : explode(', ', substr($title, strlen('Done · ')));
    $cardCounts = array_column($props['counts'], 'label');
    sort($titleCounts);
    sort($cardCounts);

    expect($cardCounts)->toBe($titleCounts)
        ->and($props['headline'])->toBe(ReviewWording::plainVerdict($blocking, $shouldFix, $questions))
        ->and(ReviewWording::verdict($blocking, $shouldFix, $questions, $nits, true))->toStartWith($title === 'Done · no problems found' ? 'LGTM' : '**' . $props['headline'] . '.**');
})->with([
    'clean' => [0, 0, 0, 0],
    'one of each' => [1, 1, 1, 1],
    'plural' => [2, 3, 2, 4],
    'blocking only' => [1, 0, 0, 0],
    'should fix only' => [0, 2, 0, 0],
    'questions only' => [0, 0, 3, 0],
    'nits only' => [0, 0, 0, 1],
    'blocking and nits' => [3, 0, 0, 2],
]);
