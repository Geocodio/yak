<?php

use App\Http\Resources\ThreadRecapData;

it("picks Claude's closing line", function (?string $result, ?string $expected) {
    expect(ThreadRecapData::closingLine($result))->toBe($expected);
})->with([
    'plain two paragraphs' => ["I looked at the table.\n\nThe Won column is now Closed.", 'The Won column is now Closed.'],
    'ending in a bullet list' => ["Changes:\n\n- renamed the column\n- updated the seeder", 'updated the seeder'],
    'ending in a numbered list' => ["Steps:\n1. first\n2. second", 'second'],
    'ending in a fenced block' => ["I added the helper:\n\n```php\nreturn 1;\n```", 'I added the helper:'],
    'bold and backticks' => ['**Done.** I renamed `it`.', 'Done. I renamed it.'],
    'heading and quote markers' => ["## Summary\n> All green", 'All green'],
    'trailing speaker line' => ["The report is ready.\n[Yak: request from Priya Nair]", 'The report is ready.'],
    'secret' => ['Use the key sk-ant-abcdefgh12345678 now.', 'Use the key [redacted] now.'],
    'long line' => [str_repeat('a', 400), str_repeat('a', 160) . '…'],
    'null' => [null, null],
    'empty' => ['', null],
    'pasted body ending in a signature' => ["All done, the PR is open.\n\n## Summary\n\n- fix\n\n🤖 Generated with [Claude Code](https://claude.com/claude-code)", 'fix'],
    'trailers and a bare url' => ["The column is Closed.\n\nCo-Authored-By: Claude <noreply@anthropic.com>\nClaude-Session: https://claude.ai/code/session_1\nhttps://claude.ai/code/session_1", 'The column is Closed.'],
    'emoji only line' => ["Shipped it.\n🎉", 'Shipped it.'],
    'code inside a fence is skipped' => ["Ran it.\n\n```\nCreated file\nok\n```\n", 'Ran it.'],
    'unterminated fence' => ["Ran it.\n```\nfoo", 'Ran it.'],
    'markdown link and leading emoji' => ['✅ See [the PR](https://example.com/pr/1) now', 'See the PR now'],
    'a real sentence that starts with Generated with' => ['Generated with the new seeder, the table now has 40 rows.', 'Generated with the new seeder, the table now has 40 rows.'],
    'a plain signature without a link' => ["All done.\n\nGenerated with Claude Code", 'All done.'],
    'tilde fence is skipped' => ["Ran it.\n\n~~~\nCreated file\nok\n~~~\n", 'Ran it.'],
    'the outcome of a job that found nothing to do' => ["Already fixed on main.\n\nYak-Outcome: nothing_to_do", 'Already fixed on main.'],
    'the outcome of a CI failure' => ["Already fixed on main.\n\nCI-FAILURE-OUTCOME: already_fixed", 'Already fixed on main.'],
    'the visual capture line' => ["The page is ready.\n\nVisual capture: done (real flow)", 'The page is ready.'],
    'only a code block' => ["```\ncode\n```", null],
]);
