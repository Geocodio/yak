<?php

use App\Channels\GitHub\FollowUpCommentParser;
use App\YakPromptBuilder;

it('reads instructions after a configured prefix at the start of a comment', function (string $body, ?string $expected) {
    config()->set('yak.followup.github_prefixes', '/yak,@yak-bot[bot],yak:');

    expect(app(FollowUpCommentParser::class)->parse($body))->toBe($expected);
})->with([
    'slash' => ['/yak handle the empty state', 'handle the empty state'],
    'mention' => ['@yak-bot[bot] rename this', 'rename this'],
    'colon' => ['yak: add a test', 'add a test'],
    'upper case' => ['/YAK fix it', 'fix it'],
    'mixed case' => ['Yak: do it', 'do it'],
    'several lines' => ["/yak do A\nand also B", "do A\nand also B"],
    'leading blank lines' => ["\n\n/yak after blanks", 'after blanks'],
    'no prefix' => ['looks good to me', null],
    'prefix in the middle' => ['the /yak tool is great', null],
    'empty' => ['', null],
    'spaces only' => ['   ', null],
    'bare slash' => ['/yak', null],
    'slash with spaces' => ['/yak    ', null],
    'bare colon' => ['yak:', null],
]);

it('ships default prefixes and a batch window', function () {
    expect(app(FollowUpCommentParser::class)->parse('/yak go'))->toBe('go')
        ->and((int) config('yak.followup.github_batch_window_seconds'))->toBeGreaterThan(0);
});

it('frames a follow-up prompt around the open pull request', function () {
    expect(YakPromptBuilder::followUpPrompt('Handle the empty state'))->toContain(
        'Handle the empty state',
        'already open',
        'same branch',
        'only what you changed in response to this feedback',
        'Do not restate the original PR description',
        '## What changed in this run',
        '## PR description',
        '`Unchanged.`',
        'Rewrite; do not append a changelog',
        'call `request_walkthrough` after you commit',
        'If nothing of that changed, call nothing',
        'question or a disagreement',
        'do not change code for them',
        '## Replies',
        '- [c:<id>]',
        'one entry for every tagged comment',
    );
});
