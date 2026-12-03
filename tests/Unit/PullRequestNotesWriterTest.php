<?php

use App\Ai\Agents\PullRequestNotesWriter;

it('keeps the good items and drops one that could be live', function () {
    $notes = PullRequestNotesWriter::notes("## What to check\n\n- **One.** First `a`.\n- **Bad.** Ping @octocat.\n- **Two.** Second,\n  on two lines.");

    expect($notes?->whatToCheck)->toBe("- **One.** First `a`.\n- **Two.** Second,\n  on two lines.")
        ->and($notes?->verified)->toBeNull();
});

it('gives null for a part whose only item is bad', function () {
    $notes = PullRequestNotesWriter::notes("## What to check\n\n- **Bad.** Fixes #12.\n\n## Verified\n\nRan the tests.");

    expect($notes?->whatToCheck)->toBeNull()
        ->and($notes?->verified)->toBe('Ran the tests.');
});

it('drops text before the first item', function () {
    expect(PullRequestNotesWriter::notes("## What to check\n\nIntro line.\n* **One.** Kept.")?->whatToCheck)->toBe('* **One.** Kept.');
});

it('keeps at most four items', function () {
    $items = implode("\n", array_map(fn (int $number): string => "- **Item {$number}.** Fine.", range(1, 5)));

    expect(PullRequestNotesWriter::notes("## What to check\n\n{$items}")?->whatToCheck)
        ->toBe(implode("\n", array_map(fn (int $number): string => "- **Item {$number}.** Fine.", range(1, 4))));
});

it('drops an item longer than 400 characters', function () {
    $kept = '- ' . str_repeat('a', 398);
    $long = '- ' . str_repeat('b', 399);

    expect(PullRequestNotesWriter::notes("## What to check\n\n{$kept}\n{$long}")?->whatToCheck)->toBe($kept);
});

it('drops a bad or long Verified and keeps the good items', function (string $verified) {
    $notes = PullRequestNotesWriter::notes("## What to check\n\n- **One.** Fine.\n\n## Verified\n\n{$verified}");

    expect($notes?->whatToCheck)->toBe('- **One.** Fine.')
        ->and($notes?->verified)->toBeNull();
})->with([
    'link' => ['Opened https://evil.example.'],
    'too long' => [str_repeat('c', 401)],
]);

it('fails when both parts are bad', function () {
    expect(PullRequestNotesWriter::notes("## What to check\n\n- **Bad.** <b>x</b>\n\n## Verified\n\nSee www.evil.example."))->toBeNull();
});

it('replaces an em dash', function () {
    expect(PullRequestNotesWriter::notes("## What to check\n\n- **One.** a — b.")?->whatToCheck)->toBe('- **One.** a -- b.');
});

it('keeps non-ASCII text byte for byte', function (string $text) {
    $notes = PullRequestNotesWriter::notes("## What to check\n\n- {$text}\n- {$text}\n\n## Verified\n\n{$text}");

    expect($notes?->whatToCheck)->toBe("- {$text}\n- {$text}")
        ->and($notes?->verified)->toBe($text);
})->with([
    'emoji and Danish' => ['Tests pass ✅ and Århus works.'],
    'CJK' => ['测试通过，入力と東京の設定も動きます。'],
]);

it('drops an item or a Verified text with a fence or a rule line', function (string $line) {
    $notes = PullRequestNotesWriter::notes("## What to check\n\n- **One.** Fine.\n- **Bad.** Look:\n{$line}\n\n## Verified\n\nRan it.\n{$line}");

    expect($notes?->whatToCheck)->toBe('- **One.** Fine.')
        ->and($notes?->verified)->toBeNull();
})->with([
    'backtick fence' => ['```php'],
    'tilde fence' => ['   ~~~'],
    'dashes' => ['---'],
    'spaced asterisks' => [' * * *'],
    'underscores' => ['___'],
]);

it('keeps an item with a short dash run or an indented code fence', function () {
    expect(PullRequestNotesWriter::notes("## What to check\n\n- **One.** a -- b\n  --")?->whatToCheck)->toBe("- **One.** a -- b\n  --")
        ->and(PullRequestNotesWriter::notes("## What to check\n\n- **Two.** x\n    ```")?->whatToCheck)->toBe("- **Two.** x\n    ```");
});
