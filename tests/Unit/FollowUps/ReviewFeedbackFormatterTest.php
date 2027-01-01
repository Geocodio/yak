<?php

use App\Services\ReviewFeedbackFormatter;

function followupsComment(string $body, ?int $id = null, ?string $file = null, ?int $line = null, ?string $hunk = null): array
{
    return ['id' => $id, 'body' => $body, 'author' => 'alice', 'file' => $file, 'line' => $line, 'diff_hunk' => $hunk];
}

it('renders feedback as instructions', function (string $state, string $summary, array $comments, string $reviewer, string $expected) {
    expect((new ReviewFeedbackFormatter)->format($state, $summary, $comments, $reviewer))->toBe($expected);
})->with([
    'a batch without review state or reviewer' => [
        '', '', [followupsComment('handle empty state'), followupsComment('rename it', null, 'app/Report.php', 42, '@@ -1 +1 @@')], '',
        "The following feedback was left on the pull request:\n\n- handle empty state\n- app/Report.php:42 — rename it\n\n  ```diff\n  @@ -1 +1 @@\n  ```",
    ],
    'a review with a quoted summary and inline comments' => [
        'changes_requested', "Retry is wrong.\nPlease fix.", [followupsComment('off by one', null, 'app/Foo.php', 7)], 'alice',
        "@alice submitted a review (changes requested):\n\n> Retry is wrong.\n> Please fix.\n\nInline comments:\n\n- app/Foo.php:7 — off by one",
    ],
    'a summary only' => ['commented', 'Looks fine.', [], 'bob', "@bob submitted a review (commented):\n\n> Looks fine."],
    'inline comments only, without a line' => ['approved', '', [followupsComment('nit', null, 'a.php')], 'bob', "@bob submitted a review (approved):\n\nInline comments:\n\n- a.php — nit"],
    'a tag only on a comment that has a GitHub id' => [
        'commented', '', [followupsComment('why a queue?', 12345, 'app/Foo.php', 7), followupsComment('general')], 'alice',
        "@alice submitted a review (commented):\n\nInline comments:\n\n- [c:12345] app/Foo.php:7 — why a queue?\n- general",
    ],
]);
