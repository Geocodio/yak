<?php

use App\Services\PullRequestDescription\LegacyBody;

function legacyFixture(): string
{
    return (string) file_get_contents(__DIR__ . '/../Fixtures/pr-bodies/legacy-body.md');
}

it('finds no text a person added in a body Yak wrote alone', function () {
    $legacy = LegacyBody::parse(legacyFixture());

    expect($legacy->extras)->toBe('')
        ->and($legacy->isNewShape)->toBeFalse()
        ->and($legacy->description)->toStartWith("I've added an empty commit")
        ->and($legacy->description)->toContain('## Summary')
        ->and($legacy->description)->toContain('## Changes');
});

it('keeps a line a person typed under the metadata', function () {
    $body = str_replace("**Attempts:** 4\n", "**Attempts:** 4\nReviewer note: please check billing.\n", legacyFixture());

    expect(LegacyBody::parse($body)->extras)->toBe('Reviewer note: please check billing.');
});

it('keeps text in its original order and collapses runs of blank lines', function () {
    $body = legacyFixture() . "\nFirst paragraph.\n\n\n\n- item one\n- item two\n\nLast line.\n";

    expect(LegacyBody::parse($body)->extras)->toBe("First paragraph.\n\n- item one\n- item two\n\nLast line.");
});

it('never keeps text inside a marked block, even an edited one', function () {
    $body = str_replace('<!-- /yak:siblings -->', "A person typed here.\n<!-- /yak:siblings -->", legacyFixture());

    expect(LegacyBody::parse($body)->extras)->toBe('');
});

it('treats the old unmarked walkthrough section and the co-owner line as Yak output', function () {
    $body = "### Video walkthrough\n\n[![preview](https://yak.example.com/a.png)](https://yak.example.com/w)\n\n**Source:** slack\n**Started by:** Alex Example\n**Sentry issue:** [X](https://sentry.example.com/1)\n**Flaky tests:** a\n**Failing CI job:** b\n**Co-owner:** Sam\n\nCI passed before a co-owner approved this change.\n\n---\n\n<!-- yak:description -->\nText\n<!-- /yak:description -->\n\nKeep me.";

    expect(LegacyBody::parse($body)->extras)->toBe('Keep me.');
});

it('keeps a line a person typed directly under the old unmarked walkthrough section', function () {
    $body = "### Video walkthrough\n\n[![preview](https://yak.example.com/a.png)](https://yak.example.com/w)\nPlease also check the mobile layout.\n\n**Source:** slack";

    expect(LegacyBody::parse($body)->extras)->toBe('Please also check the mobile layout.');
});

it('has no description when the body has no description block', function () {
    expect(LegacyBody::parse("**Source:** slack\n\nHello")->description)->toBeNull();
});

it('recognises the header-less body of an extra thread repository by its closing marker', function () {
    $body = "<!-- yak:description -->\nx\n<!-- /yak:description -->\n\n<!-- yak:closing -->\nMention @yak in a comment to ask for a change.\n<!-- /yak:closing -->";

    expect(LegacyBody::parse($body)->isNewShape)->toBeTrue();
});

it('recognises a body of the new shape by its header marker', function () {
    $body = "<!-- yak:header -->\nStarted.\n<!-- /yak:header -->\n\n<!-- yak:description -->\nx\n<!-- /yak:description -->";

    expect(LegacyBody::parse($body)->isNewShape)->toBeTrue();
});

it('keeps non-ASCII text byte for byte in the description and the extras', function (string $text) {
    $legacy = LegacyBody::parse("<!-- yak:description -->\n{$text}\n<!-- /yak:description -->\n\n{$text}");

    expect($legacy->description)->toBe($text)
        ->and($legacy->extras)->toBe($text);
})->with([
    'emoji and Danish' => ['Tests pass ✅ and Århus works.'],
    'CJK' => ['测试通过，入力と東京の設定も動きます。'],
]);
