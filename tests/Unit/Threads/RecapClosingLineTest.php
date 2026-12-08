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
    'only a code block' => ["```\ncode\n```", null],
]);
