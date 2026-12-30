import assert from 'node:assert/strict';
import { test } from 'node:test';
import { codeStanding, commentFrom, commitOfLine, cutQuote, isWorthReading, readyQuestions, startLineOf, textStanding } from './places.ts';

test('the ready questions fit the place', () => {
    assert.equal(readyQuestions('code:a.php:RIGHT:1')[0], 'Why is this needed?');
    assert.equal(readyQuestions('all')[0], 'What does this change do?');
});

test('a comment from an answer has no line of sources and no links', () => {
    assert.equal(commentFrom('See [line 4](#code:a.php:RIGHT:4).\n\n[a.php:4](#code:a.php:RIGHT:4)'), 'See line 4.');
    assert.equal(commentFrom('Only [ABC-1](#issue:ABC-1:2) says so.'), 'Only ABC-1 says so.');
});

test('a last line that says more than its sources stays', () => {
    assert.equal(commentFrom('Yes.\nBut [line 4](#code:a.php:RIGHT:4) breaks.'), 'Yes.\nBut line 4 breaks.');
    assert.equal(commentFrom('Yes.\nSource: [a](#pr:2) and [b](#pr:3).'), 'Yes.');
});

test('a path with parentheses leaves nothing of its link', () => {
    assert.equal(commentFrom('See [page](#code:app/(auth)/page.tsx:RIGHT:4) here.'), 'See page here.');
});

const patch = '@@ -1,2 +1,3 @@\n first\n-old\n+return true;\n+last';

test('code that moved is still there, changed or removed code is gone', () => {
    assert.equal(codeStanding(patch, 'new', 2, 'return true;', true), 'there');
    assert.equal(codeStanding(patch, 'new', 3, 'return true;\nlast', true), 'there');
    assert.equal(codeStanding(patch, 'old', 2, 'old', true), 'there');
    assert.equal(codeStanding(patch, 'new', 1, 'return true;', true), 'moved');
    assert.equal(codeStanding(patch, 'new', 2, 'return false;', true), 'gone');
    assert.equal(codeStanding(patch, 'new', 2, 'return false;', false), 'unknown');
    assert.equal(codeStanding(patch, 'new', 40, 'never shown', true), 'unknown');
    assert.equal(startLineOf('code:a.php:RIGHT:3', 'return true;\nlast'), 2);
    assert.equal(startLineOf('pr:3', 'a\nb'), null);
});

test('a long quote keeps its end, and still stands at its line', () => {
    const lines = Array.from({ length: 1_200 }, (_, index) => `line ${index} ${'x'.repeat(50)}`);
    const long = `@@ -0,0 +1,1200 @@\n${lines.map((line) => `+${line}`).join('\n')}`;
    const quote = cutQuote(lines.join('\n'));
    const wide = 'y'.repeat(70_000);

    assert.ok(quote.length <= 60_000 && quote.startsWith('line ') && quote.endsWith(lines[1_199]));
    assert.equal(codeStanding(long, 'new', 1_200, quote, true), 'there');
    assert.equal(cutQuote('short\n'), 'short\n');
    assert.equal(codeStanding(`@@ -0,0 +1 @@\n+${wide}`, 'new', 1, cutQuote(`a\n${wide}`), true), 'there');
    assert.equal(codeStanding(`@@ -0,0 +1 @@\n+${'z'.repeat(70_000)}`, 'new', 1, cutQuote(wide), true), 'gone');
});

test('a line that the diff hides is unknown, also when its text stands elsewhere', () => {
    assert.equal(codeStanding(patch, 'new', 40, 'return true;', true), 'unknown');
    assert.equal(codeStanding(patch, 'new', 4, 'last\nfirst', true), 'unknown');
    assert.equal(codeStanding(patch, 'new', 4, 'return true;\nlast', true), 'moved');
});

test('a comment names the commit whose lines the page shows, or no line at all', () => {
    const place = (side) => `code:a.php:${side}:2`;
    const one = { kind: 'commit', commit: { sha: 'older' } };
    const since = { kind: 'since', from: 'older', commits: 1 };

    assert.equal(commitOfLine(place('RIGHT'), 'there', { kind: 'all' }, 'head'), 'head');
    assert.equal(commitOfLine(place('LEFT'), 'there', { kind: 'all' }, 'head'), 'head');
    assert.equal(commitOfLine(place('RIGHT'), 'there', since, 'head'), 'head');
    assert.equal(commitOfLine(place('RIGHT'), 'there', one, 'head'), 'older');
    assert.equal(commitOfLine(place('LEFT'), 'there', since, 'head'), null);
    assert.equal(commitOfLine(place('LEFT'), 'there', one, 'head'), null);
    assert.equal(commitOfLine(place('RIGHT'), 'moved', { kind: 'all' }, 'head'), null);
    assert.equal(commitOfLine('pr:3', 'there', { kind: 'all' }, 'head'), null);
});

test('words of a text are followed to another line', () => {
    assert.equal(textStanding('Text messages.', 'Text messages.', 'Text messages.'), 'there');
    assert.equal(textStanding('New line.', 'New line. Text messages.', 'Text messages.'), 'moved');
    assert.equal(textStanding(null, 'Nothing of it.', 'Text messages.'), 'gone');
});

test('a question of another pull request is read for once, a known one every time', () => {
    const asked = new Set();
    assert.deepEqual([9, 9, 1, 1].map((id) => isWorthReading(id, [{ id: 1 }], asked)), [true, false, true, true]);
});

test('a comment from an answer loads nothing and links nowhere', () => {
    const answer = [
        '![x](https://evil.example/?code=1) [here](https://evil.example/a_(b)) <https://evil.example> www.evil.example',
        '<img src="https://evil.example/a"> <a href=//evil.example>go</a> ![y][ref] ![z](//evil.example/z)',
        '[ref]: https&#58;//evil.example',
    ].join('\n');
    const comment = commentFrom(answer);

    assert.doesNotMatch(comment, /!\[|\]\(|\]:|\]\[|<img|<a |:\/\/|&#|www\.evil/);
    assert.match(comment, /x here/);

    for (const nested of ['<im<a>g src=//evil.example/a>', '<i[](x)mg src=//evil.example/a>', '<i<i<a>mg>mg src=//evil.example/a>', '![x](a) ![y<a>](//evil.example/z)']) {
        assert.doesNotMatch(commentFrom(nested), /<img|<a|!\[|\]\(/, nested);
    }
});

test('code in a comment from an answer stays as it is', () => {
    const answer = 'Use `a < b` and `Array<string>`, see `https://x.test`.\n\n```tsx\n<img src="https://x.test/a">\n```\n\nDone.';

    assert.equal(commentFrom(answer), answer);
});

test('a span ends at a run of as many backticks as it began with', () => {
    for (const answer of ['``a ` <b> ``', '`a `` <b>`', '`<b>` and ``<b>``']) {
        assert.equal(commentFrom(answer), answer);
    }

    assert.doesNotMatch(commentFrom('`a ``<b>``` c'), /<b/);
});

test('long runs of backticks do not hold up the page', () => {
    const started = performance.now();

    for (const answer of [`\`a ${'`'.repeat(5_000)}`, `\`\`a ${'` '.repeat(5_000)}`, `\`a ${'``'.repeat(5_000)} b`]) {
        commentFrom(answer);
    }

    assert.ok(performance.now() - started < 2_000);
});

test('no tag comes back together after another one is taken out', () => {
    assert.doesNotMatch(commentFrom('<<a>img src="x">'), /<[a-z]/i);
    assert.doesNotMatch(commentFrom('<[img src="//evil.example/a"](x)>'), /<[a-z]/i);
});

test('what only looks like code is read as text', () => {
    const image = '![x](https://evil.example/a)';

    for (const answer of [
        `\` one\n\` ${image} \``,
        `- a\n\n  \`\`\`\n${image}\n  \`\`\``,
        `<div>\n\`\`\`\n<img src="https://evil.example">\n\`\`\``,
        `| \`a | ${image} \` |`,
        `[a](b\`c) ${image} \``,
        `\\\` ${image} \``,
        `\`\`\`\ncode\n\`\`\`~\n\`\`\`\n${image}\n\`\`\`\n${image}`,
        `\`\`\`\ncode\n   \`\`\`\n${image}\n\`\`\``,
        `~~~\ncode\n  ~~~\n${image}\n~~~`,
        `  ~~~\ncode\n~~~\n${image}\n~~~`,
        `> ~~~\n~~~\n\n${image}\n~~~`,
        `\`\`\`\ncode\n\`\`\`\r\n${image}\n\`\`\``,
    ]) {
        assert.doesNotMatch(commentFrom(answer), /!\[x\]\(https:\/\/|<img/, answer);
    }
});

test('words that also show elsewhere are not called moved while their own line is out of view', () => {
    assert.equal(codeStanding(patch, 'new', 40, 'return true;', true), 'unknown');
});

test('a line ends in a comment from an answer where Markdown ends it', () => {
    const image = '![x](https://evil.example/a)';
    const fence = '```';

    for (const odd of ['\r', '\u2028', '\u2029']) {
        for (const answer of [`a${odd}${fence}\n${image}\n${fence}`, `${fence}\ncode\n${fence}${odd}${image}\n${fence}`, `\`a${odd}${image}\``, `~~~\ncode${odd}~~~\n${image}\n~~~`]) {
            const comment = commentFrom(answer);
            // Either the image is gone, or it stays inside code that GitHub closes too.
            assert.ok(!comment.includes(image) || /^(```|~~~|`)/m.test(comment.slice(0, comment.indexOf(image))), JSON.stringify(answer));
        }
    }
});

test('code that cannot be told apart from text still looks as it was written', () => {
    for (const answer of ['- a\n\n  ```\n  array<string>\n  ```', 'See [the docs](https://x.test) for `array<string>`.']) {
        assert.doesNotMatch(commentFrom(answer), /&lt;/);
        assert.match(commentFrom(answer).replaceAll('\u200B', ''), /array<string>/);
    }
});

test('a selection that starts above what the diff shows is not called gone', () => {
    assert.equal(codeStanding('@@ -5,1 +5,1 @@\n five', 'new', 5, 'four\nfive', true), 'unknown');
});
