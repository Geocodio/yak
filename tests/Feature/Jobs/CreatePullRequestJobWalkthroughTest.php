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

/**
 * The body of a new pull request is built without any GitHub call, so the
 * assertions reach the builder directly.
 */
function walkthroughNewPrBody(YakTask $task): string
{
    config()->set('yak.channels.github.app_bot_login_override', 'yak-bot');

    return app(PullRequestBodyBuilder::class)->build($task);
}

function walkthroughBodyTask(array $attributes = []): YakTask
{
    $task = YakTask::factory()->make($attributes);
    Repository::factory()->create(['slug' => $task->repo]);

    return YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id, ...$attributes, 'repo' => $task->repo]);
}

it('writes the rendering placeholder when a capture is waiting on its render', function (): void {
    $task = walkthroughBodyTask();
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'script', 'role' => 'script', 'filename' => 'script.json', 'disk_path' => "{$task->id}/script.json", 'size_bytes' => 1]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'manifest', 'role' => 'manifest', 'filename' => 'manifest.json', 'disk_path' => "{$task->id}/manifest.json", 'size_bytes' => 1]);

    expect(walkthroughNewPrBody($task))->toContain(WalkthroughPrSection::pending());
});

it('writes an empty walkthrough block after the description when nothing was captured', function (): void {
    $body = walkthroughNewPrBody(walkthroughBodyTask());

    expect($body)->toContain("<!-- /yak:description -->\n\n<!-- yak:walkthrough -->\n\n<!-- /yak:walkthrough -->")
        ->not->toContain('rendering');
});

it('links the thumbnail to the walkthrough player and drops the gif, the chapter line and the heading', function (): void {
    $task = walkthroughBodyTask();
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 1]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'preview', 'filename' => 'walkthrough-preview.gif', 'disk_path' => "{$task->id}/walkthrough-preview.gif", 'size_bytes' => 1]);
    $thumbnail = Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'thumbnail', 'filename' => 'walkthrough.jpg', 'disk_path' => "{$task->id}/walkthrough.jpg", 'size_bytes' => 1]);

    $body = walkthroughNewPrBody($task);

    expect($body)
        ->toContain('<a href="' . route('walkthroughs.show', $task) . "\"><img src=\"{$thumbnail->publicUrl()}\" alt=\"Walkthrough, 0:00\" width=\"480\" align=\"top\"></a>")
        ->not->toContain('walkthrough preview')
        ->not->toContain('### Video walkthrough')
        ->not->toContain('Watch the full walkthrough');
});

it('wraps every owned section in markers, in reading order', function (): void {
    $task = walkthroughBodyTask(['result_summary' => "## Summary\n\nAdds export.\n\n## What to check\n\n- the cache key\n\n## Changes\n\n- `A.php`: export"]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 1]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'a.png', 'disk_path' => "{$task->id}/screenshots/a.png", 'size_bytes' => 1, 'caption' => 'Export page']);

    $body = walkthroughNewPrBody($task);
    $positions = array_map(
        fn (string $name): int|false => strpos($body, PullRequestBodySections::startMarker($name)),
        ['header', 'description', 'walkthrough', 'screenshots', 'risk', 'notes', 'changes', 'siblings', 'closing'],
    );

    expect($positions)->each->not->toBeFalse()
        ->and($positions)->toBe(collect($positions)->sort()->values()->all())
        ->and($body)->toContain("<!-- yak:description -->\nAdds export.\n<!-- /yak:description -->")
        ->toContain('title="Export page"');
});

it('writes an empty screenshots block when there is no media, so a later write can fill it', function (): void {
    expect(walkthroughNewPrBody(walkthroughBodyTask()))->toContain("<!-- yak:screenshots -->\n\n<!-- /yak:screenshots -->");
});

function walkthroughMediaTask(int $screenshotCount, bool $hasCut): YakTask
{
    $task = walkthroughBodyTask();

    if ($hasCut) {
        Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 1]);
        Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'thumbnail', 'filename' => 'walkthrough.jpg', 'disk_path' => "{$task->id}/walkthrough.jpg", 'size_bytes' => 1]);
    }

    foreach (range(1, $screenshotCount) as $number) {
        Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => "s{$number}.png", 'disk_path' => "{$task->id}/screenshots/s{$number}.png", 'size_bytes' => 1, 'caption' => $number === 1 ? 'The "export" <page>' : null]);
    }

    return $task;
}

function walkthroughBlock(string $body, string $name): string
{
    return Str::between($body, PullRequestBodySections::startMarker($name), PullRequestBodySections::endMarker($name));
}

it('lays the poster and three screenshots out in two rows and leaves the walkthrough block empty', function (): void {
    $task = walkthroughMediaTask(3, hasCut: true);
    $body = walkthroughNewPrBody($task);
    $rows = explode("\n\n", trim(walkthroughBlock($body, 'screenshots')));

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toStartWith('<a href="' . route('walkthroughs.show', $task) . '"><img')
        ->and(substr_count($rows[0], '&emsp;'))->toBe(1)
        ->and($rows[0])->toContain('alt="The &quot;export&quot; &lt;page&gt;" title="The &quot;export&quot; &lt;page&gt;"')
        ->and(substr_count($rows[1], '<img'))->toBe(2)
        ->and(substr_count($rows[1], '&emsp;'))->toBe(1)
        ->and($body)->not->toContain('<details>')
        ->and(trim(walkthroughBlock($body, 'walkthrough')))->toBe('');
});

it('lays five screenshots out in three rows, the last with one tile', function (): void {
    $rows = explode("\n\n", trim(walkthroughBlock(walkthroughNewPrBody(walkthroughMediaTask(5, hasCut: false)), 'screenshots')));

    expect($rows)->toHaveCount(3)
        ->and(substr_count($rows[2], '<img'))->toBe(1)
        ->and($rows[2])->not->toContain('&emsp;');
});

it('links the player page when the task has no thread', function (): void {
    $task = YakTask::factory()->create(['thread_id' => null]);
    Repository::factory()->create(['slug' => $task->repo]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 1]);

    expect(walkthroughNewPrBody($task))->toContain('[Watch the walkthrough (0:00)](')->toContain(route('walkthroughs.show', $task) . ')');
});

it('takes the walkthrough and the screenshots from the newest task in the chain that has them', function (): void {
    $root = walkthroughBodyTask();
    Artifact::create(['yak_task_id' => $root->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$root->id}/walkthrough.mp4", 'size_bytes' => 1]);
    $thumbnail = Artifact::create(['yak_task_id' => $root->id, 'type' => 'screenshot', 'role' => 'thumbnail', 'filename' => 'walkthrough.jpg', 'disk_path' => "{$root->id}/walkthrough.jpg", 'size_bytes' => 1]);
    Artifact::create(['yak_task_id' => $root->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'a.png', 'disk_path' => "{$root->id}/screenshots/a.png", 'size_bytes' => 1, 'caption' => 'First shot']);
    Artifact::create(['yak_task_id' => $root->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'b.png', 'disk_path' => "{$root->id}/screenshots/b.png", 'size_bytes' => 1, 'caption' => 'Second shot']);
    $followUp = YakTask::factory()->create(['thread_id' => $root->thread_id, 'repo' => $root->repo, 'parent_task_id' => $root->id, 'created_at' => now()->addMinute()]);

    $body = walkthroughNewPrBody($followUp);

    expect($body)
        ->toContain('<a href="' . route('walkthroughs.show', $root) . "\"><img src=\"{$thumbnail->publicUrl()}\" alt=\"Walkthrough, 0:00\" width=\"480\" align=\"top\"></a>&emsp;")
        ->toContain('title="First shot"')
        ->toContain('title="Second shot"');
});

it('never renders while building a body: it uses a poster that exists, else the thumbnail', function (): void {
    $stills = new ArrayObject;
    app()->instance(ImageRenderer::class, new class($stills) extends ImageRenderer
    {
        public function __construct(private ArrayObject $stills)
        {
            parent::__construct(base_path('video'));
        }

        public function render(string $composition, array $props, array $stagedFiles = []): string
        {
            $this->stills->append($composition);

            throw new RuntimeException('building a body must not render');
        }
    });
    $task = walkthroughBodyTask();
    $cut = Artifact::create(['yak_task_id' => $task->id, 'type' => 'video_cut', 'role' => 'cut', 'filename' => 'walkthrough.mp4', 'disk_path' => "{$task->id}/walkthrough.mp4", 'size_bytes' => 1]);
    $thumbnail = Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'thumbnail', 'filename' => 'walkthrough.jpg', 'disk_path' => "{$task->id}/walkthrough.jpg", 'size_bytes' => 1]);

    expect(walkthroughNewPrBody($task))->toContain('alt="Walkthrough, 0:00"')->toContain($thumbnail->publicUrl());

    $poster = Artifact::create(['yak_task_id' => $task->id, 'type' => 'image', 'role' => 'pr-image', 'filename' => "poster-light-cut{$cut->id}.png", 'disk_path' => "{$task->id}/poster.png", 'size_bytes' => 1]);

    expect(walkthroughNewPrBody($task))->toContain($poster->publicUrl())->not->toContain($thumbnail->publicUrl())
        ->and($stills->getArrayCopy())->toBe([]);
});

it('keeps the rendering line in the walkthrough block while the rows hold only screenshots', function (): void {
    $task = walkthroughMediaTask(2, hasCut: false);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'script', 'role' => 'script', 'filename' => 'script.json', 'disk_path' => "{$task->id}/script.json", 'size_bytes' => 1]);
    Artifact::create(['yak_task_id' => $task->id, 'type' => 'manifest', 'role' => 'manifest', 'filename' => 'manifest.json', 'disk_path' => "{$task->id}/manifest.json", 'size_bytes' => 1]);
    $body = walkthroughNewPrBody($task);

    expect(walkthroughBlock($body, 'walkthrough'))->toContain('The walkthrough is rendering')
        ->and(walkthroughBlock($body, 'screenshots'))->not->toContain('Walkthrough, ')
        ->and(substr_count(walkthroughBlock($body, 'screenshots'), '<img'))->toBe(2);
});
