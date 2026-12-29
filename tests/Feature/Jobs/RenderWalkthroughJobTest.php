<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\WalkthroughTimeline;
use App\Enums\ThreadSandboxState;
use App\Enums\TurnState;
use App\Http\Resources\ThreadWalkthroughData;
use App\Jobs\RenderWalkthroughJob;
use App\Jobs\SendNotificationJob;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\ThreadWalkthrough;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\Mp4ChapterWriter;
use App\Services\PreviewGifGenerator;
use App\Services\PullRequestBodyUpdater;
use App\Services\PullRequestDescription\DescriptionImages;
use App\Services\PullRequestDescription\ImageRenderer;
use App\Services\RenderQaCheck;
use App\Services\RenderQaFailure;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use App\Services\VideoRenderer;
use App\Services\VideoThumbnailer;
use App\Services\WalkthroughPrSection;
use App\Support\Tasks\VideoRenderStatus;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\FakeImageRenderer;

beforeEach(function (): void {
    Storage::fake('artifacts');
    config()->set('yak.channels.github.installation_id', 77);
    $this->stills = new FakeImageRenderer;
    app()->instance(ImageRenderer::class, $this->stills);
});

/** @param array<int, array{shotId: string, width: float}> $captionOverflow */
function mediaTimeline(array $captionOverflow = []): WalkthroughTimeline
{
    return new WalkthroughTimeline(
        fps: 30,
        width: 1440,
        height: 900,
        durationSeconds: 60.0,
        durationInFrames: 1800,
        blocks: [
            ['kind' => 'title', 'id' => 'title', 'startSeconds' => 0.0, 'durationSeconds' => 1.5],
            ['kind' => 'shot', 'id' => 'a', 'startSeconds' => 1.5, 'durationSeconds' => 20.0],
            ['kind' => 'shot', 'id' => 'b', 'startSeconds' => 21.5, 'durationSeconds' => 20.0],
        ],
        chapters: [
            ['title' => 'Setting up', 'startSeconds' => 1.5, 'shots' => []],
            ['title' => 'The fix', 'startSeconds' => 21.5, 'shots' => []],
        ],
        captionOverflow: $captionOverflow,
    );
}

/** A task with a script, a manifest and two shot clips on the fake disk; `$say` adds a spoken line. */
function mediaWalkthroughTask(bool $withManifest = true, ?string $say = null): YakTask
{
    Repository::query()->firstOrCreate(['slug' => 'acme/web'], Repository::factory()->make(['slug' => 'acme/web'])->getAttributes());
    $task = YakTask::factory()->success()->create([
        'thread_id' => Thread::factory()->create()->id,
        'repo' => 'acme/web',
        'pr_url' => 'https://github.com/acme/web/pull/42',
    ]);
    $files = [
        'script.json' => ['file', 'script', json_encode(['version' => 3, 'shots' => $say === null ? [] : [['id' => 'intro', 'say' => $say]]])],
        'manifest.json' => ['file', 'manifest', '{"version":3,"shots":[]}'],
        'shots/a.webm' => ['video', 'shot', 'clip-a'],
        'shots/b.webm' => ['video', 'shot', 'clip-b'],
    ];

    foreach ($files as $path => [$type, $role, $contents]) {
        if ($role === 'manifest' && ! $withManifest) {
            continue;
        }

        Storage::disk('artifacts')->put("{$task->id}/{$path}", $contents);
        Artifact::factory()->for($task, 'task')->create(['type' => $type, 'role' => $role, 'filename' => basename($path), 'disk_path' => "{$task->id}/{$path}"]);
    }

    return $task;
}

/**
 * Fakes every render step as succeeding; returns what the renderer was given. `$render` runs in place of the
 * render, before the cut is written.
 */
function mediaFakeRenderPipeline(?WalkthroughTimeline $timeline = null, bool $isGifFailing = false, ?Throwable $qaFailure = null, ?Closure $render = null): object
{
    $given = (object) ['origin' => 'not rendered'];
    $write = function (string $path, string $bytes): string {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, $bytes);

        return $path;
    };

    $renderer = test()->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->andReturn($timeline ?? mediaTimeline());
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);
    $renderer->shouldReceive('renderWalkthrough')->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $voiceover, array $theme, ?string $origin, string $output) use ($given, $write, $render): string {
            $given->origin = $origin;
            $given->voiceover = array_keys($voiceover ?? []);

            if ($render !== null) {
                $render($script, $manifest, $clips);
            }

            return $write($output, 'mp4-bytes');
        }
    );

    $qa = test()->mock(RenderQaCheck::class)->shouldReceive('assertPasses');

    if ($qaFailure !== null) {
        $qa->andThrow($qaFailure);
    }

    $gif = test()->mock(PreviewGifGenerator::class)->shouldReceive('generate');
    $isGifFailing
        ? $gif->andThrow(new RuntimeException('gifski exploded'))
        : $gif->andReturnUsing(fn (string $mp4, string $output): string => $write($output, 'gif-bytes'));

    test()->mock(VideoThumbnailer::class)->shouldReceive('generate')->andReturnUsing(fn (string $video, string $output): string => $write($output, 'jpg-bytes'));
    test()->mock(Mp4ChapterWriter::class)->shouldReceive('write')->atMost()->once()->andReturnUsing(function () use ($given): void {
        $given->hasChapters = true;
    });

    return $given;
}

function mediaRenderWalkthrough(YakTask $task): void
{
    app()->call([new RenderWalkthroughJob($task->id), 'handle']);
}

/** Fakes GitHub with one pull request; `body` holds the last patch. */
function mediaWalkthroughGitHub(): object
{
    $captured = (object) ['body' => null];
    $github = test()->mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['body' => "## Yak Automated PR\n\nSummary."]);
    $github->shouldReceive('updatePullRequest')->andReturnUsing(function (int $installation, string $repo, int $number, array $data) use ($captured): array {
        $captured->body = (string) $data['body'];

        return [];
    });

    return $captured;
}

function mediaMetric(YakTask $task): VideoMetric
{
    return VideoMetric::where('yak_task_id', $task->id)->sole();
}

it('renders, gates and publishes the walkthrough', function (): void {
    $task = mediaWalkthroughTask();
    $given = mediaFakeRenderPipeline();
    $captured = mediaWalkthroughGitHub();

    mediaRenderWalkthrough($task);

    expect($given->hasChapters)->toBeTrue();
    foreach (['cut', 'thumbnail', 'preview', 'chapters'] as $role) {
        expect($task->artifacts()->role($role)->count())->toBe(1);
    }
    expect(json_decode(Storage::disk('artifacts')->get("{$task->id}/chapters.json"), true))->toBe(mediaTimeline()->chapters)
        ->and(mediaMetric($task)->status)->toBe(VideoMetric::STATUS_RENDERED)
        ->and(mediaMetric($task)->output_bytes)->toBe(9)
        ->and(mediaMetric($task)->duration_seconds)->toBe(60.0)
        // No ElevenLabs key: captions only.
        ->and(mediaMetric($task)->tts_characters)->toBeNull()
        ->and($captured->body)->toContain(
            WalkthroughPrSection::MARKER_START,
            '![Walkthrough, 1:00](' . app(DescriptionImages::class)->existingPoster($task)['light'] . ')',
            route('walkthroughs.show', $task) . ')',
        );
});

it('draws the poster after the cut when the pull request is not open yet', function (): void {
    $task = mediaWalkthroughTask();
    $task->update(['pr_url' => null]);
    $this->mock(GitHubAppService::class)->shouldNotReceive('updatePullRequest');
    mediaFakeRenderPipeline(isGifFailing: true);

    mediaRenderWalkthrough($task);

    expect($this->stills->rendered)->toBe(['PrPoster'])
        ->and(app(DescriptionImages::class)->existingPoster($task->fresh()))->not->toBeNull();
});

it('publishes the cut with the poster when the preview gif fails', function (): void {
    $task = mediaWalkthroughTask();
    mediaFakeRenderPipeline(isGifFailing: true);
    $captured = mediaWalkthroughGitHub();

    mediaRenderWalkthrough($task);

    expect($task->artifacts()->cut()->count())->toBe(1)
        ->and($task->artifacts()->preview()->count())->toBe(0)
        ->and(mediaMetric($task)->status)->toBe(VideoMetric::STATUS_RENDERED)
        ->and($captured->body)->toContain('![Walkthrough, 1:00](')->not->toContain('![walkthrough preview]');
});

it('rejects a caption overflow before spending a render, keeping the chapters', function (): void {
    $task = mediaWalkthroughTask();
    $given = mediaFakeRenderPipeline(mediaTimeline([['shotId' => 'b', 'width' => 980.0]]));
    $this->mock(RenderQaCheck::class)->shouldNotReceive('assertPasses');

    expect(fn () => mediaRenderWalkthrough($task))->toThrow(RenderQaFailure::class);

    expect($given->origin)->toBe('not rendered')
        ->and(mediaMetric($task)->status)->toBe(VideoMetric::STATUS_FAILED)
        ->and(mediaMetric($task)->error)->toContain('caption too long for its box: b')
        ->and($task->artifacts()->role('shot')->count())->toBe(2)
        ->and($task->artifacts()->role('chapters')->count())->toBe(1)
        ->and($task->artifacts()->cut()->count())->toBe(0);
});

it('keeps a cut that fails QA out of the artifacts', function (): void {
    $task = mediaWalkthroughTask();
    mediaFakeRenderPipeline(qaFailure: new RenderQaFailure('shots a and b render identical frames'));

    expect(fn () => mediaRenderWalkthrough($task))->toThrow(RenderQaFailure::class);

    expect($task->artifacts()->cut()->count())->toBe(0)
        ->and(mediaMetric($task)->status)->toBe(VideoMetric::STATUS_FAILED)
        ->and(mediaMetric($task)->error)->toContain('render identical frames');
});

it('does nothing when the manifest artifact is gone', function (): void {
    $task = mediaWalkthroughTask(withManifest: false);
    $this->mock(VideoRenderer::class)->shouldNotReceive('timeline');

    mediaRenderWalkthrough($task);

    expect($task->artifacts()->cut()->count())->toBe(0)
        ->and($task->artifacts()->role('chapters')->count())->toBe(0)
        ->and(VideoMetric::where('yak_task_id', $task->id)->count())->toBe(0);
});

it('keeps the end of a long render error, where the cause is', function (): void {
    $task = mediaWalkthroughTask();
    mediaFakeRenderPipeline(render: fn () => throw new RuntimeException(str_repeat('Made 21 network requests to load fonts. ', 100) . 'THE REAL CAUSE'));

    expect(fn () => mediaRenderWalkthrough($task))->toThrow(RuntimeException::class);

    expect(mediaMetric($task)->error)->toEndWith('THE REAL CAUSE')
        ->and(mb_strlen((string) mediaMetric($task)->error))->toBe(2000);
});

it('records the failure, notifies with the cause and empties the pull request section when the job fails for good', function (): void {
    Bus::fake();
    $task = mediaWalkthroughTask();
    $captured = mediaWalkthroughGitHub();

    // A killed worker saves no metric of its own.
    (new RenderWalkthroughJob($task->id))->failed(new RuntimeException(str_repeat('Made 21 network requests to load fonts. ', 100) . 'Can only download URLs starting with http://'));

    Bus::assertDispatched(SendNotificationJob::class, fn (SendNotificationJob $job): bool => str_contains($job->message, 'Can only download URLs starting with http://'));
    expect(VideoRenderStatus::for($task)->state)->toBe(VideoRenderStatus::Failed)
        ->and(mediaMetric($task)->status)->toBe(VideoMetric::STATUS_FAILED)
        ->and($captured->body)->toContain(WalkthroughPrSection::unavailable())->not->toContain('Can only download');
});

it('writes no second failed metric when the last attempt recorded its error', function (): void {
    Bus::fake();
    $task = mediaWalkthroughTask();
    mediaWalkthroughGitHub();
    VideoMetric::create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_FAILED, 'render_ms' => 10, 'error' => 'remotion exited 1']);

    (new RenderWalkthroughJob($task->id))->failed(new RuntimeException('remotion exited 1'));

    expect(mediaMetric($task)->render_ms)->toBe(10);
});

it('generates the voiceover before rendering when the task has none', function (): void {
    config()->set('yak.video.elevenlabs.api_key', 'test-key');
    Http::fake(['api.elevenlabs.io/*' => Http::response('mp3-bytes')]);
    $task = mediaWalkthroughTask(say: 'Welcome to the walkthrough.');
    $task->update(['pr_url' => null]);
    $given = mediaFakeRenderPipeline();

    mediaRenderWalkthrough($task);

    expect($task->artifacts()->role('voiceover')->count())->toBe(1)
        ->and($given->voiceover)->toBe(['intro'])
        ->and(mediaMetric($task)->tts_characters)->toBe(strlen('Welcome to the walkthrough.'));
});

it('asks for no voiceover when the task already has one', function (): void {
    config()->set('yak.video.elevenlabs.api_key', 'test-key');
    $task = mediaWalkthroughTask(say: 'Welcome to the walkthrough.');
    $task->update(['pr_url' => null]);
    Storage::disk('artifacts')->put("{$task->id}/vo/intro.mp3", 'existing-mp3-bytes');
    Artifact::factory()->for($task, 'task')->create(['type' => 'file', 'role' => 'voiceover', 'filename' => 'intro.mp3', 'disk_path' => "{$task->id}/vo/intro.mp3"]);
    mediaFakeRenderPipeline();

    mediaRenderWalkthrough($task);

    Http::assertNothingSent();
    expect($task->artifacts()->role('voiceover')->count())->toBe(1);
});

it('renders with captions only when voiceover generation fails', function (): void {
    config()->set('yak.video.elevenlabs.api_key', 'test-key');
    Http::fake(['api.elevenlabs.io/*' => Http::response('no', 500)]);
    $task = mediaWalkthroughTask(say: 'Welcome to the walkthrough.');
    $task->update(['pr_url' => null]);
    mediaFakeRenderPipeline();

    mediaRenderWalkthrough($task);

    expect($task->artifacts()->role('voiceover')->count())->toBe(0)
        ->and($task->artifacts()->cut()->count())->toBe(1)
        ->and(mediaMetric($task)->status)->toBe(VideoMetric::STATUS_RENDERED)
        ->and(mediaMetric($task)->tts_characters)->toBeNull();
});

it('passes the public site URL from .yak/config.yml to the renderer', function (): void {
    fakeYakFiles(['config.yml' => "version: 1\nwalkthrough:\n  public_site_url: https://file.example.com\n"]);
    Repository::factory()->create(['slug' => 'acme/web', 'public_site_url' => 'https://stored.example.com']);
    $task = mediaWalkthroughTask();
    $task->update(['pr_url' => null]);
    $given = mediaFakeRenderPipeline();

    mediaRenderWalkthrough($task);

    expect($given->origin)->toBe('https://file.example.com');
});

/** Collects a walkthrough of screenshots only, as a recording whose filming was skipped leaves it. */
function mediaCollectScreenshotsOnly(YakTask $task, string $source): void
{
    $thread = $task->thread;
    $thread->update(['walkthrough_filming_skipped_at' => now()]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'completed', 'text' => 'Record', 'intent' => 'record_walkthrough']);
    File::ensureDirectoryExists("{$source}/.yak-artifacts/screenshots");
    File::put("{$source}/.yak-artifacts/screenshots/new.png", 'png');

    // Runs its commands in a local folder instead of /workspace.
    app()->instance(SandboxManager::class, new class($source) extends FakeSandboxManager
    {
        public function __construct(private readonly string $folder) {}

        public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
        {
            return Process::run(str_replace('/workspace', $this->folder, $command));
        }
    });

    app(ThreadArtifacts::class)->collect($thread, $run);
}

it('gives a video that is ready late to the walkthrough it was filmed for', function (bool $isRunning): void {
    Queue::fake();
    $task = mediaWalkthroughTask();
    $task->thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    $first = ThreadWalkthrough::factory()->create(['thread_id' => $task->thread_id, 'yak_task_id' => $task->id, 'number' => 1, 'anchor_sequence' => 1]);
    $this->mock(PullRequestBodyUpdater::class)->shouldNotReceive('setWalkthroughMedia');
    $source = sys_get_temp_dir() . '/yak-late-' . Str::random(12);
    $isRendered = false;
    mediaFakeRenderPipeline(render: function (string $script, string $manifest, array $clips) use ($task, $source, $isRunning, &$isRendered): void {
        if ($isRunning) {
            mediaCollectScreenshotsOnly($task, $source);
        } else {
            expect(json_decode(File::get($manifest), true))->toHaveKey('version', 3);
        }

        expect(File::exists($script))->toBeTrue()->and($clips)->toHaveCount(2)->and(File::exists($clips['a']))->toBeTrue();
        $isRendered = true;
    });

    if (! $isRunning) {
        mediaCollectScreenshotsOnly($task, $source);
    }

    mediaRenderWalkthrough($task);
    File::deleteDirectory($source);

    $thread = $task->thread->refresh();
    $earlier = ThreadWalkthroughData::earlier($thread);
    expect($isRendered)->toBeTrue()
        ->and($earlier)->toHaveCount(1)
        ->and($earlier[0])->toMatchArray(['number' => $first->number])
        ->and($earlier[0]['video'])->toMatchArray(['durationSeconds' => 60.0, 'chapters' => [['title' => 'Setting up', 'startSeconds' => 1.5], ['title' => 'The fix', 'startSeconds' => 21.5]]])
        ->and(Storage::disk('artifacts')->get("{$task->id}/walkthroughs/1/walkthrough.mp4"))->toBe('mp4-bytes')
        ->and(ThreadWalkthroughData::for($thread))->toMatchArray(['number' => 2, 'video' => null, 'isRendering' => false, 'isRenderFailed' => false])
        ->and($task->artifacts()->whereNull('thread_walkthrough_id')->pluck('role')->all())->toBe(['screenshot']);
})->with(['the render waits' => false, 'the render runs' => true]);
