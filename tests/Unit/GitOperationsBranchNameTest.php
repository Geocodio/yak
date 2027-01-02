<?php

use App\GitOperations;

it('turns an external id into a branch name that git accepts', function (string $externalId, string $expected) {
    expect(GitOperations::branchName($externalId))->toBe("yak/{$expected}");
})->with([
    'issue id' => ['ISSUE-42', 'ISSUE-42'],
    'linear id' => ['ENG-123', 'ENG-123'],
    'number' => ['12345', '12345'],
    'slack thread id with a dot' => ['1234567890.123456', '1234567890.123456'],
    'another slack thread id' => ['1712345678.123456', '1712345678.123456'],
    'slash' => ['feature/abc', 'feature/abc'],
    'plain words' => ['fix-bug-42', 'fix-bug-42'],
    'spaces' => ['fix auth bug', 'fix-auth-bug'],
    'tilde' => ['test~1', 'test-1'],
    'caret' => ['HEAD^2', 'HEAD-2'],
    'colon' => ['scope:fix', 'scope-fix'],
    'question mark' => ['what?', 'what'],
    'asterisk' => ['glob*match', 'glob-match'],
    'square brackets' => ['array[0]', 'array-0'],
    'backslash' => ['path\\to\\file', 'path-to-file'],
    'at brace' => ['ref@{upstream}', 'ref-upstream'],
    'several specials' => ['fix: auth [bug] #123', 'fix-auth-bug-123'],
    'hash' => ['SENTRY-ABC#42', 'SENTRY-ABC-42'],
    'two dots' => ['a..b', 'a.b'],
    'two replaced characters' => ['a::b', 'a-b'],
    'two slashes' => ['a//b', 'a/b'],
    'leading hyphen' => ['-issue', 'issue'],
    'trailing hyphen' => ['issue-', 'issue'],
    'leading dot' => ['.hidden', 'hidden'],
    'trailing dot' => ['issue.', 'issue'],
    'leading and trailing slash' => ['/issue/', 'issue'],
    'lock suffix' => ['branch.lock', 'branch'],
    'two lock suffixes' => ['x.lock.lock', 'x'],
    'lock suffix before a hyphen' => ['x.lock-.lock', 'x'],
    'lock suffix of a folder' => ['a.lock/b', 'a/b'],
    'dot after a slash' => ['a/.b', 'a/b'],
    'part with only a dot' => ['a/./b', 'a/b'],
    'part that is zero' => ['a/0', 'a/0'],
    'control characters' => ["a\x01b\x7fc", 'a-b-c'],
    'empty' => ['', 'task'],
    'only specials' => ['***', 'task'],
]);
