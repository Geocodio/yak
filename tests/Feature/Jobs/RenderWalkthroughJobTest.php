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
use App\Services\VoiceoverGenerator;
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

beforeEach(function (): void {
    Storage::fake('artifacts');
    config()->set('yak.channels.github.installation_id', 77);

    // The poster is a Remotion still; the fake writes a stand-in PNG and records each composition it drew.
    $this->stills = new ArrayObject;
    $stills = $this->stills;
    app()->instance(ImageRenderer::class, new class($stills) extends ImageRenderer
    {
        public function __construct(private ArrayObject $stills)
        {
            parent::__construct(base_path('video'));
        }

        public function render(string $composition, array $props, array $stagedFiles = []): string
        {
            $this->stills->append($composition);
            $path = (string) tempnam(sys_get_temp_dir(), 'still');
            file_put_contents($path, 'png-bytes');

            return $path;
        }
    });
});

/**
 * @param  array<int, array{shotId: string, width: float}>  $captionOverflow
 */
function walkthroughTimelineFixture(array $captionOverflow = [], float $durationSeconds = 60.0): WalkthroughTimeline
{
    return new WalkthroughTimeline(
        fps: 30,
        width: 1440,
        height: 900,
        durationSeconds: $durationSeconds,
        durationInFrames: (int) round($durationSeconds * 30),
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

/**
 * A task carrying the four artifact roles a v3 render reads: script,
 * manifest and two shot clips, all present on the fake disk.
 */
function walkthroughTaskFixture(bool $withManifest = true): YakTask
{
    Repository::query()->firstOrCreate(['slug' => 'acme/web'], Repository::factory()->make(['slug' => 'acme/web'])->getAttributes());
    $task = YakTask::factory()->success()->create([
        'thread_id' => Thread::factory()->create()->id,
        'repo' => 'acme/web',
        'pr_url' => 'https://github.com/acme/web/pull/42',
    ]);

    $disk = Storage::disk('artifacts');
    $disk->put("{$task->id}/script.json", json_encode(['version' => 3, 'shots' => []]));
    $disk->put("{$task->id}/shots/a.webm", 'clip-a');
    $disk->put("{$task->id}/shots/b.webm", 'clip-b');

    Artifact::factory()->for($task, 'task')->create([
        'type' => 'file', 'role' => 'script',
        'filename' => 'script.json', 'disk_path' => "{$task->id}/script.json",
    ]);

    if ($withManifest) {
        $disk->put("{$task->id}/manifest.json", json_encode(['version' => 3, 'shots' => []]));
        Artifact::factory()->for($task, 'task')->create([
            'type' => 'file', 'role' => 'manifest',
            'filename' => 'manifest.json', 'disk_path' => "{$task->id}/manifest.json",
        ]);
    }

    foreach (['a', 'b'] as $shot) {
        Artifact::factory()->for($task, 'task')->create([
            'type' => 'video', 'role' => 'shot',
            'filename' => "{$shot}.webm", 'disk_path' => "{$task->id}/shots/{$shot}.webm",
        ]);
    }

    return $task;
}

function runRenderWalkthroughJob(YakTask $task): void
{
    (new RenderWalkthroughJob($task->id))->handle(
        app(VideoRenderer::class),
        app(RenderQaCheck::class),
        app(PreviewGifGenerator::class),
        app(Mp4ChapterWriter::class),
        app(VoiceoverGenerator::class),
    );
}

/**
 * Mock GitHub so the PR body PATCH can be inspected. Returns a reference
 * that holds the patched body once the job publishes.
 *
 * @return array{body: string|null}
 */
function fakeGitHubPrBody(): object
{
    $captured = new stdClass;
    $captured->body = null;

    $github = test()->mock(GitHubAppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['body' => "## Yak Automated PR\n\nSummary."]);
    $github->shouldReceive('updatePullRequest')->andReturnUsing(
        function (int $installationId, string $repo, int $number, array $data) use ($captured): array {
            $captured->body = (string) $data['body'];

            return ['body' => $captured->body];
        }
    );

    return $captured;
}

it('renders, gates and publishes the walkthrough', function (): void {
    $task = walkthroughTaskFixture();
    $timeline = walkthroughTimelineFixture();
    $captured = fakeGitHubPrBody();

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn($timeline);
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $vo, array $theme, ?string $origin, string $output): string {
            File::ensureDirectoryExists(dirname($output));
            File::put($output, 'mp4-bytes');

            return $output;
        }
    );
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);

    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once();

    $this->mock(PreviewGifGenerator::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $mp4, string $output): string {
            File::put($output, 'gif-bytes');

            return $output;
        });

    $this->mock(VideoThumbnailer::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $video, string $output): string {
            File::put($output, 'jpg-bytes');

            return $output;
        });

    $this->mock(Mp4ChapterWriter::class)->shouldReceive('write')->once();

    runRenderWalkthroughJob($task);

    expect(Artifact::where('yak_task_id', $task->id)->cut()->count())->toBe(1)
        ->and(Artifact::where('yak_task_id', $task->id)->thumbnail()->count())->toBe(1)
        ->and(Artifact::where('yak_task_id', $task->id)->preview()->count())->toBe(1)
        ->and(Artifact::where('yak_task_id', $task->id)->role('chapters')->count())->toBe(1);

    expect(json_decode(Storage::disk('artifacts')->get("{$task->id}/chapters.json"), true))
        ->toBe($timeline->chapters);

    $metric = VideoMetric::where('yak_task_id', $task->id)->sole();
    expect($metric->status)->toBe(VideoMetric::STATUS_RENDERED)
        ->and($metric->output_bytes)->toBeGreaterThan(0)
        ->and($metric->duration_seconds)->toBe(60.0);

    expect($captured->body)->toContain(WalkthroughPrSection::MARKER_START)
        ->and($captured->body)->toContain('![Walkthrough, 1:00](' . app(DescriptionImages::class)->existingPoster($task)['light'] . ')')
        ->and($captured->body)->toContain(route('walkthroughs.show', $task) . ')');
});

it('draws the poster after the cut when the pull request is not open yet', function (): void {
    $task = walkthroughTaskFixture();
    $task->update(['pr_url' => null]);
    $this->mock(GitHubAppService::class)->shouldNotReceive('updatePullRequest');

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $vo, array $theme, ?string $origin, string $output): string {
            File::ensureDirectoryExists(dirname($output));
            File::put($output, 'mp4-bytes');

            return $output;
        }
    );
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);
    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once();
    $this->mock(PreviewGifGenerator::class)->shouldReceive('generate')->once()->andThrow(new RuntimeException('no gif'));
    $this->mock(VideoThumbnailer::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $video, string $output): string {
            File::put($output, 'jpg-bytes');

            return $output;
        });
    $this->mock(Mp4ChapterWriter::class)->shouldReceive('write')->once();

    runRenderWalkthroughJob($task);

    expect($this->stills->getArrayCopy())->toBe(['PrPoster'])
        ->and(app(DescriptionImages::class)->existingPoster($task->fresh()))->not->toBeNull();
});

it('rejects a caption overflow before spending a render', function (): void {
    $task = walkthroughTaskFixture();

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()
        ->andReturn(walkthroughTimelineFixture(captionOverflow: [['shotId' => 'b', 'width' => 980.0]]));
    $renderer->shouldReceive('renderWalkthrough')->never();
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(null);

    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->never();

    expect(fn () => runRenderWalkthroughJob($task))->toThrow(RenderQaFailure::class);

    $metric = VideoMetric::where('yak_task_id', $task->id)->sole();
    expect($metric->status)->toBe(VideoMetric::STATUS_FAILED)
        ->and($metric->error)->toContain('caption too long for its box: b');

    expect(Artifact::where('yak_task_id', $task->id)->role('shot')->count())->toBe(2)
        ->and(Artifact::where('yak_task_id', $task->id)->role('chapters')->count())->toBe(1)
        ->and(Artifact::where('yak_task_id', $task->id)->cut()->count())->toBe(0);
});

it('keeps a cut that fails QA out of the artifacts', function (): void {
    $task = walkthroughTaskFixture();

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $vo, array $theme, ?string $origin, string $output): string {
            File::ensureDirectoryExists(dirname($output));
            File::put($output, 'mp4-bytes');

            return $output;
        }
    );
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);

    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once()
        ->andThrow(new RenderQaFailure('shots a and b render identical frames'));

    expect(fn () => runRenderWalkthroughJob($task))->toThrow(RenderQaFailure::class);

    expect(Artifact::where('yak_task_id', $task->id)->cut()->count())->toBe(0);

    $metric = VideoMetric::where('yak_task_id', $task->id)->sole();
    expect($metric->status)->toBe(VideoMetric::STATUS_FAILED)
        ->and($metric->error)->toContain('render identical frames');
});

it('is a quiet no-op when the manifest artifact is gone', function (): void {
    $task = walkthroughTaskFixture(withManifest: false);

    $this->mock(VideoRenderer::class)->shouldNotReceive('timeline');

    runRenderWalkthroughJob($task);

    expect(Artifact::where('yak_task_id', $task->id)->cut()->count())->toBe(0)
        ->and(Artifact::where('yak_task_id', $task->id)->role('chapters')->count())->toBe(0)
        ->and(VideoMetric::where('yak_task_id', $task->id)->count())->toBe(0);
});

it('falls back to the poster thumbnail when the preview gif fails', function (): void {
    $task = walkthroughTaskFixture();
    $captured = fakeGitHubPrBody();

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $vo, array $theme, ?string $origin, string $output): string {
            File::ensureDirectoryExists(dirname($output));
            File::put($output, 'mp4-bytes');

            return $output;
        }
    );
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);

    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once();
    $this->mock(Mp4ChapterWriter::class)->shouldReceive('write')->once();

    $this->mock(PreviewGifGenerator::class)->shouldReceive('generate')->once()
        ->andThrow(new RuntimeException('gifski exploded'));

    $this->mock(VideoThumbnailer::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $video, string $output): string {
            File::put($output, 'jpg-bytes');

            return $output;
        });

    runRenderWalkthroughJob($task);

    expect(Artifact::where('yak_task_id', $task->id)->cut()->count())->toBe(1)
        ->and(Artifact::where('yak_task_id', $task->id)->preview()->count())->toBe(0);

    expect(VideoMetric::where('yak_task_id', $task->id)->sole()->status)
        ->toBe(VideoMetric::STATUS_RENDERED);

    expect($captured->body)->toContain('![Walkthrough, 1:00](')
        ->and($captured->body)->not->toContain('![walkthrough preview]');
});

it('notifies and marks the PR when the job finally fails', function (): void {
    Bus::fake();

    $task = walkthroughTaskFixture();
    $captured = fakeGitHubPrBody();

    (new RenderWalkthroughJob($task->id))->failed(new RuntimeException('boom'));

    Bus::assertDispatched(SendNotificationJob::class);

    expect($captured->body)->toContain(WalkthroughPrSection::unavailable())
        ->and($captured->body)->not->toContain('boom');
});

it('reads as failed when a killed worker used up its tries', function (): void {
    Bus::fake();

    $task = walkthroughTaskFixture();
    fakeGitHubPrBody();

    (new RenderWalkthroughJob($task->id))->failed(new RuntimeException('App\\Jobs\\RenderWalkthroughJob has been attempted too many times.'));

    expect(VideoRenderStatus::for($task)->state)->toBe(VideoRenderStatus::Failed)
        ->and(VideoMetric::query()->where('yak_task_id', $task->id)->where('status', VideoMetric::STATUS_FAILED)->count())->toBe(1);
});

it('writes no second failed metric when the last attempt recorded its error', function (): void {
    Bus::fake();

    $task = walkthroughTaskFixture();
    fakeGitHubPrBody();
    VideoMetric::create(['yak_task_id' => $task->id, 'status' => VideoMetric::STATUS_FAILED, 'render_ms' => 10, 'error' => 'remotion exited 1']);

    (new RenderWalkthroughJob($task->id))->failed(new RuntimeException('remotion exited 1'));

    expect(VideoMetric::query()->where('yak_task_id', $task->id)->where('status', VideoMetric::STATUS_FAILED)->count())->toBe(1);
});

it('generates voiceover before rendering when the task has none', function (): void {
    config()->set('yak.video.elevenlabs.api_key', 'test-key');

    $task = walkthroughTaskFixture();
    Storage::disk('artifacts')->put(
        "{$task->id}/script.json",
        json_encode(['version' => 3, 'shots' => [['id' => 'intro', 'say' => 'Welcome to the walkthrough.']]]),
    );

    Http::fake([
        'api.elevenlabs.io/*' => Http::response('mp3-bytes', 200),
    ]);

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $vo, array $theme, ?string $origin, string $output): string {
            File::ensureDirectoryExists(dirname($output));
            File::put($output, 'mp4-bytes');

            return $output;
        }
    );
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);

    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once();
    $this->mock(PreviewGifGenerator::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $mp4, string $output): string {
            File::put($output, 'gif-bytes');

            return $output;
        });
    $this->mock(VideoThumbnailer::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $video, string $output): string {
            File::put($output, 'jpg-bytes');

            return $output;
        });
    $this->mock(Mp4ChapterWriter::class)->shouldReceive('write')->once();

    runRenderWalkthroughJob($task);

    expect(Artifact::where('yak_task_id', $task->id)->role('voiceover')->count())->toBeGreaterThan(0);

    $metric = VideoMetric::where('yak_task_id', $task->id)->sole();
    expect($metric->status)->toBe(VideoMetric::STATUS_RENDERED)
        ->and($metric->tts_characters)->not->toBeNull();
});

it('does not regenerate voiceover when the task already has voiceover artifacts', function (): void {
    config()->set('yak.video.elevenlabs.api_key', 'test-key');

    $task = walkthroughTaskFixture();
    Storage::disk('artifacts')->put(
        "{$task->id}/script.json",
        json_encode(['version' => 3, 'shots' => [['id' => 'intro', 'say' => 'Welcome to the walkthrough.']]]),
    );

    Storage::disk('artifacts')->put("{$task->id}/vo/intro.mp3", 'existing-mp3-bytes');
    Artifact::factory()->for($task, 'task')->create([
        'type' => 'file', 'role' => 'voiceover',
        'filename' => 'intro.mp3', 'disk_path' => "{$task->id}/vo/intro.mp3",
    ]);

    Http::fake();

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $vo, array $theme, ?string $origin, string $output): string {
            File::ensureDirectoryExists(dirname($output));
            File::put($output, 'mp4-bytes');

            return $output;
        }
    );
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);

    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once();
    $this->mock(PreviewGifGenerator::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $mp4, string $output): string {
            File::put($output, 'gif-bytes');

            return $output;
        });
    $this->mock(VideoThumbnailer::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $video, string $output): string {
            File::put($output, 'jpg-bytes');

            return $output;
        });
    $this->mock(Mp4ChapterWriter::class)->shouldReceive('write')->once();

    runRenderWalkthroughJob($task);

    Http::assertNothingSent();

    expect(Artifact::where('yak_task_id', $task->id)->role('voiceover')->count())->toBe(1);
});

it('renders captions-only when voiceover generation fails', function (): void {
    config()->set('yak.video.elevenlabs.api_key', 'test-key');

    $task = walkthroughTaskFixture();
    Storage::disk('artifacts')->put(
        "{$task->id}/script.json",
        json_encode(['version' => 3, 'shots' => [['id' => 'intro', 'say' => 'Welcome to the walkthrough.']]]),
    );

    Http::fake(fn () => Http::response('no', 500));

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $vo, array $theme, ?string $origin, string $output): string {
            File::ensureDirectoryExists(dirname($output));
            File::put($output, 'mp4-bytes');

            return $output;
        }
    );
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);

    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once();
    $this->mock(PreviewGifGenerator::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $mp4, string $output): string {
            File::put($output, 'gif-bytes');

            return $output;
        });
    $this->mock(VideoThumbnailer::class)->shouldReceive('generate')->once()
        ->andReturnUsing(function (string $video, string $output): string {
            File::put($output, 'jpg-bytes');

            return $output;
        });
    $this->mock(Mp4ChapterWriter::class)->shouldReceive('write')->once();

    runRenderWalkthroughJob($task);

    expect(Artifact::where('yak_task_id', $task->id)->role('voiceover')->count())->toBe(0)
        ->and(Artifact::where('yak_task_id', $task->id)->cut()->count())->toBe(1);

    $metric = VideoMetric::where('yak_task_id', $task->id)->sole();
    expect($metric->status)->toBe(VideoMetric::STATUS_RENDERED)
        ->and($metric->tts_characters)->toBeNull();
});

it('keeps the tail of a long render error rather than the leading noise', function (): void {
    /**
     * Regression: the stored error kept the FIRST 2000 chars. Remotion emits
     * pages of `@remotion/google-fonts` warnings before the real failure, so
     * every truncated error was pure noise and the actual cause was lost.
     */
    // No ELEVENLABS_API_KEY in the test env, so VoiceoverGenerator
    // short-circuits before any request. Assert that rather than rely on it.
    Http::preventStrayRequests();

    $task = walkthroughTaskFixture();

    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(null);
    $renderer->shouldReceive('renderWalkthrough')->once()->andThrow(new RuntimeException(
        str_repeat('Made 21 network requests to load fonts. ', 100) . 'THE REAL CAUSE'
    ));

    expect(fn () => runRenderWalkthroughJob($task))->toThrow(RuntimeException::class);

    $metric = VideoMetric::where('yak_task_id', $task->id)->sole();
    expect($metric->error)->toContain('THE REAL CAUSE')
        ->and(mb_strlen((string) $metric->error))->toBeLessThanOrEqual(2000);
});

it('puts the real cause in the failure notification, not the leading warnings', function (): void {
    /**
     * Regression: the notification reason was the FIRST 300 chars, so a
     * Remotion failure reported its `@remotion/google-fonts` warnings and
     * never the actual error, sending operators after the wrong fix.
     */
    Bus::fake();

    $task = walkthroughTaskFixture();
    fakeGitHubPrBody();

    (new RenderWalkthroughJob($task->id))->failed(new RuntimeException(
        str_repeat('Made 21 network requests to load fonts. ', 100) . 'Can only download URLs starting with http://'
    ));

    Bus::assertDispatched(SendNotificationJob::class, function ($job): bool {
        // The window ends at the real cause. Trailing warnings may still ride
        // along in front of it; what matters is the cause is no longer cut off.
        expect($job->message)->toContain('Can only download URLs starting with http://');

        return true;
    });
});

it('passes the public site URL from .yak/config.yml to the renderer', function (): void {
    fakeYakFiles(['config.yml' => "version: 1\nwalkthrough:\n  public_site_url: https://file.example.com\n"]);
    Repository::factory()->create(['slug' => 'acme/web', 'public_site_url' => 'https://stored.example.com']);
    $task = walkthroughTaskFixture();
    fakeGitHubPrBody();

    $capturedOrigin = null;
    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->once()->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(
        function (string $script, string $manifest, array $clips, ?array $vo, array $theme, ?string $origin, string $output) use (&$capturedOrigin): string {
            $capturedOrigin = $origin;
            File::ensureDirectoryExists(dirname($output));
            File::put($output, 'mp4-bytes');

            return $output;
        }
    );
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);
    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once();
    $this->mock(PreviewGifGenerator::class)->shouldReceive('generate')->once()
        ->andReturnUsing(fn (string $mp4, string $output): string => tap($output, fn () => File::put($output, 'gif')));
    $this->mock(VideoThumbnailer::class)->shouldReceive('generate')->once()
        ->andReturnUsing(fn (string $video, string $output): string => tap($output, fn () => File::put($output, 'jpg')));
    $this->mock(Mp4ChapterWriter::class)->shouldReceive('write')->once();

    runRenderWalkthroughJob($task);

    expect($capturedOrigin)->toBe('https://file.example.com');
});

/** Collects a walkthrough of screenshots only, as a recording whose filming was skipped leaves it. */
function collectScreenshotsOnly(YakTask $task): void
{
    $thread = $task->thread;
    $thread->update(['walkthrough_filming_skipped_at' => now()]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Completed]);
    ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'completed', 'text' => 'Record', 'intent' => 'record_walkthrough']);
    $source = sys_get_temp_dir() . '/yak-late-' . uniqid();
    File::ensureDirectoryExists("{$source}/.yak-artifacts/screenshots");
    File::put("{$source}/.yak-artifacts/screenshots/new.png", 'png');
    $box = new LocalFolderSandbox($source);
    app()->instance(SandboxManager::class, $box);

    app(ThreadArtifacts::class)->collect($thread, $run);
}

/** Runs its commands in a local folder instead of /workspace. */
class LocalFolderSandbox extends FakeSandboxManager
{
    public function __construct(private readonly string $folder) {}

    public function exec(Thread $thread, array $command, ?string $stdin = null, array $env = [], ?int $timeout = null): ProcessResult
    {
        return Process::run(str_replace('/workspace', $this->folder, $command));
    }
}

it('gives a video that is ready late to the walkthrough it was filmed for', function (bool $isRunning) {
    Queue::fake();
    $task = walkthroughTaskFixture();
    $task->thread->update(['sandbox_state' => ThreadSandboxState::Running]);
    $first = ThreadWalkthrough::factory()->create(['thread_id' => $task->thread_id, 'yak_task_id' => $task->id, 'number' => 1, 'anchor_sequence' => 1]);
    $this->mock(PullRequestBodyUpdater::class)->shouldNotReceive('setWalkthroughMedia');
    $this->mock(RenderQaCheck::class)->shouldReceive('assertPasses')->once();
    $this->mock(PreviewGifGenerator::class)->shouldReceive('generate')->andReturnUsing(fn (string $mp4, string $output): string => tap($output, fn () => File::put($output, 'gif')));
    $this->mock(VideoThumbnailer::class)->shouldReceive('generate')->andReturnUsing(fn (string $video, string $output): string => tap($output, fn () => File::put($output, 'jpg')));
    $this->mock(Mp4ChapterWriter::class)->shouldReceive('write');
    $renderer = $this->mock(VideoRenderer::class);
    $renderer->shouldReceive('probeSize')->andReturn(['width' => 1280, 'height' => 720]);
    $renderer->shouldReceive('timeline')->andReturn(walkthroughTimelineFixture());
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(60.0);
    $renderer->shouldReceive('renderWalkthrough')->once()->andReturnUsing(function (string $script, string $manifest, array $clips, ?array $voiceover, array $theme, ?string $origin, string $output) use ($task, $isRunning): string {
        if ($isRunning) {
            collectScreenshotsOnly($task);
        } else {
            expect(json_decode(File::get($manifest), true))->toHaveKey('version', 3);
        }

        expect(File::exists($script))->toBeTrue()->and($clips)->toHaveCount(2)->and(File::exists($clips['a']))->toBeTrue();
        File::put($output, 'mp4-bytes');

        return $output;
    });

    if (! $isRunning) {
        collectScreenshotsOnly($task);
    }

    runRenderWalkthroughJob($task);

    $thread = $task->thread->refresh();
    $earlier = ThreadWalkthroughData::earlier($thread);
    expect($earlier)->toHaveCount(1)
        ->and($earlier[0])->toMatchArray(['number' => $first->number])
        ->and($earlier[0]['video'])->toMatchArray(['durationSeconds' => 60.0, 'chapters' => [['title' => 'Setting up', 'startSeconds' => 1.5], ['title' => 'The fix', 'startSeconds' => 21.5]]])
        ->and(Storage::disk('artifacts')->get("{$task->id}/walkthroughs/1/walkthrough.mp4"))->toBe('mp4-bytes')
        ->and(ThreadWalkthroughData::for($thread))->toMatchArray(['number' => 2, 'video' => null, 'isRendering' => false, 'isRenderFailed' => false])
        ->and($task->artifacts()->whereNull('thread_walkthrough_id')->pluck('role')->all())->toBe(['screenshot']);
})->with(['the render waits' => false, 'the render runs' => true]);
