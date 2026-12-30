<?php

use App\Actions\RecordPullRequestOutcome;
use App\Models\Artifact;
use App\Models\YakTask;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake('artifacts'));

/** @param  array<string, mixed>  $attributes */
function tasksG1Shot(YakTask $task, string $filename, array $attributes = []): Artifact
{
    Storage::disk('artifacts')->put("{$task->id}/{$filename}", 'png-bytes');

    return Artifact::factory()->screenshot()->create($attributes + ['yak_task_id' => $task->id, 'filename' => $filename, 'disk_path' => "{$task->id}/{$filename}"]);
}

/** @param  array<string, mixed>  $attributes */
function tasksG1Done(array $attributes = []): YakTask
{
    return YakTask::factory()->success()->create($attributes + ['source' => 'manual', 'pr_url' => 'https://github.com/acme/web/pull/1']);
}

it('gives a screenshot its token only when a body or a refresh embeds it', function () {
    $followUp = tasksG1Done(['parent_task_id' => tasksG1Done()->id]);
    $shot = tasksG1Shot($followUp, 'c.png');

    expect($shot->public_token)->toBeNull();

    $block = app(PullRequestBodyBuilder::class)->mediaBlocks($followUp)['screenshots'];

    expect($shot->refresh()->public_token)->not->toBeNull()
        ->and($block)->toContain($shot->publicUrl())->not->toContain('signature=');
});

it('revokes the screenshot links of the whole chain when the pull request ends, and no others', function (bool $merged) {
    $url = 'https://github.com/acme/web/pull/1';
    $root = tasksG1Done();
    $child = tasksG1Done(['parent_task_id' => $root->id, 'pr_url' => null]);
    $grandchild = tasksG1Done(['parent_task_id' => $child->id, 'pr_url' => null]);
    $shots = [tasksG1Shot($root, 'a.png'), tasksG1Shot($child, 'b.png'), tasksG1Shot($grandchild, 'c.png')];
    $prImage = tasksG1Shot($root, 'i.png', ['role' => 'pr-image']);
    $other = tasksG1Shot(tasksG1Done(['pr_url' => 'https://github.com/acme/web/pull/2']), 'o.png');
    foreach ([...$shots, $other] as $shot) {
        $shot->issuePublicToken();
    }
    $oldUrl = $shots[0]->publicUrl();
    $oldNewestUrl = $shots[2]->publicUrl();
    $this->get($oldUrl)->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    app(RecordPullRequestOutcome::class)->record($url, merged: $merged);
    app(RecordPullRequestOutcome::class)->record($url, merged: $merged);

    expect(array_map(fn (Artifact $shot) => $shot->refresh()->public_token, $shots))->toBe([null, null, null])
        ->and($prImage->refresh()->public_token)->not->toBeNull()
        ->and($other->refresh()->public_token)->not->toBeNull();
    $this->get($oldUrl)->assertNotFound();
    $this->get($prImage->publicUrl())->assertOk()->assertHeader('Cache-Control', 'max-age=31536000, public');
    $this->get($other->publicUrl())->assertOk();

    app(PullRequestBodyBuilder::class)->mediaBlocks($root);
    expect($shots[2]->refresh()->publicUrl())->not->toBeNull()->not->toBe($oldNewestUrl);
})->with(['merged' => true, 'closed' => false]);

it('serves a screenshot only while the conversation has an open pull request', function (array $attributes, int $status) {
    $task = tasksG1Done($attributes);
    $shot = tasksG1Shot($task, 'a.png');
    $shot->issuePublicToken();

    $this->get($shot->publicUrl())->assertStatus($status);
})->with([
    'no pull request' => [['pr_url' => null], 404],
    'merged, token still set' => [['pr_merged_at' => '2026-01-01 00:00:00'], 404],
    'closed, token still set' => [['pr_closed_at' => '2026-01-01 00:00:00'], 404],
]);

it('serves a screenshot of the first task once a follow-up has the pull request', function () {
    $root = tasksG1Done(['pr_url' => null]);
    tasksG1Done(['parent_task_id' => $root->id]);
    $shot = tasksG1Shot($root, 'a.png');
    $shot->issuePublicToken();

    $this->get($shot->publicUrl())->assertOk();
});
