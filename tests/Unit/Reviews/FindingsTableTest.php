<?php

use App\Services\ReviewGraphics\FindingsTable;
use App\Services\ReviewGraphics\ReviewBodyParts;
use App\Services\ReviewGraphics\ReviewItem;

const REVIEWS_G4_TABLE_URL = 'https://github.com/acme/web/pull/7';

function reviewsG4PillUrl(): Closure
{
    return fn (string $kind, string $label): string => "https://yak.test/review-pills/{$kind}/{$label}.png";
}

function reviewsG4DiffLink(string $path, int $line): string
{
    return REVIEWS_G4_TABLE_URL . '/files#diff-' . hash('sha256', $path) . "R{$line}";
}

it('round-trips an item through an array', function () {
    $item = new ReviewItem('a.php', 4, 'question', 99);

    expect(ReviewItem::fromArray($item->toArray()))->toEqual($item)
        ->and(ReviewItem::fromArray((new ReviewItem('b.php', null, 'nit'))->toArray()))->toEqual(new ReviewItem('b.php', null, 'nit'));
});

it('is empty below two located items', function () {
    $items = [new ReviewItem('a.php', 1, 'nit'), new ReviewItem('b.php', null, 'blocks')];

    expect(FindingsTable::text($items, REVIEWS_G4_TABLE_URL))->toBe('')
        ->and(FindingsTable::pills($items, REVIEWS_G4_TABLE_URL, 'acme/web', 'abc', reviewsG4PillUrl()))->toBe('')
        ->and(FindingsTable::text([], REVIEWS_G4_TABLE_URL))->toBe('');
});

it('writes one row per file with linked lines', function () {
    $items = [new ReviewItem('src/a.php', 12, 'should_fix'), new ReviewItem('src/a.php', 3, 'nit'), new ReviewItem('src/b.php', 5, 'blocks')];

    expect(FindingsTable::text($items, REVIEWS_G4_TABLE_URL))->toBe(implode("\n", [
        '| File | Findings |',
        '| --- | --- |',
        '| `src/b.php` | [L5](' . reviewsG4DiffLink('src/b.php', 5) . ') blocks merge |',
        '| `src/a.php` | [L12](' . reviewsG4DiffLink('src/a.php', 12) . ') should fix, [L3](' . reviewsG4DiffLink('src/a.php', 3) . ') nit |',
    ]));
});

it('orders rows by the most serious kind then path, and items by kind then line', function () {
    $items = [
        new ReviewItem('z.php', 1, 'blocks'),
        new ReviewItem('b.php', 9, 'nit'),
        new ReviewItem('a.php', 2, 'question'),
        new ReviewItem('a.php', 1, 'question'),
        new ReviewItem('c.php', 4, 'nit'),
        new ReviewItem('c.php', 2, 'should_fix'),
    ];

    $text = FindingsTable::text($items, REVIEWS_G4_TABLE_URL);
    $paths = [];
    preg_match_all('/^\| `([^`]+)`/m', $text, $paths);

    expect($paths[1])->toBe(['z.php', 'c.php', 'a.php', 'b.php'])
        ->and(strpos($text, 'L1](' . reviewsG4DiffLink('a.php', 1)))->toBeLessThan(strpos($text, 'L2](' . reviewsG4DiffLink('a.php', 2)))
        ->and(strpos($text, 'should fix'))->toBeLessThan(strpos($text, 'L4]'));
});

it('leaves out items without a line before counting', function () {
    $items = [new ReviewItem('a.php', 1, 'nit'), new ReviewItem('b.php', null, 'blocks'), new ReviewItem('c.php', null, 'blocks')];

    expect(FindingsTable::text($items, REVIEWS_G4_TABLE_URL))->toBe('');

    $items[] = new ReviewItem('d.php', 2, 'nit');

    expect(FindingsTable::text($items, REVIEWS_G4_TABLE_URL))->not->toContain('b.php')->toContain('d.php');
});

it('cuts at eight rows and names the rest', function (int $files, string $expected) {
    $items = array_map(fn (int $number): ReviewItem => new ReviewItem(sprintf('f%02d.php', $number), 1, 'nit'), range(1, $files));
    $text = FindingsTable::text($items, REVIEWS_G4_TABLE_URL);

    expect(substr_count($text, "\n| `"))->toBe(8)
        ->and($text)->toContain($expected);
})->with([
    'two more files' => [10, "\n\nand 2 more files"],
    'one more file' => [9, "\n\nand 1 more file"],
]);

it('has no more files line at eight files', function () {
    $items = array_map(fn (int $number): ReviewItem => new ReviewItem("f{$number}.php", 1, 'nit'), range(1, 8));

    expect(FindingsTable::text($items, REVIEWS_G4_TABLE_URL))->not->toContain('more file');
});

it('keeps a path with a backtick, a pipe or a newline inside its row', function (string $path) {
    $items = [new ReviewItem($path, 1, 'nit'), new ReviewItem('ok.php', 2, 'nit')];
    $lines = explode("\n", FindingsTable::text($items, REVIEWS_G4_TABLE_URL));

    expect($lines)->toHaveCount(4);
    // header, divider and two rows, each with exactly its own unescaped pipes.
    foreach (array_slice($lines, 2) as $row) {
        expect(preg_match_all('/(?<!\\\\)\|/', $row))->toBe(3);
    }
    expect($lines[2])->not->toContain('``');
})->with([
    'backtick' => ['src/a`b.php'],
    'pipe' => ['src/a|b.php'],
    'newline' => ["src/a\nb.php"],
]);

it('writes pills that link to a comment or to the file at the commit', function () {
    $items = [
        new ReviewItem('src/my file.php', 7, 'blocks', 555),
        new ReviewItem('src/my file.php', 9, 'question'),
        new ReviewItem('b.php', 2, 'should_fix', 556),
    ];

    $text = FindingsTable::pills($items, REVIEWS_G4_TABLE_URL, 'acme/web', 'deadbeef', reviewsG4PillUrl());

    expect($text)
        ->toContain('<a href="' . REVIEWS_G4_TABLE_URL . '#discussion_r555"><img src="https://yak.test/review-pills/blocks/L7.png" height="20" alt="Blocks merge, line 7"></a> <a href="https://github.com/acme/web/blob/deadbeef/src/my%20file.php#L9"><img src="https://yak.test/review-pills/question/L9.png" height="20" alt="Question, line 9"></a>')
        ->toContain('<a href="' . REVIEWS_G4_TABLE_URL . '#discussion_r556">')
        ->toContain('| File | Findings |');
});

it('escapes values inside pill attributes', function () {
    $items = [new ReviewItem('a"b.php', 1, 'nit'), new ReviewItem('c.php', 2, 'nit')];

    $text = FindingsTable::pills($items, REVIEWS_G4_TABLE_URL, 'acme/web', 'abc', fn (string $kind, string $label): string => 'https://yak.test/p?kind=' . $kind . '&label="' . $label);

    expect($text)->toContain('blob/abc/a%22b.php#L1')->toContain('&amp;label=&quot;L1')->not->toContain('label="L');
});

it('closes the pills with a legend naming only the kinds present', function () {
    $all = [new ReviewItem('a.php', 1, 'question'), new ReviewItem('b.php', 1, 'nit'), new ReviewItem('c.php', 1, 'should_fix'), new ReviewItem('d.php', 1, 'blocks')];
    $some = [new ReviewItem('a.php', 1, 'question'), new ReviewItem('b.php', 1, 'should_fix')];

    expect(FindingsTable::pills($all, REVIEWS_G4_TABLE_URL, 'acme/web', 'abc', reviewsG4PillUrl()))
        ->toEndWith('<sub>Red blocks the merge, orange should be fixed, grey is a nit, purple is a question. Each one opens its comment.</sub>')
        ->and(FindingsTable::pills($some, REVIEWS_G4_TABLE_URL, 'acme/web', 'abc', reviewsG4PillUrl()))
        ->toEndWith('<sub>Orange should be fixed, purple is a question. Each one opens its comment.</sub>');
});

it('puts the more files line between the table and the legend', function () {
    $items = array_map(fn (int $number): ReviewItem => new ReviewItem("f{$number}.php", 1, 'nit'), range(1, 9));

    expect(FindingsTable::pills($items, REVIEWS_G4_TABLE_URL, 'acme/web', 'abc', reviewsG4PillUrl()))->toContain("|\n\nand 1 more file\n\n<sub>Grey is a nit.");
});

it('leaves out items without a known kind, a line of 1 or more, or a path', function (ReviewItem $bad) {
    $items = [new ReviewItem('a.php', 1, 'nit'), new ReviewItem('b.php', 2, 'nit'), $bad];
    $text = FindingsTable::text($items, REVIEWS_G4_TABLE_URL);

    expect(substr_count($text, "\n| `"))->toBe(2)
        ->and($text)->not->toContain('evil')
        ->and(FindingsTable::pills($items, REVIEWS_G4_TABLE_URL, 'acme/web', 'abc', reviewsG4PillUrl()))->not->toContain('evil');
})->with([
    'unknown kind' => [new ReviewItem('evil.php', 3, 'x](http://evil)')],
    'missing kind' => [ReviewItem::fromArray(['file' => 'evil.php', 'line' => 3])],
    'line zero' => [new ReviewItem('evil.php', 0, 'nit')],
    'negative line' => [new ReviewItem('evil.php', -3, 'nit')],
    'empty path' => [new ReviewItem('', 3, 'nit')],
    'blank path' => [new ReviewItem("  \n ", 3, 'nit')],
]);

it('counts only valid items toward the minimum', function () {
    $items = [new ReviewItem('a.php', 1, 'nit'), new ReviewItem('b.php', 0, 'nit'), new ReviewItem('c.php', 1, 'bogus')];

    expect(FindingsTable::text($items, REVIEWS_G4_TABLE_URL))->toBe('');
});

it('keeps an at sign in a path inside the code span and a Yak marker out of it', function () {
    $items = [new ReviewItem('src/@scope/a.php', 1, 'nit'), new ReviewItem('a/<!-- yak:status -->.php', 2, 'nit')];

    foreach ([FindingsTable::text($items, REVIEWS_G4_TABLE_URL), FindingsTable::pills($items, REVIEWS_G4_TABLE_URL, 'acme/web', 'abc', reviewsG4PillUrl())] as $text) {
        expect($text)->toContain('`src/@scope/a.php`')
            ->and($text)->not->toContain('<!-- yak:')
            ->and($text)->toContain('&lt;!-- yak:status');
    }
});

it('links an item to its inline comment in the text form only when asked', function () {
    $items = [new ReviewItem('app/A.php', 4, 'blocks', 55), new ReviewItem('app/A.php', 9, 'nit')];

    expect(FindingsTable::text($items, REVIEWS_G4_TABLE_URL))->not->toContain('discussion_r')
        ->and(FindingsTable::text($items, REVIEWS_G4_TABLE_URL, linkComments: true))
        ->toContain('[L4](' . REVIEWS_G4_TABLE_URL . '#discussion_r55) blocks merge, [L9](' . reviewsG4DiffLink('app/A.php', 9) . ') nit');
});

it('joins the parts that are not empty with a blank line', function () {
    expect((new ReviewBodyParts('Before.', '**Verdict.**', '| table |', 'After.'))->text())->toBe("Before.\n\n**Verdict.**\n\n| table |\n\nAfter.")
        ->and((new ReviewBodyParts('', '**Verdict.**', '', 'After.'))->text())->toBe("**Verdict.**\n\nAfter.")
        ->and((new ReviewBodyParts('', '', '', 'After.'))->text())->toBe('After.');
});

it('composes the body with another verdict block, table and block after the table', function () {
    $parts = new ReviewBodyParts('Before.', '**Verdict.**', '| text table |', 'After.');

    expect($parts->with('<picture>card</picture>', '| pill table |', 'maps'))->toBe("Before.\n\n<picture>card</picture>\n\n| pill table |\n\nmaps\n\nAfter.")
        ->and($parts->with('**Verdict.**', ''))->toBe("Before.\n\n**Verdict.**\n\nAfter.");
});

it('round-trips through an array', function () {
    $parts = new ReviewBodyParts('Before.', '**Verdict.**', '| table |', 'After.');

    expect($parts->toArray())->toBe(['before' => 'Before.', 'verdict' => '**Verdict.**', 'table' => '| table |', 'after' => 'After.'])
        ->and(ReviewBodyParts::fromArray($parts->toArray()))->toEqual($parts)
        ->and(ReviewBodyParts::fromArray([])->text())->toBe('');
});

it('maps a severity to the kind of an item', function (string $severity, string $kind) {
    expect(ReviewItem::kindFor($severity))->toBe($kind);
})->with([
    'must fix' => ['must_fix', 'blocks'],
    'should fix' => ['should_fix', 'should_fix'],
    'consider' => ['consider', 'nit'],
]);
