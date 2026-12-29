<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\PullRequestBodySections as Sections;
use App\Services\ReviewReplyPoster;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;

beforeEach(function (): void {
    Queue::fake([SyncPullRequestDescriptionJob::class]);
    config()->set('yak.channels.github.installation_id', 77);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main']);
});

/** @param array<string, mixed> $overrides */
function mediaFollowUpTask(array $overrides = []): YakTask
{
    $shared = ['repo' => 'acme/web', 'branch_name' => 'yak/CSV-1', 'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9];
    $parent = YakTask::factory()->success()->create($shared);

    return YakTask::factory()->awaitingCi()->create([...$shared, 'parent_task_id' => $parent->id, 'result_summary' => '- Added backoff', ...$overrides]);
}

/**
 * Fakes GitHub with an open pull request for the branch; returns what was written to it.
 * `$liveBody` is what a later read gets, when it differs from the body the job found first.
 */
function mediaExistingPullRequest(string $body = '', ?string $liveBody = null): object
{
    $state = (object) ['body' => $liveBody ?? $body, 'comments' => [], 'writes' => 0, 'isWriteFailing' => false];

    test()->mock(GitHubAppService::class, function (MockInterface $mock) use ($state, $body): void {
        $mock->shouldReceive('findOpenPullRequestForBranch')->once()->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9', 'body' => $body]);
        $mock->shouldReceive('commentOnPullRequest')->andReturnUsing(function (int $installation, string $repo, int $number, string $comment) use ($state): bool {
            $state->comments[] = [$repo, $number, $comment];

            return true;
        });
        $mock->shouldReceive('getPullRequest')->andReturnUsing(fn (): array => ['body' => $state->body]);
        $mock->shouldReceive('updatePullRequest')->andReturnUsing(function (int $installation, string $repo, int $number, array $data) use ($state): array {
            if ($state->isWriteFailing) {
                throw new RuntimeException('boom');
            }

            $state->writes++;
            $state->body = $data['body'];

            return [];
        });
    });

    return $state;
}

function mediaRunFollowUp(YakTask $task): void
{
    (new CreatePullRequestJob($task))->handle(app(GitHubAppService::class));
}

/** @param array<string, string> $blocks section name => content, in body order */
function mediaBody(array $blocks): string
{
    return implode("\n\n", array_map(fn (string $name, string $content): string => Sections::wrap($name, $content), array_keys($blocks), $blocks));
}

function mediaFollowUpScreenshot(YakTask $task): void
{
    Artifact::factory()->create(['yak_task_id' => $task->id, 'filename' => 'b.png', 'disk_path' => "{$task->id}/screenshots/b.png", 'caption' => 'After the fix']);
}

it('posts the thread replies and the summary comment, and leaves the body alone without a rewrite', function (): void {
    $github = mediaExistingPullRequest();
    $this->mock(ReviewReplyPoster::class)->shouldReceive('post')->once()->withArgs(fn (YakTask $task, string $repo, int $number): bool => $repo === 'acme/web' && $number === 9);
    $task = mediaFollowUpTask(['review_replies' => [1 => 'Done.']]);

    mediaRunFollowUp($task);

    expect($github->comments)->toBe([['acme/web', 9, "Yak pushed changes addressing your feedback:\n\n- Added backoff"]])
        ->and($github->writes)->toBe(0)
        ->and($task->fresh()->review_replies)->toBeNull();
});

it('posts no comment when the run has no summary', function (array $replies): void {
    $github = mediaExistingPullRequest();
    $this->mock(ReviewReplyPoster::class)->shouldReceive('post')->once();
    $task = mediaFollowUpTask(['result_summary' => null, 'review_replies' => $replies]);

    mediaRunFollowUp($task);

    expect($github->comments)->toBe([])
        ->and($github->writes)->toBe(0)
        ->and($task->fresh()->review_replies)->toBeNull();
})->with([
    'replies only' => [[1 => 'Done.']],
    'replies already posted' => [[]],
]);

it('rewrites the description, notes and changes sections and syncs the description', function (): void {
    $github = mediaExistingPullRequest(mediaBody(['header' => 'h', 'description' => 'old', 'notes' => 'old notes', 'changes' => 'old changes']));

    mediaRunFollowUp(mediaFollowUpTask(['pr_body_update' => "## Summary\n\nWhole PR.\n\n## What to check\n\n- the cache key\n\n## Verified\n\nRan the suite.\n\n## Changes\n\n- `A.php`: export"]));

    expect($github->body)->toBe(mediaBody([
        'header' => 'h',
        'description' => 'Whole PR.',
        'notes' => "### What to check\n\n- the cache key\n\n### Verified\n\nRan the suite.",
        'changes' => "<details><summary>Changes in detail</summary>\n\n- `A.php`: export\n\n</details>",
    ]));
    Queue::assertPushed(SyncPullRequestDescriptionJob::class, fn (SyncPullRequestDescriptionJob $job): bool => $job->repoSlug === 'acme/web' && $job->prNumber === 9);
});

it('fits the rewrite to the shape of the body', function (array $blocks, string $update, array $expected): void {
    $github = mediaExistingPullRequest(mediaBody($blocks));

    mediaRunFollowUp(mediaFollowUpTask(['pr_body_update' => $update]));

    expect($github->body)->toBe(mediaBody($expected));
})->with([
    'empties notes and changes the rewrite lacks' => [
        ['header' => 'h', 'description' => 'old', 'notes' => 'old notes', 'changes' => 'old changes'], "## Summary\n\nWhole PR.",
        ['header' => 'h', 'description' => 'Whole PR.', 'notes' => '', 'changes' => ''],
    ],
    'adds no notes block without notes' => [
        ['header' => 'h', 'description' => 'old', 'changes' => ''], "## Summary\n\nWhole PR.",
        ['header' => 'h', 'description' => 'Whole PR.', 'changes' => ''],
    ],
    'inserts the notes before the changes' => [
        ['header' => 'h', 'description' => 'old', 'changes' => ''], "## Summary\n\nWhole PR.\n\n## What to check\n\n- the cache key",
        ['header' => 'h', 'description' => 'Whole PR.', 'notes' => "### What to check\n\n- the cache key", 'changes' => ''],
    ],
    'gives a body from before the header the whole rewrite' => [
        ['description' => 'old'], "## Summary\n\nWhole PR.",
        ['description' => "## Summary\n\nWhole PR."],
    ],
]);

it('decides the body shape from the live body inside the lock', function (): void {
    $github = mediaExistingPullRequest(mediaBody(['description' => 'old']), liveBody: mediaBody(['header' => 'h', 'description' => 'old', 'notes' => 'old notes', 'changes' => '']));

    mediaRunFollowUp(mediaFollowUpTask(['pr_body_update' => "## Summary\n\nWhole PR.\n\n## What to check\n\n- the cache key"]));

    expect($github->body)->toContain(Sections::wrap('description', 'Whole PR.'), Sections::wrap('notes', "### What to check\n\n- the cache key"))
        ->not->toContain("\n## What to check");
});

it('writes the follow-up screenshots where the body has room for them', function (array $blocks, array $order): void {
    $github = mediaExistingPullRequest(mediaBody($blocks));
    $task = mediaFollowUpTask();
    mediaFollowUpScreenshot($task);

    mediaRunFollowUp($task);

    preg_match_all('/<!-- yak:(\w+) -->/', $github->body, $names);
    expect($names[1])->toBe($order)
        ->and(Str::between($github->body, '<!-- yak:screenshots -->', '<!-- /yak:screenshots -->'))->toContain('![After the fix](', '_After the fix_')
        ->not->toContain('### Screenshots')
        ->not->toContain('old rows');
})->with([
    'replaces the screenshots block' => [['screenshots' => 'old rows', 'description' => 'old'], ['screenshots', 'description']],
    'before the risk section' => [['description' => 'old', 'risk' => ''], ['description', 'screenshots', 'risk']],
    'before the description without a risk section' => [['description' => 'old'], ['screenshots', 'description']],
]);

it('keeps the poster as the first tile when a follow-up refreshes the media rows', function (): void {
    $github = mediaExistingPullRequest(liveBody: mediaBody(['header' => 'h', 'description' => 'old', 'walkthrough' => '', 'screenshots' => 'old rows', 'risk' => '']));
    $task = mediaFollowUpTask();
    $root = YakTask::find($task->parent_task_id);
    Artifact::factory()->videoCut()->create(['yak_task_id' => $root->id]);
    $thumbnail = Artifact::factory()->videoThumbnail()->create(['yak_task_id' => $root->id]);
    mediaFollowUpScreenshot($task);

    mediaRunFollowUp($task);

    expect($github->body)->toContain('<!-- yak:screenshots -->' . "\n" . '<a href="' . route('walkthroughs.show', $root) . '"><img src="' . $thumbnail->publicUrl() . '" alt="Walkthrough, 0:00" width="480" align="top"></a>&emsp;<img', 'title="After the fix"')
        ->not->toContain('old rows')
        ->and(trim(Str::between($github->body, '<!-- yak:walkthrough -->', '<!-- /yak:walkthrough -->')))->toBe('');
});

it('logs and continues when the body update fails', function (): void {
    $github = mediaExistingPullRequest(mediaBody(['description' => 'old']));
    $github->isWriteFailing = true;
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();
    Log::shouldReceive('warning')->once();

    mediaRunFollowUp(mediaFollowUpTask(['pr_body_update' => 'new']));

    Queue::assertPushed(SyncPullRequestDescriptionJob::class);
});
