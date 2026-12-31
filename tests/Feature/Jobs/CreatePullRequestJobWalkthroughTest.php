<?php

use App\Models\Artifact;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestDescription\ImageRenderer;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\WalkthroughPrSection;
use Illuminate\Support\Str;
use Tests\Support\FakeImageRenderer;

// The body of a new pull request is built without any GitHub call, so these tests read the builder.

beforeEach(function (): void {
    config()->set('yak.channels.github.app_bot_login_override', 'yak-bot');
    Repository::factory()->create(['slug' => 'acme/web']);
});

/** @param array<string, mixed> $attributes */
function mediaBodyTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create(['repo' => 'acme/web', 'thread_id' => Thread::factory()->create()->id, ...$attributes]);
}

function mediaBodyArtifact(YakTask $task, string $role, string $filename, ?string $caption = null): Artifact
{
    $type = ['cut' => 'video_cut', 'script' => 'script', 'manifest' => 'manifest', 'pr-image' => 'image'][$role] ?? 'screenshot';

    return Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => $type, 'role' => $role, 'filename' => $filename, 'disk_path' => "{$task->id}/{$filename}", 'caption' => $caption]);
}

function mediaBuildBody(YakTask $task): string
{
    return app(PullRequestBodyBuilder::class)->build($task);
}

function mediaBlock(string $body, string $name): string
{
    return Str::between($body, PullRequestBodySections::startMarker($name), PullRequestBodySections::endMarker($name));
}

it('writes empty media blocks when nothing was captured', function (): void {
    expect(mediaBuildBody(mediaBodyTask()))
        ->toContain("<!-- /yak:description -->\n\n<!-- yak:walkthrough -->\n\n<!-- /yak:walkthrough -->", "<!-- yak:screenshots -->\n\n<!-- /yak:screenshots -->")
        ->not->toContain('rendering');
});

it('keeps the rendering line in the walkthrough block while the rows hold only screenshots', function (): void {
    $task = mediaBodyTask();
    mediaBodyArtifact($task, 'script', 'script.json');
    mediaBodyArtifact($task, 'manifest', 'manifest.json');
    mediaBodyArtifact($task, 'screenshot', 's1.png');
    mediaBodyArtifact($task, 'screenshot', 's2.png');

    $body = mediaBuildBody($task);

    expect($body)->toContain(WalkthroughPrSection::pending())
        ->and(mediaBlock($body, 'screenshots'))->not->toContain('Walkthrough, ')
        ->and(substr_count(mediaBlock($body, 'screenshots'), '<img'))->toBe(2);
});

it('wraps every owned section in markers, in reading order', function (): void {
    $task = mediaBodyTask(['result_summary' => "## Summary\n\nAdds export.\n\n## What to check\n\n- the cache key\n\n## Changes\n\n- `A.php`: export"]);
    mediaBodyArtifact($task, 'cut', 'walkthrough.mp4');
    mediaBodyArtifact($task, 'screenshot', 'a.png', 'Export page');

    $body = mediaBuildBody($task);
    preg_match_all('/<!-- yak:(\w+) -->/', $body, $names);

    expect($names[1])->toBe(['header', 'description', 'walkthrough', 'screenshots', 'risk', 'notes', 'changes', 'siblings', 'closing'])
        ->and($body)->toContain("<!-- yak:description -->\nAdds export.\n<!-- /yak:description -->", 'title="Export page"');
});

it('links the thumbnail to the player and leaves out the gif, the chapter line and the heading', function (): void {
    $task = mediaBodyTask();
    mediaBodyArtifact($task, 'cut', 'walkthrough.mp4');
    mediaBodyArtifact($task, 'preview', 'walkthrough-preview.gif');
    $thumbnail = mediaBodyArtifact($task, 'thumbnail', 'walkthrough.jpg');

    expect(mediaBuildBody($task))
        ->toContain('<a href="' . route('walkthroughs.show', $task) . "\"><img src=\"{$thumbnail->publicUrl()}\" alt=\"Walkthrough, 0:00\" width=\"480\" align=\"top\"></a>")
        ->not->toContain('walkthrough preview')
        ->not->toContain('walkthrough-preview.gif')
        ->not->toContain('### Video walkthrough')
        ->not->toContain('Watch the full walkthrough');
});

it('lays the poster and three screenshots out in two rows and leaves the walkthrough block empty', function (): void {
    $task = mediaBodyTask();
    mediaBodyArtifact($task, 'cut', 'walkthrough.mp4');
    mediaBodyArtifact($task, 'thumbnail', 'walkthrough.jpg');
    mediaBodyArtifact($task, 'screenshot', 's1.png', 'The "export" <page>');
    mediaBodyArtifact($task, 'screenshot', 's2.png');
    mediaBodyArtifact($task, 'screenshot', 's3.png');

    $body = mediaBuildBody($task);
    $rows = explode("\n\n", trim(mediaBlock($body, 'screenshots')));

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toStartWith('<a href="' . route('walkthroughs.show', $task) . '"><img')
        ->toContain('alt="The &quot;export&quot; &lt;page&gt;" title="The &quot;export&quot; &lt;page&gt;"')
        ->and(substr_count($rows[0], '&emsp;'))->toBe(1)
        ->and(substr_count($rows[1], '<img'))->toBe(2)
        ->and(substr_count($rows[1], '&emsp;'))->toBe(1)
        ->and($body)->not->toContain('<details>')
        ->and(trim(mediaBlock($body, 'walkthrough')))->toBe('');
});

it('puts the fifth of five screenshots alone in a third row', function (): void {
    $task = mediaBodyTask();
    foreach (range(1, 5) as $number) {
        mediaBodyArtifact($task, 'screenshot', "s{$number}.png");
    }

    $rows = explode("\n\n", trim(mediaBlock(mediaBuildBody($task), 'screenshots')));

    expect($rows)->toHaveCount(3)
        ->and(substr_count($rows[2], '<img'))->toBe(1)
        ->and($rows[2])->not->toContain('&emsp;');
});

it('links the walkthrough in text when there is no image and no thread', function (): void {
    $task = mediaBodyTask(['thread_id' => null]);
    mediaBodyArtifact($task, 'cut', 'walkthrough.mp4');

    expect(mediaBuildBody($task))->toContain('[Watch the walkthrough (0:00)](' . route('walkthroughs.show', $task) . ')');
});

it('takes the walkthrough and the screenshots from the older task of the chain', function (): void {
    $root = mediaBodyTask();
    mediaBodyArtifact($root, 'cut', 'walkthrough.mp4');
    $thumbnail = mediaBodyArtifact($root, 'thumbnail', 'walkthrough.jpg');
    mediaBodyArtifact($root, 'screenshot', 'a.png', 'First shot');
    mediaBodyArtifact($root, 'screenshot', 'b.png', 'Second shot');
    $followUp = mediaBodyTask(['thread_id' => $root->thread_id, 'parent_task_id' => $root->id, 'created_at' => now()->addMinute()]);

    expect(mediaBuildBody($followUp))->toContain(
        '<a href="' . route('walkthroughs.show', $root) . "\"><img src=\"{$thumbnail->publicUrl()}\" alt=\"Walkthrough, 0:00\" width=\"480\" align=\"top\"></a>&emsp;",
        'title="First shot"',
        'title="Second shot"',
    );
});

it('never renders while building a body: it uses a poster that exists, else the thumbnail', function (): void {
    $renderer = new FakeImageRenderer;
    app()->instance(ImageRenderer::class, $renderer);
    $task = mediaBodyTask();
    $cut = mediaBodyArtifact($task, 'cut', 'walkthrough.mp4');
    $thumbnail = mediaBodyArtifact($task, 'thumbnail', 'walkthrough.jpg');

    expect(mediaBuildBody($task))->toContain('alt="Walkthrough, 0:00"', $thumbnail->publicUrl());

    $poster = mediaBodyArtifact($task, 'pr-image', "poster-light-cut{$cut->id}.png");

    expect(mediaBuildBody($task))->toContain($poster->publicUrl())->not->toContain($thumbnail->publicUrl())
        ->and($renderer->rendered)->toBe([]);
});
