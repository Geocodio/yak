<?php

use App\DataTransferObjects\AgentSummaryParts;
use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Enums\ConcernCheckFailure;
use App\Models\BranchDeployment;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadFileEdit;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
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

    $task = YakTask::factory()->create([
        'thread_id' => $thread->id,
        'author_user_id' => $author?->id,
        'author_name' => $author?->name,
        'source' => 'manual',
        'external_id' => 'MANUAL-1',
        'external_url' => null,
        ...$attributes,
    ]);

    foreach ([$thread->repo, $task->repo] as $slug) {
        Repository::query()->where('slug', $slug)->exists() || Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]);
    }

    return $task;
}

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

it('writes the closing line', function (): void {
    Repository::factory()->create(['slug' => 'acme/web']);

    expect(DescriptionSections::closing('acme/web'))->toBe(wrapped('closing', 'Start a comment with `/yak` to ask for a change.'));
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
        'thread_id' => $root->thread_id, 'parent_task_id' => $root->id, 'source' => 'github', 'repo' => $root->repo,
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
    $risk = DescriptionSections::risk(riskReport('touched', 1, [['name' => 'app/<!-- /yak:risk -->Evil', 'approval' => 'always_human', 'evidence' => 'x']]), 'https://u');
    $screenshots = DescriptionSections::screenshots([['caption' => 'Done <!-- /yak:screenshots --> [x](https://evil.test)', 'url' => 'https://a.png']]);

    expect(substr_count($risk, '<!-- /yak:risk -->'))->toBe(1)
        ->and($risk)->toEndWith('<!-- /yak:risk -->')
        ->and(substr_count($screenshots, '<!-- /yak:screenshots -->'))->toBe(1)
        ->and($screenshots)->toEndWith('<!-- /yak:screenshots -->')
        ->and($screenshots)->not->toContain('<!-- /yak:screenshots --> [x]');
});

function addRequesterMessage(YakTask $task, array $attributes): void
{
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $task->thread_id, 'started_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, ...$attributes]);
}

it('names every requester in the pull request header', function (): void {
    $author = User::factory()->create(['github_login' => 'priya', 'name' => 'Priya Nair']);
    $task = descriptionTask([], $author);
    $jonas = User::factory()->create(['name' => 'Jonas Lund', 'github_login' => null]);
    addRequesterMessage($task, ['author_user_id' => $author->id, 'author_name' => 'Priya Nair']);
    addRequesterMessage($task, ['author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund', 'kind' => 'steer']);
    addRequesterMessage($task, ['author_name' => 'Sam Example', 'source' => 'linear', 'kind' => 'steer']);

    $header = DescriptionSections::header($task);

    expect($header)->toContain(' Requested by **@priya**, **Jonas Lund** and **Sam Example**.')
        ->and($header)->not->toContain('—');
});

it('names every requester in the header of a thread repository row', function (): void {
    $task = descriptionTask();
    $row = ThreadRepository::factory()->create(['thread_id' => $task->thread_id]);
    addRequesterMessage($task, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    addRequesterMessage($task, ['author_name' => 'Jonas Lund', 'source' => 'slack']);

    expect(DescriptionSections::header($task, null, $row))->toContain('Requested by **Priya Nair** and **Jonas Lund**.');
});

it('leaves the header alone for one requester', function (): void {
    $task = descriptionTask();
    addRequesterMessage($task, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    addRequesterMessage($task, ['author_name' => 'Priya Nair', 'source' => 'slack', 'kind' => 'steer']);

    expect(DescriptionSections::header($task))->not->toContain('Requested by');
});

it('does not name a system note\'s author in the pull request header', function (): void {
    $task = descriptionTask();
    addRequesterMessage($task, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    addRequesterMessage($task, ['author_name' => 'Yak', 'source' => 'system', 'kind' => 'steer']);

    expect(DescriptionSections::header($task))->not->toContain('Requested by')->not->toContain('Yak**');
});

it('names a person who steered after the previous pull request opened', function (): void {
    $task = descriptionTask();
    $thread = $task->thread;
    YakTask::factory()->create(['thread_id' => $thread->id, 'pr_opened_at' => now()->subHour()]);
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'started_at' => now()->subHours(2)]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_name' => 'Priya Nair', 'source' => 'slack', 'created_at' => now()->subHours(2)]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'author_name' => 'Jonas Lund', 'source' => 'slack', 'created_at' => now()->subMinutes(5)]);
    addRequesterMessage($task, ['author_name' => 'Sam Example', 'source' => 'slack']);

    expect(DescriptionSections::header($task))->toContain('Requested by **Jonas Lund** and **Sam Example**.');
});

it('leaves a file editor and a nameless row out of the requested by line', function (): void {
    $task = descriptionTask();
    $editor = User::factory()->create(['name' => 'Rae Editor']);
    ThreadFileEdit::factory()->create(['thread_id' => $task->thread_id, 'user_id' => $editor->id]);
    addRequesterMessage($task, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    addRequesterMessage($task, ['author_name' => 'Jonas Lund', 'source' => 'slack', 'kind' => 'steer']);
    addRequesterMessage($task, ['source' => 'linear', 'kind' => 'steer']);

    expect(DescriptionSections::header($task))->toContain('Requested by **Priya Nair** and **Jonas Lund**.')
        ->not->toContain('Rae Editor')->not->toContain('linear');
});

it('an empty name never prints a source in the pull request text', function (): void {
    $task = descriptionTask();
    addRequesterMessage($task, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    addRequesterMessage($task, ['author_name' => 'Jonas Lund', 'source' => 'slack']);
    addRequesterMessage($task, ['author_name' => '', 'source' => 'linear', 'kind' => 'steer']);

    $header = DescriptionSections::header($task);

    expect($header)->toContain('Requested by **Priya Nair** and **Jonas Lund**.')
        ->not->toContain('linear');
});

it('never turns a sender\'s name that is a bare URL into a link', function (): void {
    $task = descriptionTask();
    addRequesterMessage($task, ['author_name' => 'Priya Nair', 'source' => 'slack']);
    addRequesterMessage($task, ['author_name' => 'https://example.test/x', 'source' => 'slack', 'kind' => 'steer']);

    $header = DescriptionSections::header($task);

    expect($header)->toContain('Requested by **Priya Nair** and **`https://example.test/x`**.');
});

it('names a failed preview by its error in plain text, or by its branch when the output ends in a dot line', function (string $excerpt, string $title): void {
    $task = descriptionTask([
        'source' => 'preview-repair',
        'external_url' => 'https://yak.test/deployments/7',
        'context' => json_encode(['branch_name' => 'feature/map', 'error_excerpt' => $excerpt]),
    ]);

    expect(DescriptionSections::header($task))->toContain("started by a failed preview: [`{$title}`](https://yak.test/deployments/7).")
        ->and(DescriptionSections::headerCardText($task)['subtitle'])->toBe($title);
})->with([
    'colored error' => ["building\n\e[31mnpm error\e[0m Exit handler never called!\n\e[0m\n", 'npm error Exit handler never called!'],
    'finished step' => ['  spatie/laravel-ray ' . str_repeat("\e[90m.\e[39m", 20) . " \e[32;1mDONE\e[39;22m", 'feature/map'],
    'dot line cut inside a color code' => ['  spatie/laravel-ray ' . str_repeat("\e[90m.\e[39m", 20) . "\e[9", 'feature/map'],
    'failed step' => ["  create_maps_table \e[90m........\e[39m 12ms \e[31;1mFAIL\e[39;22m", 'create_maps_table ........ 12ms FAIL'],
    'no output' => ['', 'feature/map'],
]);
