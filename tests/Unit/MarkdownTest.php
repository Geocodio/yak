<?php

use App\Support\Markdown;

it('renders markdown to html', function () {
    expect(Markdown::toHtml('A **bold** `call`.'))
        ->toContain('<strong>bold</strong>')
        ->toContain('<code>call</code>');
});

it('strips embedded html and unsafe links', function () {
    $html = Markdown::toHtml('Hi <script>alert(1)</script> <img src=x onerror=alert(1)> [x](javascript:alert(1))');

    expect($html)->not->toContain('<script>')
        ->and($html)->not->toContain('<img')
        ->and($html)->not->toContain('javascript:');
});

it('returns an empty string for blank markdown', function (?string $input) {
    expect(Markdown::toHtml($input))->toBe('')
        ->and(Markdown::toPlainText($input))->toBe('');
})->with([null, '', '   ', "\n\n"]);

it('flattens markdown to a single plain line', function () {
    $text = Markdown::toPlainText("## Summary\n\nRemoves the dead `continue` guards\nand **short-circuits** the scan.");

    expect($text)->toBe('Summary Removes the dead continue guards and short-circuits the scan.');
});

it('writes the source line of each block that takes a comment, and only when asked', function () {
    $text = "First.\n\n- one\n- two\n\n```\ncode\n```\n\n## Last";
    preg_match_all('/<(\w+) data-line="(\d+)"/', Markdown::toHtml($text, hasLines: true), $found);

    expect(array_map(null, $found[1], $found[2]))->toBe([['p', '1'], ['li', '3'], ['li', '4'], ['code', '6'], ['h2', '10']])
        ->and(Markdown::toHtml($text))->not->toContain('data-line');
});

it('decodes entities when flattening', function () {
    expect(Markdown::toPlainText('Penalty <= 0 & "quoted"'))->toBe('Penalty <= 0 & "quoted"');
});

it('limits the flattened text when a limit is given', function () {
    expect(Markdown::toPlainText('**One** two three four', 9))->toBe('One two t...');
});

it('renders a title with only its code spans formatted, like GitHub does', function (?string $title, string $html) {
    expect(Markdown::titleToHtml($title))->toBe($html);
})->with([
    'code span' => ["Typing an ID (`353564`)\ninto search", 'Typing an ID (<code>353564</code>) into search'],
    'double backticks' => ['Use ``a ` b`` here', 'Use <code>a ` b</code> here'],
    'underscores stay' => ['Update __init__.py', 'Update __init__.py'],
    'angle brackets stay' => ['Use Array<string> for ids', 'Use Array&lt;string&gt; for ids'],
    'html inside code is escaped' => ['Strip `<script>` tags', 'Strip <code>&lt;script&gt;</code> tags'],
    'no links' => ['See [docs](https://example.com) and https://example.com', 'See [docs](https://example.com) and https://example.com'],
    'unclosed backtick' => ['A ` alone', 'A ` alone'],
    'empty' => [null, ''],
    'padded code span' => ['  Run `` `ls` ``  ', 'Run <code>`ls`</code>'],
    'a space on one side stays' => ['Keep ` a` as is', 'Keep <code> a</code> as is'],
    'two code spans' => ['`a` and `b`', '<code>a</code> and <code>b</code>'],
]);

it('counts the blank lines at the start in the line of a block', function (): void {
    expect(Markdown::toHtml("\n\nText", hasLines: true))->toContain('data-line="3"');
});
