<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use App\Services\ReviewReplyPoster;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;

beforeEach(function () {
    Queue::fake([SyncPullRequestDescriptionJob::class]);
    config()->set('yak.channels.github.installation_id', 77);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main']);
});

function followUpTask(array $overrides = []): YakTask
{
    $parent = YakTask::factory()->success()->create([
        'repo' => 'acme/web',
        'branch_name' => 'yak/CSV-1',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9,
    ]);

    return YakTask::factory()->awaitingCi()->create(array_merge([
        'parent_task_id' => $parent->id,
        'repo' => 'acme/web',
        'branch_name' => 'yak/CSV-1',
        'pr_url' => 'https://github.com/acme/web/pull/9',
        'pr_number' => 9,
        'result_summary' => '- Added backoff',
    ], $overrides));
}

function existingPrGitHub(string $body = ''): MockInterface
{
    $github = test()->mock(GitHubAppService::class);
    $github->shouldReceive('findOpenPullRequestForBranch')
        ->once()
        ->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9', 'body' => $body]);
    $github->shouldReceive('commentOnPullRequest')
        ->once()
        ->withArgs(fn (int $installationId, string $repo, int $number, string $body): bool => str_contains($body, '- Added backoff'))
        ->andReturn(true);

    return $github;
}

it('posts thread replies before the summary comment', function () {
    $github = existingPrGitHub();
    $poster = $this->mock(ReviewReplyPoster::class);
    $poster->shouldReceive('post')->once()->withArgs(fn (YakTask $task, string $repo, int $number): bool => $repo === 'acme/web' && $number === 9);
    $this->mock(PullRequestBodyUpdater::class)->shouldNotReceive('setSectionsUsing');

    $task = followUpTask(['review_replies' => [1 => 'Done.']]);
    (new CreatePullRequestJob($task))->handle($github);

    expect($task->fresh()->review_replies)->toBeNull();
});

it('skips the summary comment when the run only produced replies', function () {
    $github = test()->mock(GitHubAppService::class);
    $github->shouldReceive('findOpenPullRequestForBranch')->once()->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9']);
    $github->shouldNotReceive('commentOnPullRequest');
    $this->mock(ReviewReplyPoster::class)->shouldReceive('post')->once();
    $this->mock(PullRequestBodyUpdater::class)->shouldNotReceive('setSectionsUsing');

    (new CreatePullRequestJob(followUpTask(['result_summary' => null, 'review_replies' => [1 => 'Done.']])))->handle($github);
});

it('skips the placeholder comment when the follow-up already posted its replies', function () {
    $github = test()->mock(GitHubAppService::class);
    $github->shouldReceive('findOpenPullRequestForBranch')->once()->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9']);
    $github->shouldNotReceive('commentOnPullRequest');
    $this->mock(PullRequestBodyUpdater::class)->shouldNotReceive('setSectionsUsing');

    $task = followUpTask(['result_summary' => null, 'review_replies' => []]);
    (new CreatePullRequestJob($task))->handle($github);

    expect($task->fresh()->review_replies)->toBeNull();
});

it('posts the comment and rewrites the description, notes and changes sections when a rewrite is stored', function () {
    $github = existingPrGitHub($body = PullRequestBodySections::wrap(PullRequestBodySections::HEADER, 'h') . PullRequestBodySections::wrap(PullRequestBodySections::NOTES, 'old notes'));
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')
        ->once()
        ->withArgs(buildsSections(fn (string $repo, int $number, array $sections): bool => $repo === 'acme/web'
            && $number === 9
            && array_keys($sections) === [PullRequestBodySections::DESCRIPTION, PullRequestBodySections::NOTES, PullRequestBodySections::CHANGES]
            && $sections[PullRequestBodySections::DESCRIPTION] === PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'Whole PR.')
            && str_contains($sections[PullRequestBodySections::NOTES], "### What to check\n\n- the cache key\n\n### Verified\n\nRan the suite.")
            && str_contains($sections[PullRequestBodySections::CHANGES], '<details><summary>Changes in detail</summary>'), $body))
        ->andReturn([PullRequestBodySections::DESCRIPTION, PullRequestBodySections::NOTES, PullRequestBodySections::CHANGES]);

    $task = followUpTask(['pr_body_update' => "## Summary\n\nWhole PR.\n\n## What to check\n\n- the cache key\n\n## Verified\n\nRan the suite.\n\n## Changes\n\n- `A.php`: export"]);

    (new CreatePullRequestJob($task))->handle($github);
});

it('empties the notes and changes sections when the rewrite has none', function () {
    $github = existingPrGitHub($body = PullRequestBodySections::wrap(PullRequestBodySections::HEADER, 'h') . PullRequestBodySections::wrap(PullRequestBodySections::NOTES, 'old notes'));
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')
        ->once()
        ->withArgs(buildsSections(fn (string $repo, int $number, array $sections): bool => $sections[PullRequestBodySections::NOTES] === PullRequestBodySections::wrap(PullRequestBodySections::NOTES, '')
            && $sections[PullRequestBodySections::CHANGES] === PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, ''), $body))
        ->andReturn([]);

    (new CreatePullRequestJob(followUpTask(['pr_body_update' => 'Only a summary.'])))->handle($github);
});

it('keeps a new-shape body without notes new-shape when the follow-up has none', function () {
    $github = existingPrGitHub($body = PullRequestBodySections::wrap(PullRequestBodySections::HEADER, 'h') . PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old') . PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, ''));
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')
        ->once()
        ->withArgs(buildsSections(fn (string $repo, int $number, array $sections): bool => array_keys($sections) === [PullRequestBodySections::DESCRIPTION, PullRequestBodySections::CHANGES]
            && $sections[PullRequestBodySections::DESCRIPTION] === PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'Whole PR.'), $body))
        ->andReturn([PullRequestBodySections::DESCRIPTION]);
    $updater->shouldNotReceive('insertSectionBefore');

    (new CreatePullRequestJob(followUpTask(['pr_body_update' => "## Summary\n\nWhole PR."])))->handle($github);
});

it('inserts the notes before the changes when a new-shape body has no notes block and the follow-up has notes', function () {
    $github = existingPrGitHub($body = PullRequestBodySections::wrap(PullRequestBodySections::HEADER, 'h') . PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, ''));
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')->once()->withArgs(buildsSections(null, $body))
        ->andReturn([PullRequestBodySections::DESCRIPTION, PullRequestBodySections::CHANGES]);
    $updater->shouldReceive('insertSectionBefore')
        ->once()
        ->withArgs(fn (string $repo, int $number, string $beforeName, string $name, string $section): bool => $beforeName === PullRequestBodySections::CHANGES
            && $name === PullRequestBodySections::NOTES
            && str_contains($section, "### What to check\n\n- the cache key"))
        ->andReturn(true);

    (new CreatePullRequestJob(followUpTask(['pr_body_update' => "## Summary\n\nWhole PR.\n\n## What to check\n\n- the cache key"])))->handle($github);
});

it('gives a body opened before the notes section the whole rewrite as its description and nothing else', function () {
    $github = existingPrGitHub($body = PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old'));
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')
        ->once()
        ->withArgs(buildsSections(fn (string $repo, int $number, array $sections): bool => array_keys($sections) === [PullRequestBodySections::DESCRIPTION]
            && str_contains($sections[PullRequestBodySections::DESCRIPTION], "## Summary\n\nWhole PR."), $body))
        ->andReturn([PullRequestBodySections::DESCRIPTION]);

    (new CreatePullRequestJob(followUpTask(['pr_body_update' => "## Summary\n\nWhole PR."])))->handle($github);
});

it('rebuilds the screenshots section from the follow-up task screenshots', function () {
    $github = existingPrGitHub();
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')
        ->once()
        ->withArgs(buildsSections(fn (string $repo, int $number, array $sections): bool => array_keys($sections) === [PullRequestBodySections::SCREENSHOTS]
            && ! str_contains($sections[PullRequestBodySections::SCREENSHOTS], '### Screenshots')
            && str_contains($sections[PullRequestBodySections::SCREENSHOTS], '_After the fix_')))->andReturn([PullRequestBodySections::SCREENSHOTS]);

    $task = followUpTask();
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'b.png', 'disk_path' => "{$task->id}/screenshots/b.png", 'size_bytes' => 1, 'caption' => 'After the fix']);

    (new CreatePullRequestJob($task))->handle($github);
});

it('inserts the screenshots section before the risk section when the PR body has no screenshots markers', function () {
    $github = existingPrGitHub($body = PullRequestBodySections::wrap(PullRequestBodySections::RISK, ''));
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')->once()->withArgs(buildsSections(null, $body))
        ->andReturn([]);
    $updater->shouldReceive('insertSectionBefore')
        ->once()
        ->withArgs(fn (string $repo, int $number, string $beforeName, string $name, string $section): bool => $repo === 'acme/web'
            && $number === 9
            && $beforeName === PullRequestBodySections::RISK
            && $name === PullRequestBodySections::SCREENSHOTS
            && str_contains($section, '_After the fix_'))
        ->andReturn(true);

    $task = followUpTask();
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'b.png', 'disk_path' => "{$task->id}/screenshots/b.png", 'size_bytes' => 1, 'caption' => 'After the fix']);

    (new CreatePullRequestJob($task))->handle($github);
});

it('inserts the screenshots section before the description of a body opened before the risk section', function () {
    $github = existingPrGitHub($body = PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old'));
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')->once()->withArgs(buildsSections(null, $body))
        ->andReturn([]);
    $updater->shouldReceive('insertSectionBefore')
        ->once()
        ->withArgs(fn (string $repo, int $number, string $beforeName): bool => $beforeName === PullRequestBodySections::DESCRIPTION)
        ->andReturn(true);

    $task = followUpTask();
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'b.png', 'disk_path' => "{$task->id}/screenshots/b.png", 'size_bytes' => 1, 'caption' => 'After the fix']);

    (new CreatePullRequestJob($task))->handle($github);
});

it('does not touch the body when there is no rewrite and no screenshots', function () {
    $github = existingPrGitHub();
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldNotReceive('setSectionsUsing');

    (new CreatePullRequestJob(followUpTask()))->handle($github);
});

it('logs and continues when the body update fails', function () {
    $github = existingPrGitHub();
    $updater = $this->mock(PullRequestBodyUpdater::class);
    $updater->shouldReceive('setSectionsUsing')->once()->andThrow(new RuntimeException('boom'));
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once();

    (new CreatePullRequestJob(followUpTask(['pr_body_update' => 'new'])))->handle($github);
});

it('syncs the description after a follow-up refresh', function () {
    $github = existingPrGitHub();
    $this->mock(PullRequestBodyUpdater::class)->shouldReceive('setSectionsUsing')->withArgs(buildsSections(null))->andReturn([]);

    (new CreatePullRequestJob(followUpTask(['pr_body_update' => 'new'])))->handle($github);

    Queue::assertPushed(SyncPullRequestDescriptionJob::class, fn (SyncPullRequestDescriptionJob $job): bool => $job->repoSlug === 'acme/web' && $job->prNumber === 9);
});

it('decides the body shape from the live body inside the lock', function () {
    // The body read before the lock has the old shape; by the time of the write it has the new shape.
    $github = existingPrGitHub(PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old'));
    $live = PullRequestBodySections::wrap(PullRequestBodySections::HEADER, 'h') . "\n\n"
        . PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old') . "\n\n"
        . PullRequestBodySections::wrap(PullRequestBodySections::NOTES, 'old notes') . "\n\n"
        . PullRequestBodySections::wrap(PullRequestBodySections::CHANGES, '');
    $github->shouldReceive('getPullRequest')->andReturn(['body' => $live]);
    $written = null;
    $github->shouldReceive('updatePullRequest')->once()->andReturnUsing(function (int $installation, string $repo, int $number, array $data) use (&$written): array {
        $written = $data['body'];

        return [];
    });

    (new CreatePullRequestJob(followUpTask(['pr_body_update' => "## Summary\n\nWhole PR.\n\n## What to check\n\n- the cache key\n\n## Changes\n\n- `A.php`: export"])))->handle($github);

    expect($written)->toContain(PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'Whole PR.'))
        ->toContain("<!-- yak:notes -->\n### What to check\n\n- the cache key\n<!-- /yak:notes -->")
        ->toContain('<details><summary>Changes in detail</summary>')
        ->not->toContain("\n## What to check");
});

it('keeps the poster as the first tile when a follow-up refreshes the media rows', function () {
    $github = existingPrGitHub();
    $live = implode("\n\n", [
        PullRequestBodySections::wrap(PullRequestBodySections::HEADER, 'h'),
        PullRequestBodySections::wrap(PullRequestBodySections::DESCRIPTION, 'old'),
        PullRequestBodySections::wrap(PullRequestBodySections::WALKTHROUGH, ''),
        PullRequestBodySections::wrap(PullRequestBodySections::SCREENSHOTS, 'old rows'),
        PullRequestBodySections::wrap(PullRequestBodySections::RISK, ''),
    ]);
    $github->shouldReceive('getPullRequest')->andReturn(['body' => $live]);
    $written = null;
    $github->shouldReceive('updatePullRequest')->once()->andReturnUsing(function (int $installation, string $repo, int $number, array $data) use (&$written): array {
        $written = $data['body'];

        return [];
    });

    $task = followUpTask();
    $root = YakTask::find($task->parent_task_id);
    Artifact::factory()->videoCut()->create(['yak_task_id' => $root->id]);
    $thumbnail = Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $root->id]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'b.png', 'disk_path' => "{$task->id}/screenshots/b.png", 'size_bytes' => 1, 'caption' => 'After the fix']);

    (new CreatePullRequestJob($task))->handle($github);

    expect($written)->toContain('<!-- yak:screenshots -->' . "\n" . '<a href="' . route('walkthroughs.show', $root) . '"><img src="' . $thumbnail->publicUrl() . '" alt="Walkthrough, 0:00" width="480" align="top"></a>&emsp;<img')
        ->toContain('title="After the fix"')
        ->not->toContain('old rows')
        ->and(trim(Str::between($written, '<!-- yak:walkthrough -->', '<!-- /yak:walkthrough -->')))->toBe('');
});
