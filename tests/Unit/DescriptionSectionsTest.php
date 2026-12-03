<?php

use App\DataTransferObjects\AgentSummaryParts;
use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Support\TaskPageUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function descriptionTask(array $attributes = [], ?User $author = null): YakTask
{
    $thread = Thread::factory()->create();

    return YakTask::factory()->create([
        'thread_id' => $thread->id,
        'author_user_id' => $author?->id,
        'author_name' => $author?->name,
        'source' => 'manual',
        'external_id' => 'MANUAL-1',
        'external_url' => null,
        ...$attributes,
    ]);
}

function riskReport(?string $level, int $fileCount, array $attentionFiles = [], string $status = 'profiled', ?array $levels = null): PullRequestRiskReport
{
    return $status === 'profiled'
        ? PullRequestRiskReport::profiled($level, $fileCount, $levels ?? ($level === null ? [] : [['level' => $level, 'files' => $fileCount, 'lines' => 1]]), $attentionFiles === [] ? [] : [['name' => 'Area', 'level' => 'high', 'additions' => 1, 'deletions' => 0, 'files' => $attentionFiles]])
        : PullRequestRiskReport::withoutReport($status, $fileCount);
}

function wrapped(string $name, string $content): string
{
    return "<!-- yak:{$name} -->\n{$content}\n<!-- /yak:{$name} -->";
}

it('writes the header for a person with a linked GitHub account', function (): void {
    $author = User::factory()->create(['github_login' => 'jane']);
    $task = descriptionTask(['external_id' => 'LINEAR-PROJ-123', 'external_url' => 'https://linear.app/acme/issue/PROJ-123'], $author);
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task))->toBe(wrapped('header', "**[Yak thread]({$url})** started by **@jane** from [PROJ-123](https://linear.app/acme/issue/PROJ-123)."));
});

it('writes a plain name without an at sign when the person has no GitHub account', function (): void {
    $author = User::factory()->create(['github_login' => null, 'name' => 'Jane Doe']);
    $task = descriptionTask(['source' => 'slack', 'external_id' => 'C1', 'external_url' => 'https://slack.test/m'], $author);
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task))->toBe(wrapped('header', "**[Yak thread]({$url})** started by **Jane Doe** from [a Slack message](https://slack.test/m)."));
});

it('escapes the name of a person without a GitHub account', function (): void {
    $author = User::factory()->create(['github_login' => null, 'name' => 'Ann *Bold* @team']);
    $task = descriptionTask([], $author);

    expect(DescriptionSections::header($task))->toContain('started by **Ann \*Bold\* @' . "\u{200B}" . 'team**');
});

it('ends the sentence after the starter when the trigger has no link', function (): void {
    $author = User::factory()->create(['github_login' => 'jane']);
    $task = descriptionTask(['external_id' => 'PROJ-1'], $author);
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task))->toBe(wrapped('header', "**[Yak thread]({$url})** started by **@jane**."));
});

it('names the trigger when nobody started a manual run', function (): void {
    $task = descriptionTask(['source' => 'manual', 'author_name' => null, 'external_id' => 'PROJ-9', 'external_url' => 'https://x.test/9']);
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task))->toBe(wrapped('header', "**[Yak thread]({$url})** started from [PROJ-9](https://x.test/9)."));
});

it('says who is responsible only when it is someone other than the starter', function (): void {
    $author = User::factory()->create(['github_login' => 'jane']);
    $other = User::factory()->create(['github_login' => 'john']);
    $same = descriptionTask(['responsible_user_id' => $author->id], $author);
    $different = descriptionTask(['responsible_user_id' => $other->id], $author);

    expect(DescriptionSections::header($same))->not->toContain('is responsible')
        ->and(DescriptionSections::header($different))->toContain(' **@john** is responsible.');
});

it('describes an automated run by its source and trigger title', function (string $source, string $kind): void {
    $owner = User::factory()->create(['github_login' => 'owner']);
    $task = descriptionTask([
        'source' => $source,
        'external_url' => 'https://sentry.test/issue/1',
        'responsible_user_id' => $owner->id,
        'context' => json_encode(['error' => 'TypeError: boom', 'sentry_issue_id' => '1', 'tests' => [], 'job_name' => 'unit', 'failures' => [], 'branch_name' => 'b']),
    ]);
    $header = DescriptionSections::header($task);

    expect($header)->toContain("started by {$kind}")->toContain(' **@owner** is responsible.');
})->with([
    ['sentry', 'a Sentry alert'],
    ['flaky-test', 'a flaky test'],
    ['ci-failure', 'a failing CI job'],
    ['preview-repair', 'a failed preview'],
]);

it('names the CI job and not the branch for a failing CI job', function (): void {
    $task = descriptionTask([
        'source' => 'ci-failure',
        'external_url' => 'https://ci.test/job/7',
        'context' => json_encode(['job_name' => 'Security Audit', 'failures' => [['branch' => 'feature/a', 'job_url' => 'https://ci.test/job/7']]]),
    ]);
    $header = DescriptionSections::header($task);

    expect($header)->toContain('started by a failing CI job: [`Security Audit`](https://ci.test/job/7).')
        ->not->toContain('feature/a');
});

it('links the Sentry error title in a code span', function (): void {
    $task = descriptionTask([
        'source' => 'sentry',
        'external_id' => '77',
        'external_url' => 'https://sentry.test/issue/77',
        'context' => json_encode(['error' => 'TypeError: boom', 'sentry_issue_id' => '77']),
    ]);
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task))->toBe(wrapped('header', "**[Yak thread]({$url})** started by a Sentry alert: [`TypeError: boom`](https://sentry.test/issue/77)."));
});

it('links the preview of the branch and names it after the repository', function (): void {
    $repository = Repository::factory()->create(['slug' => 'web', 'github_full_name' => 'acme/web']);
    BranchDeployment::factory()->create(['repository_id' => $repository->id, 'branch_name' => 'yak/x', 'hostname' => 'web-x.yak.test', 'status' => 'running']);
    $author = User::factory()->create(['github_login' => 'jane']);
    $task = descriptionTask(['repo' => 'web', 'branch_name' => 'yak/x'], $author);

    expect(DescriptionSections::header($task))->toEndWith(' The [Web Preview](https://web-x.yak.test) serves this branch.' . "\n<!-- /yak:header -->");
});

it('keeps the plain thread text for a thread that is not team visible', function (): void {
    $task = descriptionTask();
    $task->thread->update(['title' => 'Secret plan']);

    expect(DescriptionSections::header($task))->toContain('**[Yak thread](')->not->toContain('Secret plan');
});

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
    $url = 'https://github.com/o/r/pull/1';
    $profile = 'https://yak.test/repos/r/risk-profile';

    expect(DescriptionSections::risk(riskReport('low', 3), $url, $profile))
        ->toBe(wrapped('risk', "### Where the risk is\n\n**Low risk.** All 3 changed files are in low-risk areas."))
        ->and(DescriptionSections::risk(riskReport('low', 1), $url, $profile))->toContain('The changed file is in a low-risk area.')
        ->and(DescriptionSections::risk(riskReport(null, 2), $url, $profile))->toContain('No changed file is in a risk area.')
        ->and(DescriptionSections::risk(riskReport(null, 2, status: 'no-profile'), $url, $profile))
        ->toContain("This repository has no risk profile, so there is no risk map. [Set one up in Yak]({$profile}).")
        ->and(DescriptionSections::risk(riskReport(null, 300, status: 'too-large'), $url, $profile))
        ->toContain('This PR changes more than 200 files, so Yak did not classify its risk.')
        ->and(DescriptionSections::risk(riskReport(null, 2, status: 'failed'), $url, $profile))->toBe('');
});

it('does not claim every file is low risk when some are in no area', function (): void {
    $report = riskReport('low', 5, levels: [['level' => 'low', 'files' => 3, 'lines' => 9], ['level' => 'none', 'files' => 2, 'lines' => 4]]);

    expect(DescriptionSections::risk($report, 'https://github.com/o/r/pull/1', 'https://p'))
        ->toContain('**Low risk.** No changed file is in a high-risk area.')
        ->not->toContain('All 5 changed files');
});

it('links each attention file to its diff', function (): void {
    $url = 'https://github.com/o/r/pull/1';
    $block = DescriptionSections::risk(riskReport('high', 3, ['a.php', 'b.php', 'c.php']), $url, 'https://p');

    expect($block)->toContain('Start with the 3 files in high-risk areas: ')
        ->toContain('[`a.php`](' . $url . '/files#diff-' . hash('sha256', 'a.php') . '), ')
        ->toContain(' and [`c.php`](' . $url . '/files#diff-' . hash('sha256', 'c.php') . ').')
        ->and(DescriptionSections::risk(riskReport('high', 1, ['a.php']), $url, 'https://p'))->toContain('Start with the file in a high-risk area: [`a.php`]');
});

it('stops at five attention files and counts the rest', function (): void {
    $files = array_map(fn (int $number): string => "f{$number}.php", range(1, 8));
    $block = DescriptionSections::risk(riskReport('high', 8, $files), 'https://github.com/o/r/pull/1', 'https://p');

    expect($block)->toContain('Start with the 8 files in high-risk areas: ')
        ->toContain('`f5.php`](https://github.com/o/r/pull/1/files#diff-' . hash('sha256', 'f5.php') . ') and 3 more.')
        ->not->toContain('f6.php');
});

it('escapes a file name that tries to break out of its link', function (): void {
    $path = 'a`b|c](x).php';
    $block = DescriptionSections::risk(riskReport('high', 1, [$path]), 'https://github.com/o/r/pull/1', 'https://p');

    expect($block)->toContain("[`a'b\\|c](x).php`](https://github.com/o/r/pull/1/files#diff-" . hash('sha256', $path) . ')');
});

it('adds the co-owner approval after the risk sentence', function (): void {
    expect(DescriptionSections::risk(riskReport('high', 1, ['a.php']), 'https://github.com/o/r/pull/1', 'https://p', null, 'Jane Doe'))
        ->toEndWith("Jane Doe approved the high-risk areas before this PR opened.\n<!-- /yak:risk -->")
        ->and(DescriptionSections::coOwnerApproval('Jane Doe'))
        ->toBe(wrapped('risk', "### Where the risk is\n\nJane Doe approved the high-risk areas before this PR opened."));
});

it('puts the risk map and the files map in one row above the sentence, without the heading', function (): void {
    $report = PullRequestChangeReport::fromFiles([['filename' => 'A.php', 'additions' => 4, 'deletions' => 1]]);
    $block = DescriptionSections::risk(riskReport('high', 1, ['a.php']), 'https://github.com/o/r/pull/1', 'https://p', ['light' => 'https://l.png', 'dark' => 'https://d.png'], null, ['light' => 'https://fl.png', 'dark' => null], $report);

    expect($block)->toContain('<picture><source media="(prefers-color-scheme: dark)" srcset="https://d.png"><img src="https://l.png" alt="High risk: 1 of 1 files needs a careful look" width="480" align="top"></picture>'
        . '&emsp;<img src="https://fl.png" alt="1 file changed, 4 lines added and 1 removed" width="480" align="top">' . "\n\n" . 'Start with the file')
        ->not->toContain('### Where the risk is')
        ->not->toContain('<a href');
});

it('shows the files map alone when there is no risk map or the risk report failed', function (): void {
    $filesMap = ['light' => 'https://fl.png', 'dark' => null];
    $url = 'https://github.com/o/r/pull/1';
    $noProfile = DescriptionSections::risk(riskReport(null, 2, status: 'no-profile'), $url, 'https://p', null, null, $filesMap);
    $failed = DescriptionSections::risk(riskReport(null, 2, status: 'failed'), $url, 'https://p', null, 'Jane Doe', $filesMap);

    expect($noProfile)->toBe(wrapped('risk', '<img src="https://fl.png" alt="Files changed" width="480" align="top">' . "\n\n" . 'This repository has no risk profile, so there is no risk map. [Set one up in Yak](https://p).'))
        ->and($failed)->toBe(wrapped('risk', '<img src="https://fl.png" alt="Files changed" width="480" align="top">' . "\n\n" . 'Jane Doe approved the high-risk areas before this PR opened.'))
        ->and(DescriptionSections::risk(riskReport(null, 2, status: 'failed'), $url, 'https://p'))->toBe('');
});

it('writes the risk map alt text the way the image reads', function (): void {
    $map = ['light' => 'https://l.png', 'dark' => null];

    expect(DescriptionSections::risk(riskReport('high', 35, ['a.php', 'b.php']), 'https://g', 'https://p', $map))->toContain('alt="High risk: 2 of 35 files need a careful look"')
        ->and(DescriptionSections::risk(riskReport('high', 35, ['a.php']), 'https://g', 'https://p', $map))->toContain('alt="High risk: 1 of 35 files needs a careful look"')
        ->and(DescriptionSections::risk(riskReport('medium', 35), 'https://g', 'https://p', $map))->toContain('alt="Medium risk: no file is in a high-risk area"');
});

it('writes the notes with the verified line as its own paragraph', function (): void {
    $parts = AgentSummaryParts::fromMarkdown("## Summary\n\nDone.\n\n## What to check\n\n- the migration\n- the cache key\n\n## Verified\n\nRan the export test.");

    expect(DescriptionSections::notes($parts))->toBe(wrapped('notes', "### What to check\n\n- the migration\n- the cache key\n\nRan the export test."))
        ->and(DescriptionSections::notes(AgentSummaryParts::fromMarkdown("## Verified\n\nRan it.")))->toBe(wrapped('notes', "### What to check\n\nRan it."))
        ->and(DescriptionSections::notes(AgentSummaryParts::fromMarkdown('Only a summary.')))->toBe('');
});

it('collapses the change list and holds nothing else', function (): void {
    $parts = AgentSummaryParts::fromMarkdown("## Changes\n\n- `A.php`: adds export");
    $detail = "<details><summary>Changes in detail</summary>\n\n- `A.php`: adds export\n\n</details>";

    expect(DescriptionSections::changes($parts))->toBe(wrapped('changes', $detail))
        ->and(DescriptionSections::changes(AgentSummaryParts::fromMarkdown('Summary only.')))->toBe('')
        ->and(DescriptionSections::changes(AgentSummaryParts::fromMarkdown('Summary only.'), $detail))->toBe(wrapped('changes', $detail));
});

it('writes the closing line', function (): void {
    expect(DescriptionSections::closing('yak-bot'))->toBe(wrapped('closing', 'Mention @yak-bot in a comment to ask for a change.'))
        ->and(DescriptionSections::closing('yak-bot[bot]'))->toContain('Mention @yak-bot in a comment');
});

it('renders a tile with and without a dark variant', function (): void {
    expect(DescriptionSections::picture(['light' => 'https://l.png', 'dark' => null], 'Alt "text"'))->toBe('<img src="https://l.png" alt="Alt &quot;text&quot;" width="480" align="top">')
        ->and(DescriptionSections::picture(['light' => 'https://l.png', 'dark' => 'https://d.png'], 'Alt', 'https://t'))
        ->toBe('<a href="https://t"><picture><source media="(prefers-color-scheme: dark)" srcset="https://d.png"><img src="https://l.png" alt="Alt" width="480" align="top"></picture></a>')
        ->and(DescriptionSections::rows(['a', 'b', 'c']))->toBe("a&emsp;b\n\nc");
});

it('places the header banner above the sentence, with the card for narrow screens, linked to the thread', function (): void {
    $author = User::factory()->create(['name' => 'Jane Doe']);
    $task = descriptionTask(['external_id' => 'LINEAR-PROJ-123', 'external_url' => 'https://linear.app/acme/issue/PROJ-123'], $author);
    $images = ['light' => 'https://bl.png', 'dark' => 'https://bd.png', 'narrow' => ['light' => 'https://cl.png', 'dark' => 'https://cd.png'], 'isCard' => false];
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task, $images))->toContain('<a href="' . $url . '"><picture>'
        . '<source media="(prefers-color-scheme: dark) and (max-width: 699px)" srcset="https://cd.png">'
        . '<source media="(max-width: 699px)" srcset="https://cl.png">'
        . '<source media="(prefers-color-scheme: dark)" srcset="https://bd.png">'
        . '<img src="https://bl.png" alt="Started by Jane Doe from PROJ-123" width="974"></picture></a>' . "\n\n" . '**[Yak thread](')
        ->and(DescriptionSections::header($task, ['light' => 'https://bl.png', 'dark' => null, 'narrow' => null, 'isCard' => false]))
        ->toContain('<a href="' . $url . '"><img src="https://bl.png" alt="Started by Jane Doe from PROJ-123" width="974"></a>')
        ->and(DescriptionSections::header($task, ['light' => 'https://cl.png', 'dark' => 'https://cd.png', 'narrow' => null, 'isCard' => true]))
        ->toContain('<a href="' . $url . '"><picture><source media="(prefers-color-scheme: dark)" srcset="https://cd.png"><img src="https://cl.png" alt="Started by Jane Doe from PROJ-123" width="480"></picture></a>')
        ->and(DescriptionSections::header($task))->not->toContain('<img');
});

it('describes an automated run on the header card', function (): void {
    $task = descriptionTask(['source' => 'sentry', 'external_id' => '123', 'context' => json_encode(['error' => 'TypeError in StatusBadge'])]);

    expect(DescriptionSections::headerCardText($task))->toMatchArray(['title' => 'Sentry alert', 'subtitle' => 'TypeError in StatusBadge', 'icon' => 'alert'])
        ->and(DescriptionSections::headerCardAlt($task))->toBe('Sentry alert: TypeError in StatusBadge');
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

it('names the starter and the trigger of the root task on a follow-up', function (): void {
    $starter = User::factory()->create(['github_login' => 'jane', 'name' => 'Jane Doe']);
    $reviewer = User::factory()->create(['github_login' => 'reviewer', 'name' => 'Rita Reviewer']);
    $root = descriptionTask(['external_id' => 'LINEAR-PROJ-123', 'external_url' => 'https://linear.app/acme/issue/PROJ-123', 'responsible_user_id' => $starter->id], $starter);
    $followUp = YakTask::factory()->create([
        'thread_id' => $root->thread_id, 'parent_task_id' => $root->id, 'source' => 'github',
        'author_user_id' => $reviewer->id, 'author_name' => $reviewer->name, 'responsible_user_id' => $starter->id,
        'external_id' => 'LINEAR-PROJ-123-followup-987', 'external_url' => 'https://github.test/pull/9#comment',
    ]);

    expect(DescriptionSections::header($followUp))
        ->toContain('started by **@jane** from [PROJ-123](https://linear.app/acme/issue/PROJ-123).')
        ->not->toContain('reviewer')
        ->not->toContain('followup')
        ->not->toContain('is responsible')
        ->and(DescriptionSections::headerCardText($followUp))->toMatchArray(['title' => 'Jane Doe', 'subtitle' => 'started this from PROJ-123'])
        ->and(DescriptionSections::headerCardAlt($followUp))->toBe('Started by Jane Doe from PROJ-123');
});

it('compares the starter and the responsible person by user, and by name only when one has no user', function (): void {
    $jane = User::factory()->create(['github_login' => null, 'name' => 'Jane Doe']);
    $otherJane = User::factory()->create(['github_login' => null, 'name' => 'Jane Doe']);

    $sameUser = descriptionTask(['responsible_user_id' => $jane->id, 'responsible_name' => 'J. Doe'], $jane);
    $twoUsersOneName = descriptionTask(['responsible_user_id' => $otherJane->id], $jane);
    $nameOnly = descriptionTask(['responsible_user_id' => null, 'responsible_name' => 'jane doe'], $jane);

    expect(DescriptionSections::header($sameUser))->not->toContain('is responsible')
        ->and(DescriptionSections::header($twoUsersOneName))->toContain('**Jane Doe** is responsible.')
        ->and(DescriptionSections::header($nameOnly))->not->toContain('is responsible');
});

it('keeps a file name and a caption from closing their block', function (): void {
    $path = 'app/<!-- /yak:risk -->Evil.php';
    $risk = DescriptionSections::risk(riskReport('high', 1, [$path]), 'https://github.com/o/r/pull/1', 'https://p');
    $screenshots = DescriptionSections::screenshots([['caption' => 'Done <!-- /yak:screenshots --> [x](https://evil.test)', 'url' => 'https://a.png']]);

    expect(substr_count($risk, '<!-- /yak:risk -->'))->toBe(1)
        ->and($risk)->toEndWith('<!-- /yak:risk -->')
        ->and(substr_count($screenshots, '<!-- /yak:screenshots -->'))->toBe(1)
        ->and($screenshots)->toEndWith('<!-- /yak:screenshots -->')
        ->and($screenshots)->not->toContain('<!-- /yak:screenshots --> [x]');
});
