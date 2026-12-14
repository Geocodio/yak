<?php

use App\DataTransferObjects\AgentSummaryParts;

it('splits the five headings', function () {
    $parts = AgentSummaryParts::fromMarkdown("I pushed an empty commit.\n\n## Summary\nDid X.\n\n```diff\n+ cache()\n```\n\n## Merge danger\n**Door:** two-way.\n\n**Blast radius:** small.\n\n## What to check\n- **A.** B\n\n## Verified\nRan 12 tests.\n\n## Changes\n### Api\n- **C.** D\n\nVisual capture: done (real flow)\n\n🤖 Generated with [Claude Code](https://claude.com/claude-code)");

    expect($parts->summary)->toBe("Did X.\n\n```diff\n+ cache()\n```")
        ->and($parts->mergeDanger)->toBe("**Door:** two-way.\n\n**Blast radius:** small.")
        ->and($parts->whatToCheck)->toBe('- **A.** B')
        ->and($parts->verified)->toBe('Ran 12 tests.')
        ->and($parts->changes)->toBe("### Api\n- **C.** D");
});

it('treats text without headings as the summary', function () {
    $parts = AgentSummaryParts::fromMarkdown('Answered the question in prose.');

    expect($parts->summary)->toBe('Answered the question in prose.')
        ->and($parts->whatToCheck)->toBeNull();
});

it('falls back when the summary is missing or empty', function (?string $input) {
    expect(AgentSummaryParts::fromMarkdown($input)->summary)->toBe('_No summary available._');
})->with([null, '', "## Changes\n- x"]);

it('matches headings case-insensitively and keeps unknown level-two headings in their section', function () {
    $parts = AgentSummaryParts::fromMarkdown("## SUMMARY\nDid X.\n\n## Notes\nExtra.\n\n## verified\nRan it.");

    expect($parts->summary)->toBe("Did X.\n\n## Notes\nExtra.")
        ->and($parts->verified)->toBe('Ran it.');
});

it('escapes Yak markers in every part, however they are hidden, and keeps ordinary comments', function (string $hidden) {
    $parts = AgentSummaryParts::fromMarkdown("## Summary\n\nOne {$hidden} two\n\n## What to check\n\n- {$hidden}a\n\n## Verified\n\nRan {$hidden}it <!-- plain -->\n\n## Changes\n\n- c {$hidden}");

    foreach ([$parts->summary, $parts->whatToCheck, $parts->verified, $parts->changes] as $part) {
        expect($part)->not->toMatch('/<!--\s*\/?\s*yak:/i');
    }

    expect($parts->verified)->toContain('<!-- plain -->');
})->with([
    'plain' => ['<!-- yak:notes -->'],
    'closing' => ['<!-- /yak:notes -->'],
    'one nesting' => ['<!-<!-- x -->- yak:notes -->'],
    'two nestings' => ['<!-<!-<!-- x -->- y -->- yak:notes -->'],
    'unclosed' => ['<!-- yak:header'],
]);

it('keeps non-ASCII text byte for byte', function (string $text) {
    $parts = AgentSummaryParts::fromMarkdown("## Summary\n{$text}\n\n## Verified\n{$text}");

    expect($parts->summary)->toBe($text)
        ->and($parts->verified)->toBe($text);
})->with([
    'emoji and Danish' => ['Tests pass ✅ and Århus works.'],
    'CJK' => ['测试通过，入力と東京の設定も動きます。'],
]);

it('adds a repeated heading to its part instead of starting it again', function () {
    $parts = AgentSummaryParts::fromMarkdown("## Summary\nFirst.\n\n## Changes\n- a\n\n## Summary\nSecond.");

    expect($parts->summary)->toBe("First.\n\nSecond.")
        ->and($parts->changes)->toBe('- a');
});
