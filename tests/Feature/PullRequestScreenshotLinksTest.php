<?php

use App\Actions\RecordPullRequestOutcome;
use App\Models\Artifact;
use App\Models\YakTask;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake('artifacts'));

function screenshotFor(YakTask $task, string $filename): Artifact
{
    Storage::disk('artifacts')->put("{$task->id}/{$filename}", 'png-bytes');

    return Artifact::factory()->screenshot()->create([
        'yak_task_id' => $task->id,
        'filename' => $filename,
        'disk_path' => "{$task->id}/{$filename}",
    ]);
}

it('gives a new screenshot artifact no token', function (): void {
    $task = YakTask::factory()->create(['source' => 'manual']);

    expect(screenshotFor($task, 'a.png')->public_token)->toBeNull();
});

it('issues a token to every screenshot a new body embeds and links them permanently', function (): void {
    $task = YakTask::factory()->success()->create(['source' => 'manual', 'result_summary' => 'Done.']);
    $first = screenshotFor($task, 'a.png');
    $second = screenshotFor($task, 'b.png');

    $body = app(PullRequestBodyBuilder::class)->build($task);

    expect($first->refresh()->public_token)->not->toBeNull()
        ->and($second->refresh()->public_token)->not->toBeNull()
        ->and($body)->toContain($first->publicUrl())
        ->toContain($second->publicUrl())
        ->not->toContain('signature=');
});

it('issues tokens to the screenshots a follow-up refresh embeds', function (): void {
    $root = YakTask::factory()->success()->create(['source' => 'manual']);
    $followUp = YakTask::factory()->success()->create(['source' => 'manual', 'parent_task_id' => $root->id]);
    $shot = screenshotFor($followUp, 'c.png');

    $block = app(PullRequestBodyBuilder::class)->mediaBlocks($followUp)['screenshots'];

    expect($shot->refresh()->public_token)->not->toBeNull()
        ->and($block)->toContain($shot->publicUrl())->not->toContain('signature=');
});

it('revokes screenshot tokens of the whole chain when the outcome is recorded', function (bool $merged): void {
    $url = 'https://github.com/acme/widgets/pull/9';
    $root = YakTask::factory()->success()->create(['source' => 'manual', 'pr_url' => $url, 'pr_number' => 9]);
    $followUp = YakTask::factory()->success()->create(['source' => 'manual', 'parent_task_id' => $root->id, 'pr_url' => $url, 'pr_number' => 9]);
    $rootShot = screenshotFor($root, 'a.png');
    $followUpShot = screenshotFor($followUp, 'b.png');
    $rootShot->issuePublicToken();
    $followUpShot->issuePublicToken();
    $oldUrl = $rootShot->publicUrl();
    $prImage = Artifact::factory()->create(['yak_task_id' => $root->id, 'type' => 'screenshot', 'role' => 'pr-image', 'filename' => 'i.png', 'disk_path' => "{$root->id}/i.png"]);
    Storage::disk('artifacts')->put("{$root->id}/i.png", 'png-bytes');
    $this->get($oldUrl)->assertOk();

    app(RecordPullRequestOutcome::class)->record($url, merged: $merged);

    expect($rootShot->refresh()->public_token)->toBeNull()
        ->and($followUpShot->refresh()->public_token)->toBeNull()
        ->and($prImage->refresh()->public_token)->not->toBeNull();
    $this->get($oldUrl)->assertNotFound();
    $this->get($prImage->publicUrl())->assertOk();
})->with([[true], [false]]);

it('issues a different token when the body is built again after a revoke', function (): void {
    $url = 'https://github.com/acme/widgets/pull/9';
    $task = YakTask::factory()->success()->create(['source' => 'manual', 'pr_url' => $url, 'pr_number' => 9]);
    $shot = screenshotFor($task, 'a.png');
    app(PullRequestBodyBuilder::class)->mediaBlocks($task)['screenshots'];
    $oldToken = $shot->refresh()->public_token;

    app(RecordPullRequestOutcome::class)->record($url, merged: false);
    app(PullRequestBodyBuilder::class)->mediaBlocks($task)['screenshots'];

    expect($shot->refresh()->public_token)->not->toBeNull()->not->toBe($oldToken);
});

it('serves a screenshot while the conversation has an open pull request, with no-store caching', function (): void {
    $root = YakTask::factory()->success()->create(['source' => 'manual', 'pr_url' => null]);
    YakTask::factory()->success()->create(['source' => 'manual', 'parent_task_id' => $root->id, 'pr_url' => 'https://github.com/acme/web/pull/1']);
    $shot = screenshotFor($root, 'a.png');
    $shot->issuePublicToken();

    $this->get($shot->publicUrl())->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('404s a screenshot whose task never got a pull request', function (): void {
    $task = YakTask::factory()->success()->create(['source' => 'manual', 'pr_url' => null]);
    $shot = screenshotFor($task, 'a.png');
    $shot->issuePublicToken();

    $this->get($shot->publicUrl())->assertNotFound();
});

it('404s a screenshot of a merged or closed pull request even when the token is still set', function (string $column): void {
    $task = YakTask::factory()->success()->create(['source' => 'manual', 'pr_url' => 'https://github.com/acme/web/pull/1', $column => now()]);
    $shot = screenshotFor($task, 'a.png');
    $shot->issuePublicToken();

    $this->get($shot->publicUrl())->assertNotFound();
})->with(['pr_merged_at', 'pr_closed_at']);

it('keeps the long public caching for a pr-image', function (): void {
    $task = YakTask::factory()->success()->create(['source' => 'manual']);
    Storage::disk('artifacts')->put("{$task->id}/i.png", 'png-bytes');
    $image = Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'pr-image', 'filename' => 'i.png', 'disk_path' => "{$task->id}/i.png"]);

    $this->get($image->publicUrl())->assertOk()->assertHeader('Cache-Control', 'max-age=31536000, public');
});

it('revokes screenshots of a follow-up of a follow-up and of a task without a pull request url, and twice', function (): void {
    $url = 'https://github.com/acme/web/pull/9';
    $root = YakTask::factory()->success()->create(['source' => 'manual', 'pr_url' => $url]);
    $child = YakTask::factory()->success()->create(['source' => 'manual', 'parent_task_id' => $root->id, 'pr_url' => null]);
    $grandchild = YakTask::factory()->success()->create(['source' => 'manual', 'parent_task_id' => $child->id, 'pr_url' => null]);
    $childShot = screenshotFor($child, 'b.png');
    $grandchildShot = screenshotFor($grandchild, 'c.png');
    $childShot->issuePublicToken();
    $grandchildShot->issuePublicToken();

    app(RecordPullRequestOutcome::class)->record($url, merged: true);
    app(RecordPullRequestOutcome::class)->record($url, merged: true);

    expect($childShot->refresh()->public_token)->toBeNull()
        ->and($grandchildShot->refresh()->public_token)->toBeNull();
});

it('leaves the screenshot token of another open pull request alone', function (): void {
    $closing = YakTask::factory()->success()->create(['source' => 'manual', 'pr_url' => 'https://github.com/acme/web/pull/1']);
    $other = YakTask::factory()->success()->create(['source' => 'manual', 'pr_url' => 'https://github.com/acme/web/pull/2']);
    $otherShot = screenshotFor($other, 'o.png');
    $otherShot->issuePublicToken();

    app(RecordPullRequestOutcome::class)->record($closing->pr_url, merged: true);

    expect($otherShot->refresh()->public_token)->not->toBeNull();
    $this->get($otherShot->publicUrl())->assertOk();
});
