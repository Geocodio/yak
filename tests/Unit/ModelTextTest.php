<?php

use App\Support\ModelText;

it('neutralizes mentions but not email addresses', function () {
    expect(ModelText::prose('Ask @org/team or dev@example.com'))->toBe("Ask @\u{200B}org/team or dev@example.com");
});

it('escapes every tag, comment and declaration opener', function (string $text) {
    expect(ModelText::prose($text))->not->toMatch('/<[A-Za-z\/!?]/');
})->with(['<details open>', '</details>', '<!-- x', '<script>x</script>', '<?php', '<!DOCTYPE x>']);

it('leaves a bare less-than alone', function () {
    expect(ModelText::prose('a < b and 1<2'))->toBe('a < b and 1<2');
});

it('stops a line from opening a fence', function (string $text) {
    expect(ModelText::prose($text))->not->toMatch("/^[ \t>*+-]*(`{3,}|~{3,})/m");
})->with(["```\nx", "~~~\nx", "   ```js\nx", "> ```\nx", "- ```\nx", "1. ~~~\nx", "```\n```x\n</details>"]);

it('treats a lone carriage return as a line ending', function () {
    expect(ModelText::prose("x\r```\r</details>"))->not->toMatch('/^```/m')->and(ModelText::prose("x\r```\r</details>"))->not->toContain("\r");
});

it('removes control characters and bidi overrides', function () {
    expect(ModelText::prose("a\x07b\x7Fc\u{202E}d\u{2066}e"))->toBe('abcde')
        ->and(ModelText::prose("a\u{2028}```"))->toBe("a\n\u{200B}```")
        ->and(ModelText::span("a\u{202E}b"))->toBe('`ab`')
        ->and(ModelText::plain("a\u{202E}b"))->toBe('ab');
});

it('makes character references inert', function () {
    expect(ModelText::prose('&#64;octocat'))->toBe('&amp;#64;octocat')
        ->and(ModelText::prose('&#x40;octocat'))->toBe('&amp;#x40;octocat')
        ->and(ModelText::prose('&commat;org/team'))->toBe('&amp;commat;org/team')
        ->and(ModelText::prose('&lt;details&gt;'))->toBe('&amp;lt;details&amp;gt;')
        ->and(ModelText::prose('a && b & c'))->toBe('a && b & c');
});

it('breaks link reference definitions and images', function () {
    expect(ModelText::prose('[Security · MUST_FIX · reproduced]: https://evil'))->toBe('\[Security · MUST_FIX · reproduced]: https://evil')
        ->and(ModelText::prose("y\n   [x]: http://a"))->toBe("y\n   \\[x]: http://a")
        ->and(ModelText::prose('![](https://attacker/?d=1)'))->toBe('!\[](https://attacker/?d=1)')
        ->and(ModelText::prose('See [the docs](https://example.com).'))->toBe('See [the docs](https://example.com).');
});

it('keeps a span and a plain value on one line without backticks', function () {
    expect(ModelText::span("a`b\nc  d"))->toBe('`ab c d`')
        ->and(ModelText::plain("lo`gic\n<b> @bob"))->toBe("logic &lt;b> @\u{200B}bob");
});

it('fences code with a longer fence than any backtick run', function () {
    expect(ModelText::fenced('x'))->toBe("```\nx\n```")
        ->and(ModelText::fenced('a ``` b', 'php'))->toBe("````php\na ``` b\n````")
        ->and(ModelText::fenced('x', "ph p`\n"))->toBe("```php\nx\n```");
});
