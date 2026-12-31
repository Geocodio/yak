<?php

use App\DataTransferObjects\AgentSummaryParts;
use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Enums\ConcernCheckFailure;
use App\Services\PullRequestDescription\DescriptionSections;

function riskReport(string $status, int $concernCount = 6, array $touched = [], ?ConcernCheckFailure $failure = null): PullRequestRiskReport
{
    return match ($status) {
        'touched', 'clear', 'unsure' => PullRequestRiskReport::judged($status, 'high', 3, $concernCount, $touched),
        default => PullRequestRiskReport::withoutReport($status, 3, $failure),
    };
}

function wrapped(string $name, string $content): string
{
    return "<!-- yak:{$name} -->\n{$content}\n<!-- /yak:{$name} -->";
}

it('writes the summary as the description block', function (): void {
    expect(DescriptionSections::summary(AgentSummaryParts::fromMarkdown('Adds export.')))->toBe(wrapped('description', 'Adds export.'));
});

it('lays the poster and every screenshot out in rows of two', function (): void {
    $screenshots = [
        ['caption' => 'Export "page" <new>', 'url' => 'https://a.png'],
        ['caption' => null, 'url' => 'https://b.png'],
        ['caption' => 'Third', 'url' => 'https://c.png'],
    ];
    $poster = '<a href="https://player"><img src="https://p.png" alt="Walkthrough, 1:28" width="480" align="top"></a>';
    $block = DescriptionSections::screenshots($screenshots, $poster);

    expect($block)->toBe(wrapped('screenshots', $poster . '&emsp;<img src="https://a.png" alt="Export &quot;page&quot; &lt;new&gt;" title="Export &quot;page&quot; &lt;new&gt;" width="480" align="top">'
        . "\n\n" . '<img src="https://b.png" alt="Screenshot" width="480" align="top">&emsp;<img src="https://c.png" alt="Third" title="Third" width="480" align="top">'))
        ->not->toContain('<details>')
        ->and(DescriptionSections::screenshots($screenshots))->toContain("align=\"top\">\n\n<img src=\"https://c.png\"")
        ->and(DescriptionSections::screenshots([]))->toBe(wrapped('screenshots', ''));
});

it('flattens, caps and drops captions so a row stays one paragraph', function (): void {
    $tile = fn (?string $caption): string => DescriptionSections::screenshots([['caption' => $caption, 'url' => 'https://a.png']]);
    $long = str_repeat('é', 250);

    expect($tile("Orders page\n\nwith the Export button"))->toContain('alt="Orders page with the Export button" title="Orders page with the Export button"')
        ->not->toContain("\n\nwith")
        ->and($tile("a\tb\r\n c\n"))->toContain('alt="a b c" title="a b c"')
        ->and($tile($long))->toContain('alt="' . str_repeat('é', 200) . '…" title=')
        ->and($tile(''))->toContain('alt="Screenshot" width')->not->toContain('title=')
        ->and($tile(" \n\t "))->toContain('alt="Screenshot" width')->not->toContain('title=')
        ->and($tile(null))->toContain('alt="Screenshot" width')->not->toContain('title=');
});

it('keeps the old screenshots block for a body written before the media rows', function (): void {
    $screenshots = [
        ['caption' => 'Export page', 'url' => 'https://a.png'],
        ['caption' => null, 'url' => 'https://b.png'],
    ];

    expect(DescriptionSections::legacyScreenshots($screenshots))->toBe(wrapped('screenshots', "![Export page](https://a.png)\n\n_Export page_\n\n<details><summary>1 more screenshot</summary>\n\n![screenshot](https://b.png)\n\n</details>"))
        ->and(DescriptionSections::legacyScreenshots([]))->toBe('');
});

it('writes the risk sentence for every state', function (): void {
    $url = 'https://yak.test/repos/acme/app/approvals';
    $touched = [
        ['name' => 'Billing', 'approval' => 'always_human', 'evidence' => 'Changes how overage credits are charged.'],
        ['name' => 'Public API responses', 'approval' => 'when_tested', 'evidence' => 'Adds a field to the response.'],
    ];

    expect(DescriptionSections::risk(riskReport('touched', 6, $touched), $url))
        ->toBe(wrapped('risk', "### Where the risk is\n\nThis change touches 2 of this repository's 6 [concerns]({$url}):\n\n"
            . "- **Billing**, always needs a human. Changes how overage credits are charged.\n"
            . '- **Public API responses**, needs a test change. Adds a field to the response.'))
        ->and(DescriptionSections::risk(riskReport('clear'), $url))->toContain("This change touches none of this repository's 6 [concerns]({$url}).")
        ->and(DescriptionSections::risk(riskReport('clear', 0), $url))->toContain("This change touches none of this repository's [concerns]({$url}).")
        ->and(DescriptionSections::risk(riskReport('unsure'), $url))
        ->toContain("Yak could not tell whether this change touches one of this repository's [concerns]({$url}), so a human should look before merging.")
        ->and(DescriptionSections::risk(riskReport('failed', failure: ConcernCheckFailure::TooLarge), $url))
        ->toContain("Yak could not check this change against the repository's [concerns]({$url}) (the diff is too large to classify).")
        ->and(DescriptionSections::risk(riskReport('too-large'), $url))
        ->toContain("Yak could not check this change against the repository's [concerns]({$url}) (this PR changes more than 200 files).")
        ->and(DescriptionSections::risk(riskReport('no-concerns'), $url))
        ->toContain("This repository has no concerns file yet, so Yak did not check this change for risk. [Draft one in Yak]({$url}).");
});

it('prints a fixed reason for each failure code', function (ConcernCheckFailure $failure, string $reason): void {
    expect(DescriptionSections::risk(riskReport('failed', failure: $failure), 'https://u'))->toContain("({$reason}).");
})->with([
    [ConcernCheckFailure::TooLarge, 'the diff is too large to classify'],
    [ConcernCheckFailure::PatchMissing, "a file's diff is not available"],
    [ConcernCheckFailure::NoFiles, 'no changed file has a diff to classify'],
    [ConcernCheckFailure::UnexpectedAnswer, 'the classifier did not give a usable answer'],
    [ConcernCheckFailure::ClassifierError, 'the classifier did not give a usable answer'],
]);

it('escapes concern names and evidence', function (): void {
    $block = DescriptionSections::risk(riskReport('touched', 2, [['name' => 'A [b](x)', 'approval' => 'always_human', 'evidence' => '<!-- /yak:risk -->']]), 'https://u');

    expect($block)->toContain('**A \\[b\\]\\(x\\)**')
        ->and(substr_count($block, '<!-- /yak:risk -->'))->toBe(1);
});

it('adds the co-owner approval after the risk sentence', function (): void {
    expect(DescriptionSections::risk(riskReport('clear'), 'https://u', 'Jane Doe'))
        ->toEndWith("Jane Doe approved the touched concerns before this PR opened.\n<!-- /yak:risk -->")
        ->and(DescriptionSections::coOwnerApproval('Jane Doe'))
        ->toBe(wrapped('risk', "### Where the risk is\n\nJane Doe approved the touched concerns before this PR opened."));
});

it('puts the files map above the sentence, without the heading', function (): void {
    $report = PullRequestChangeReport::fromFiles([['filename' => 'A.php', 'additions' => 4, 'deletions' => 1]]);
    $block = DescriptionSections::risk(riskReport('clear'), 'https://u', null, ['light' => 'https://fl.png', 'dark' => null], $report);

    expect($block)->toContain('<img src="https://fl.png" alt="1 file changed, 4 lines added and 1 removed" width="480" align="top">' . "\n\n" . 'This change touches none')
        ->not->toContain('### Where the risk is');
});

it('writes the merge danger, the checks and the evidence under their own headings', function (): void {
    $parts = AgentSummaryParts::fromMarkdown("## Summary\n\nDone.\n\n## Merge danger\n\n**Door:** two-way.\n\n## What to check\n\n- the migration\n- the cache key\n\n## Verified\n\n- **After:** the export test passes.");

    expect(DescriptionSections::notes($parts))->toBe(wrapped('notes', "### Merge danger\n\n**Door:** two-way.\n\n### What to check\n\n- the migration\n- the cache key\n\n### Verified\n\n- **After:** the export test passes."))
        ->and(DescriptionSections::notes(AgentSummaryParts::fromMarkdown("## Verified\n\nRan it.")))->toBe(wrapped('notes', "### Verified\n\nRan it."))
        ->and(DescriptionSections::notes(AgentSummaryParts::fromMarkdown('Only a summary.')))->toBe('');
});

it('collapses the change list and holds nothing else', function (): void {
    $parts = AgentSummaryParts::fromMarkdown("## Changes\n\n- `A.php`: adds export");
    $detail = "<details><summary>Changes in detail</summary>\n\n- `A.php`: adds export\n\n</details>";

    expect(DescriptionSections::changes($parts))->toBe(wrapped('changes', $detail))
        ->and(DescriptionSections::changes(AgentSummaryParts::fromMarkdown('Summary only.')))->toBe('')
        ->and(DescriptionSections::changes(AgentSummaryParts::fromMarkdown('Summary only.'), $detail))->toBe(wrapped('changes', $detail));
});

it('renders a tile with and without a dark variant', function (): void {
    expect(DescriptionSections::picture(['light' => 'https://l.png', 'dark' => null], 'Alt "text"'))->toBe('<img src="https://l.png" alt="Alt &quot;text&quot;" width="480" align="top">')
        ->and(DescriptionSections::picture(['light' => 'https://l.png', 'dark' => 'https://d.png'], 'Alt', 'https://t'))
        ->toBe('<a href="https://t"><picture><source media="(prefers-color-scheme: dark)" srcset="https://d.png"><img src="https://l.png" alt="Alt" width="480" align="top"></picture></a>')
        ->and(DescriptionSections::rows(['a', 'b', 'c']))->toBe("a&emsp;b\n\nc");
});

it('reads the detail element of a changes block in the new shape', function () {
    $detail = "<details><summary>Changes in detail</summary>\n\nA\n\n</details>";

    expect(DescriptionSections::changesDetail("<!-- yak:changes -->\n{$detail}\n<!-- /yak:changes -->"))->toBe($detail)
        ->and(DescriptionSections::changesDetail("<!-- yak:changes -->\n\n<!-- /yak:changes -->"))->toBeNull();
});

it('reads the detail element of a changes block with a nested details element and a closing tag in a code span', function () {
    $detail = "<details><summary>Changes in detail</summary>\n\n- `</details>` closes it\n- <details><summary>More</summary>inner</details>\n- last\n\n</details>";
    $body = "<!-- yak:changes -->\n### What changed\n\n<img src=\"https://x/map.png\" alt=\"map\">\n\n{$detail}\n<!-- /yak:changes -->";

    expect(DescriptionSections::changesDetail($body))->toBe($detail);
});

it('keeps text a person left in the changes block and ignores the heading and the map', function () {
    $body = "<!-- yak:changes -->\n### What changed\n\n<picture><source srcset=\"d\"><img src=\"l\" alt=\"m\"></picture>\n\nMy own note\n<!-- /yak:changes -->";

    expect(DescriptionSections::changesDetail($body))->toBe('My own note')
        ->and(DescriptionSections::changesDetail("<!-- yak:changes -->\n### What changed\n<!-- /yak:changes -->"))->toBeNull()
        ->and(DescriptionSections::changesDetail('no block'))->toBeNull();
});

it('keeps a file name and a caption from closing their block', function (): void {
    $risk = DescriptionSections::risk(riskReport('touched', 1, [['name' => 'app/<!-- /yak:risk -->Evil', 'approval' => 'always_human', 'evidence' => 'x']]), 'https://u');
    $screenshots = DescriptionSections::screenshots([['caption' => 'Done <!-- /yak:screenshots --> [x](https://evil.test)', 'url' => 'https://a.png']]);

    expect(substr_count($risk, '<!-- /yak:risk -->'))->toBe(1)
        ->and($risk)->toEndWith('<!-- /yak:risk -->')
        ->and(substr_count($screenshots, '<!-- /yak:screenshots -->'))->toBe(1)
        ->and($screenshots)->toEndWith('<!-- /yak:screenshots -->')
        ->and($screenshots)->not->toContain('<!-- /yak:screenshots --> [x]');
});
