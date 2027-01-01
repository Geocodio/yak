<?php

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

function headerBlock(string $content): string
{
    return "<!-- yak:header -->\n{$content}\n<!-- /yak:header -->";
}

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

it('writes the header for a person with a linked GitHub account', function (): void {
    $author = User::factory()->create(['github_login' => 'jane']);
    $task = descriptionTask(['external_id' => 'LINEAR-PROJ-123', 'external_url' => 'https://linear.app/acme/issue/PROJ-123'], $author);
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task))->toBe(headerBlock("**[Yak thread]({$url})** started by **@jane** from [PROJ-123](https://linear.app/acme/issue/PROJ-123)."));
});

it('writes a plain name without an at sign when the person has no GitHub account', function (): void {
    $author = User::factory()->create(['github_login' => null, 'name' => 'Jane Doe']);
    $task = descriptionTask(['source' => 'slack', 'external_id' => 'C1', 'external_url' => 'https://slack.test/m'], $author);
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task))->toBe(headerBlock("**[Yak thread]({$url})** started by **Jane Doe** from [a Slack message](https://slack.test/m)."));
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

    expect(DescriptionSections::header($task))->toBe(headerBlock("**[Yak thread]({$url})** started by **@jane**."));
});

it('names the trigger when nobody started a manual run', function (): void {
    $task = descriptionTask(['source' => 'manual', 'author_name' => null, 'external_id' => 'PROJ-9', 'external_url' => 'https://x.test/9']);
    $url = TaskPageUrl::for($task);

    expect(DescriptionSections::header($task))->toBe(headerBlock("**[Yak thread]({$url})** started from [PROJ-9](https://x.test/9)."));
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

    expect(DescriptionSections::header($task))->toBe(headerBlock("**[Yak thread]({$url})** started by a Sentry alert: [`TypeError: boom`](https://sentry.test/issue/77)."));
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

it('writes the closing line', function (): void {
    Repository::factory()->create(['slug' => 'acme/web']);

    expect(DescriptionSections::closing('acme/web'))->toBe("<!-- yak:closing -->\nStart a comment with `/yak` to ask for a change.\n<!-- /yak:closing -->");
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
