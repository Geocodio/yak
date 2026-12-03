<?php

use App\Support\MarkdownText;

it('rejects text that holds a token a live GitHub construct needs', function (string $text) {
    expect(MarkdownText::isInert($text))->toBeFalse();
})->with([
    'mention' => ['@octocat'],
    'mention after a dot' => ['foo.@octocat'],
    'mention after a dash' => ['foo-@octocat'],
    'mention in emphasis' => ['_@octocat_'],
    'email address' => ['a@b.co'],
    'issue reference' => ['Fixes #1'],
    'issue reference after a letter' => ['x#12'],
    'GH reference' => ['Fixes GH-1'],
    'lower-case GH reference' => ['fixes gh-12'],
    'cross-repository reference' => ['owner/repo#12'],
    'issue path' => ['Fixes owner/repo/issues/1'],
    'pull path' => ['see pull/12'],
    'Yak marker' => ['<!-- yak:header -->'],
    'nested marker' => ['<!-<!-- x -->- yak:notes -->'],
    'HTML tag' => ['<img src=x>'],
    'autolink' => ['<https://evil.example>'],
    'numeric character reference' => ['&#64;octocat'],
    'named character reference' => ['&amp;'],
    'URL' => ['https://evil.example'],
    'upper-case URL' => ['HTTPS://EVIL.EXAMPLE'],
    'other scheme' => ['ftp://evil.example'],
    'www host' => ['www.evil.example'],
    'mailto' => ['mailto:a'],
    'GitHub host' => ['github.com/o/r'],
    'image' => ['![a](p.png)'],
    'link' => ['[text](//evil.example)'],
    'link with nested parentheses' => ['[a](//evil.com/x(a(b)))'],
    'reference definition' => ['[x]: //evil.example'],
    'link across a line break' => ["[x]\n(//evil.example)"],
    'reference link' => ['[text][1]'],
    'span across a list item' => ["`a\n- @octocat `"],
    'span across a heading' => ["`a\n# @octocat `"],
    'table row' => ['| `x | @octocat` | y |'],
    'unclosed fence in a list item' => ["- item\n  ```\n  code\n\n@octocat fixes #12"],
]);

it('accepts plain sentences with code spans', function (string $text) {
    expect(MarkdownText::isInert($text))->toBeTrue();
})->with([
    'bold and code spans' => ["- **Checkout form.** `CheckoutForm` now calls `OrderService::send()`, which reads `config/shop.php` and `\$a['k']`."],
    'test counts' => ['Ran 3,698 unit and feature tests and 67 browser tests locally.'],
    'number sign without a digit' => ['The C# code is unchanged.'],
    'colon and slash' => ['either/or: yes'],
    'number without a sign' => ['fixes 1 problem'],
]);
