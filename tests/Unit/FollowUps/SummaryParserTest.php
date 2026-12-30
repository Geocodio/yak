<?php

use App\Services\FollowUpSummaryParser;

const FOLLOWUPS_CHANGES = "## What changed in this run\n\n";
const FOLLOWUPS_UNCHANGED = "\n\n## PR description\n\nUnchanged.";

it('splits a summary into changes, description and tagged replies', function (string $output, string $changes, ?string $description, array $replies = []) {
    $parsed = (new FollowUpSummaryParser)->parse($output);

    expect([$parsed->changes, $parsed->description, $parsed->replies])->toBe([$changes, $description, $replies]);
})->with([
    'both sections with a rewritten description' => [
        FOLLOWUPS_CHANGES . "- Backoff\n- Added a test\n\n## PR description\n\n## Summary\n\nAdds export.\n\n## Changes\n\n- capped",
        "- Backoff\n- Added a test",
        "## Summary\n\nAdds export.\n\n## Changes\n\n- capped",
    ],
    'Unchanged with a period' => [FOLLOWUPS_CHANGES . '- x' . FOLLOWUPS_UNCHANGED, '- x', null],
    'unchanged in lower case' => [FOLLOWUPS_CHANGES . "- x\n\n## PR description\n\nunchanged", '- x', null],
    'UNCHANGED in upper case' => [FOLLOWUPS_CHANGES . "- x\n\n## PR description\n\nUNCHANGED", '- x', null],
    'Unchanged with a trailing sentence' => [FOLLOWUPS_CHANGES . "- x\n\n## PR description\n\nUnchanged. It still covers this.", '- x', null],
    'an empty description' => [FOLLOWUPS_CHANGES . "- x\n\n## PR description\n\n   \n", '- x', null],
    'CRLF line endings' => [
        "## What changed in this run\r\n\r\n- x\r\n\r\n## PR description\r\n\r\n## Summary\r\n\r\nNew.\r\n",
        '- x',
        "## Summary\r\n\r\nNew.",
    ],
    'echoed markers in both sections' => [
        FOLLOWUPS_CHANGES . "- x <!-- /yak:description -->\n\n## PR description\n\n## Summary\n\nBody <!-- yak:description --> text.",
        '- x',
        "## Summary\n\nBody  text.",
    ],
    'an echoed marker without headings' => ["Addressed it.\n<!-- /yak:description -->", 'Addressed it.', null],
    'no headings at all' => ["Addressed.\n\nRenamed.", "Addressed.\n\nRenamed.", null],
    'headings in other casing with trailing spaces' => ["## what changed in this run  \n\n- y\n\n## pr Description\n\nNew text", '- y', 'New text'],
    'tagged replies, one over two lines' => [
        FOLLOWUPS_CHANGES . "- Backoff\n\n## Replies\n\n- [c:101] Done in a1b2c3d.\n- [c:102] It takes minutes.\n  See `UploadJob`." . FOLLOWUPS_UNCHANGED,
        '- Backoff',
        null,
        [101 => 'Done in a1b2c3d.', 102 => "It takes minutes.\nSee `UploadJob`."],
    ],
    'untagged text in the replies section' => [
        FOLLOWUPS_CHANGES . "- x\n\n## Replies\n\nGeneral note.\n\n- [c:5] Fixed." . FOLLOWUPS_UNCHANGED,
        "- x\n\nGeneral note.",
        null,
        [5 => 'Fixed.'],
    ],
    'replies without a description heading' => [FOLLOWUPS_CHANGES . "- x\n\n## Replies\n\n- [c:9] Answered.", '- x', null, [9 => 'Answered.']],
    'the same comment answered twice' => [FOLLOWUPS_CHANGES . "- x\n\n## Replies\n\n- [c:9] First.\n- [c:9] Second." . FOLLOWUPS_UNCHANGED, '- x', null, [9 => 'Second.']],
    'a level three Replies heading' => [FOLLOWUPS_CHANGES . "- x\n\n### Replies\n\n- [c:5] Fixed." . FOLLOWUPS_UNCHANGED, '- x', null, [5 => 'Fixed.']],
    'a bold Replies label' => [FOLLOWUPS_CHANGES . "- x\n\n**Replies**\n\n- [c:5] Fixed." . FOLLOWUPS_UNCHANGED, '- x', null, [5 => 'Fixed.']],
    'a tagged entry with no Replies heading' => [FOLLOWUPS_CHANGES . '- [c:9] Answered.' . FOLLOWUPS_UNCHANGED, '', null, [9 => 'Answered.']],
    'Replies placed before What changed' => [
        "## Replies\n\n- [c:5] Fixed.\n\n## What changed in this run\n\n- x\n\n## PR description\n\nSomething",
        '- x',
        'Something',
        [5 => 'Fixed.'],
    ],
    'a zero id and an empty body' => [FOLLOWUPS_CHANGES . "- x\n\n## Replies\n\n- [c:0] junk\n- [c:7]" . FOLLOWUPS_UNCHANGED, '- x', null],
    'a colon after the tag' => [FOLLOWUPS_CHANGES . "- x\n\n## Replies\n\n- [c:5]: Fixed." . FOLLOWUPS_UNCHANGED, '- x', null, [5 => 'Fixed.']],
    'a tag without a numeric id' => [FOLLOWUPS_CHANGES . '- [c:feedback] It adds minutes.' . FOLLOWUPS_UNCHANGED, '- It adds minutes.', null],
]);

it('drops a Replies heading with no tagged entries and keeps its prose', function () {
    $parsed = (new FollowUpSummaryParser)->parse(FOLLOWUPS_CHANGES . "- z\n\n## Replies\n\nBecause the upload is slow." . FOLLOWUPS_UNCHANGED);

    expect($parsed->changes)->toContain('Because the upload is slow.')
        ->not->toContain('## Replies')
        ->and($parsed->description)->toBeNull();
});

it('splits a change list into its top level items and the text around them', function () {
    expect(FollowUpSummaryParser::listItems("Two things.\n\n- First line\n  wraps on\n- Second\n\n  - nested\n\nClosing."))->toBe([
        'items' => ["First line\nwraps on", "Second\n\n- nested"],
        'rest' => "Two things.\n\nClosing.",
    ]);
});

it('recognises a follow-up summary by its heading', function () {
    expect(FollowUpSummaryParser::isSummary(FOLLOWUPS_CHANGES . '- x'))->toBeTrue()
        ->and(FollowUpSummaryParser::isSummary('What changed in this run'))->toBeFalse();
});
