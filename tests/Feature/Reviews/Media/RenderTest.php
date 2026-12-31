<?php

use App\DataTransferObjects\WalkthroughTimeline;
use App\Models\VideoTheme;
use App\Services\Mp4ChapterWriter;
use App\Services\PreviewGifGenerator;
use App\Services\RenderQaCheck;
use App\Services\RenderQaFailure;
use App\Services\VideoRenderer;
use App\Services\VideoThumbnailer;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Symfony\Component\Process\ExecutableFinder;

// Fakes record each command and leave the files a real run would. Only the last test runs the installed ffmpeg, where there is one.

beforeEach(function (): void {
    $this->dir = sys_get_temp_dir() . '/yak-g4-render-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir . '/shots');
    config()->set('yak.video.render_staging_path', $this->dir . '/staging/');
});

afterEach(fn () => File::deleteDirectory($this->dir));

function reviewsG4File(string $name, string $contents = 'bytes'): string
{
    $path = test()->dir . '/' . $name;
    File::ensureDirectoryExists(dirname($path));
    file_put_contents($path, $contents);

    return $path;
}

function reviewsG4Renderer(): VideoRenderer
{
    return new VideoRenderer(base_path('video'));
}

/**
 * Fakes Remotion and records, for each render, the command, the props and the files staged in the public dir.
 *
 * @return ArrayObject<int, array{command: array<int, string>, props: array<string, mixed>, public: string, staged: list<string>, timeout: int|null, path: string|null}>
 */
function reviewsG4Remotion(int $exitCode = 0): ArrayObject
{
    $runs = new ArrayObject;
    Process::fake(function (PendingProcess $process) use ($runs, $exitCode): ProcessResult {
        if ($process->command[0] === 'ffprobe') {
            return Process::result("12.5\n");
        }

        $public = substr($process->command[6], strlen('--public-dir='));
        $runs[] = [
            'command' => $process->command,
            'props' => json_decode(substr($process->command[7], strlen('--props=')), true),
            'public' => $public,
            'staged' => array_map(fn (SplFileInfo $file): string => str_replace($public, '', $file->getPathname()), File::allFiles($public)),
            'timeout' => $process->timeout,
            'path' => $process->path,
        ];

        return Process::result(errorOutput: 'composition not found', exitCode: $exitCode);
    });

    return $runs;
}

it('renders the legacy composition from a staged copy, never from video/public', function (): void {
    $runs = reviewsG4Remotion();
    $webm = reviewsG4File('walkthrough.webm');
    $storyboard = reviewsG4File('storyboard.json', '{"version":1,"events":[]}');

    expect(reviewsG4Renderer()->render($webm, $storyboard, '/tmp/out.mp4'))->toBe('/tmp/out.mp4')
        ->and(array_slice($runs[0]['command'], 0, 6))->toBe(['npx', 'remotion', 'render', 'src/index.ts', 'WalkthroughV2', '/tmp/out.mp4'])
        ->and($runs[0]['public'])->toStartWith($this->dir . '/staging/')->toEndWith('/')
        ->and($runs[0]['staged'])->toBe(['walkthrough.webm'])
        ->and($runs[0]['props'])->toBe([
            'videoUrl' => 'walkthrough.webm',
            'storyboard' => ['version' => 1, 'events' => []],
            'videoDurationSeconds' => 12.5,
            'musicTrack' => null,
            'tier' => 'reviewer',
        ])
        ->and($runs[0]['timeout'])->toBe(600)
        ->and($runs[0]['path'])->toBe(base_path('video'))
        ->and(glob($this->dir . '/staging/*'))->toBe([]);
});

it('reports a failed legacy render and removes its staging dir', function (): void {
    reviewsG4Remotion(exitCode: 1);
    $webm = reviewsG4File('walkthrough.webm');
    $storyboard = reviewsG4File('storyboard.json', '{}');

    expect(fn () => reviewsG4Renderer()->render($webm, $storyboard, '/tmp/out.mp4'))
        ->toThrow(RuntimeException::class, 'Remotion render failed (exit 1): composition not found')
        ->and(glob($this->dir . '/staging/*'))->toBe([]);
});

it('refuses a legacy render without its inputs', function (): void {
    Process::fake();

    expect(fn () => reviewsG4Renderer()->render('/no/walk.webm', '/no/storyboard.json', '/tmp/out.mp4'))
        ->toThrow(RuntimeException::class, 'walkthrough webm not found: /no/walk.webm')
        ->and(fn () => reviewsG4Renderer()->render(reviewsG4File('walkthrough.webm'), '/no/storyboard.json', '/tmp/out.mp4'))
        ->toThrow(RuntimeException::class, 'storyboard.json not found: /no/storyboard.json');

    Process::assertNothingRan();
});

it('reads a duration and a size from ffprobe, or null', function (string $output, int $exitCode, ?float $seconds, ?array $size): void {
    Process::fake(['*' => Process::result($output, '', $exitCode)]);

    expect(reviewsG4Renderer()->probeDurationSeconds('/a.webm'))->toBe($seconds)
        ->and(reviewsG4Renderer()->probeSize('/a.webm'))->toBe($size);

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', '/a.webm']);
    Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'csv=s=x:p=0', '/a.webm']);
})->with([
    'a duration' => ["12.5\n", 0, 12.5, null],
    'a size' => ["1440x952\n", 0, 1440.0, ['width' => 1440, 'height' => 952]],
    'zero' => ['0', 0, null, null],
    'not a number' => ['N/A', 0, null, null],
    'a failed run' => ['10x20', 1, null, null],
]);

it('asks timeline.ts for the shape of the cut', function (?string $voiceover, array $extra): void {
    Process::fake(['*' => Process::result((string) json_encode(['durationSeconds' => 40, 'blocks' => []]))]);

    expect(reviewsG4Renderer()->timeline('/s.json', '/m.json', $voiceover)->durationSeconds)->toBe(40.0);

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === ['npx', 'tsx', 'scripts/timeline.ts', '--script', '/s.json', '--manifest', '/m.json', ...$extra]
        && $process->path === base_path('video') && $process->timeout === 120);
})->with([
    'without voiceover' => [null, []],
    'with voiceover' => ['/v.json', ['--voiceover', '/v.json']],
]);

it('throws with stderr when timeline.ts fails', function (): void {
    Process::fake(['*' => Process::result('', "shot \"levels\" has no clip\n", 2)]);

    expect(fn () => reviewsG4Renderer()->timeline('/s.json', '/m.json'))
        ->toThrow(RuntimeException::class, 'timeline.ts failed (exit 2): shot "levels" has no clip');
});

/**
 * @param  list<string>  $shots
 * @return array{0: string, 1: string, 2: array<string, string>}
 */
function reviewsG4Inputs(array $shots = ['a']): array
{
    return [
        reviewsG4File('script.json', '{"version":3,"title":"T"}'),
        reviewsG4File('manifest.json', (string) json_encode(['version' => 3, 'shots' => array_map(
            fn (string $id): array => ['id' => $id, 'clip' => "/abs/{$id}.webm", 'start' => 0],
            $shots,
        )])),
        array_combine($shots, array_map(fn (string $id): string => reviewsG4File("shots/{$id}.webm"), $shots)),
    ];
}

it('renders WalkthroughV3 from staged clips and voiceover, with the saved theme on top', function (): void {
    VideoTheme::factory()->create(['id' => 1, 'theme' => ['colors' => ['accent' => '#112233']]]);
    $runs = reviewsG4Remotion();
    [$script, $manifest, $clips] = reviewsG4Inputs(['a', 'b']);
    $line = reviewsG4File('intro.mp3');

    reviewsG4Renderer()->renderWalkthrough(
        $script, $manifest, $clips,
        ['intro' => ['file' => $line, 'durationSeconds' => 1.5], 'gone' => ['file' => '/no/gone.mp3', 'durationSeconds' => 1.0]],
        config('yak.video.theme'), 'https://www.example.com', '/tmp/out.mp4',
    );

    expect(array_slice($runs[0]['command'], 0, 6))->toBe(['npx', 'remotion', 'render', 'src/index.ts', 'WalkthroughV3', '/tmp/out.mp4'])
        ->and($runs[0]['staged'])->toEqualCanonicalizing(['shots/a.webm', 'shots/b.webm', 'vo/intro.mp3'])
        ->and(array_column($runs[0]['props']['manifest']['shots'], 'clip'))->toBe(['shots/a.webm', 'shots/b.webm'])
        // Absolute paths become file:// urls, which the Remotion downloader refuses.
        ->and($runs[0]['props']['voiceover'])->toBe(['intro' => ['file' => 'vo/intro.mp3', 'durationSeconds' => 1.5]])
        ->and($runs[0]['props']['theme']['colors']['accent'])->toBe('#112233')
        ->and($runs[0]['props']['theme']['colors']['background'])->toBe('#f5f0e8')
        ->and($runs[0]['props']['publicOrigin'])->toBe('https://www.example.com')
        ->and($runs[0]['props']['script']['title'])->toBe('T')
        ->and($runs[0]['timeout'])->toBe(900)
        ->and(glob($this->dir . '/staging/*'))->toBe([]);
});

it('sends no voiceover when none of its lines has a file', function (?array $voiceover): void {
    $runs = reviewsG4Remotion();
    [$script, $manifest, $clips] = reviewsG4Inputs();

    reviewsG4Renderer()->renderWalkthrough($script, $manifest, $clips, $voiceover, [], null, '/tmp/out.mp4');

    expect($runs[0]['props']['voiceover'])->toBeNull();
})->with([
    'none' => [null],
    'empty' => [[]],
    'missing files' => [['intro' => ['file' => '', 'durationSeconds' => 1.0]]],
]);

it('stops a walkthrough render it cannot complete, and cleans up', function (Closure $break, string $message, int $exitCode = 0): void {
    $runs = reviewsG4Remotion($exitCode);
    $inputs = $break(reviewsG4Inputs(['a', 'b']));

    expect(fn () => reviewsG4Renderer()->renderWalkthrough($inputs[0], $inputs[1], $inputs[2], null, [], null, '/tmp/out.mp4'))
        ->toThrow(RuntimeException::class, $message)
        ->and($runs)->toHaveCount($exitCode === 0 ? 0 : 1)
        ->and(glob($this->dir . '/staging/*'))->toBe([]);
})->with([
    // Rendering only `a` would make the cut shorter than its timeline and chapters describe.
    'a clip left out' => [fn (array $in): array => [$in[0], $in[1], ['a' => $in[2]['a']]], 'no clip on disk for manifest shot(s): b'],
    'clips gone from the disk' => [fn (array $in): array => [$in[0], $in[1], ['a' => '/no/a', 'b' => '/no/b']], 'no clip on disk for manifest shot(s): a, b'],
    'no shots' => [fn (array $in): array => [$in[0], reviewsG4File('empty.json', '{"shots":[]}'), []], 'no shot clips available to render'],
    'no script' => [fn (array $in): array => ['/no/script.json', $in[1], $in[2]], 'script.json not found'],
    'a broken manifest' => [fn (array $in): array => [$in[0], reviewsG4File('broken.json', 'nope'), $in[2]], 'manifest.json is not valid JSON'],
    'remotion failing' => [fn (array $in): array => $in, 'Remotion render failed (exit 1): composition not found', 1],
]);

/** @param list<array{title: string, startSeconds: float}> $chapters */
function reviewsG4Chapters(array $chapters): WalkthroughTimeline
{
    return new WalkthroughTimeline(30, 1440, 952, 80.0, 2400, [], $chapters, []);
}

it('writes the chapters into the mp4 through a sibling file', function (int $exitCode, string $expected): void {
    $mp4 = reviewsG4File('cut.mp4', 'mp4');
    $seen = [];
    Process::fake(function (PendingProcess $process) use (&$seen, $exitCode): ProcessResult {
        $seen = ['command' => $process->command, 'ffmeta' => file_get_contents($process->command[5]), 'timeout' => $process->timeout];
        file_put_contents(end($process->command), 'mp4-with-chapters');

        return Process::result(exitCode: $exitCode);
    });

    (new Mp4ChapterWriter)->write($mp4, reviewsG4Chapters([['title' => 'Levels', 'startSeconds' => 4.0]]));

    expect($seen['command'])->toBe(['ffmpeg', '-y', '-i', $mp4, '-i', $seen['command'][5], '-map_metadata', '1', '-map_chapters', '1', '-codec', 'copy', "{$mp4}.chapters.mp4"])
        ->and($seen['ffmeta'])->toContain("START=4000\nEND=80000\ntitle=Levels")
        ->and($seen['timeout'])->toBe(300)
        ->and(file_get_contents($mp4))->toBe($expected)
        ->and(file_exists("{$mp4}.chapters.mp4"))->toBeFalse()
        ->and(file_exists($seen['command'][5]))->toBeFalse();
})->with([
    'remuxed' => [0, 'mp4-with-chapters'],
    'a failed remux keeps the original' => [1, 'mp4'],
]);

it('runs nothing for a cut without chapters', function (): void {
    Process::fake();

    (new Mp4ChapterWriter)->write('/tmp/none.mp4', reviewsG4Chapters([]));

    Process::assertNothingRan();
});

it('puts the play button on the frame one second in', function (): void {
    Process::fake();
    $video = reviewsG4File('cut.mp4');
    $overlay = reviewsG4File('play.png');
    $output = $this->dir . '/new/thumb.jpg';

    expect((new VideoThumbnailer($overlay))->generate($video, $output))->toBe($output)
        ->and(is_dir($this->dir . '/new'))->toBeTrue();

    Process::assertRan(fn (PendingProcess $process): bool => $process->command === [
        'ffmpeg', '-y', '-ss', '00:00:01', '-i', $video, '-i', $overlay,
        '-filter_complex', '[1:v]scale=iw*0.2:-1[pb];[0:v][pb]overlay=(W-w)/2:(H-h)/2',
        '-frames:v', '1', '-q:v', '3', $output,
    ] && $process->timeout === 60);
});

it('fails a thumbnail it cannot make', function (): void {
    Process::fake(['*' => Process::result(errorOutput: 'boom', exitCode: 1)]);
    $video = reviewsG4File('cut.mp4');
    $overlay = reviewsG4File('play.png');
    $output = $this->dir . '/thumb.jpg';

    expect(fn () => (new VideoThumbnailer($overlay))->generate($video, $output))->toThrow(RuntimeException::class, 'ffmpeg thumbnail generation failed (exit 1): boom')
        ->and(fn () => (new VideoThumbnailer($overlay))->generate('/no/video.mp4', $output))->toThrow(RuntimeException::class, 'video not found: /no/video.mp4')
        ->and(fn () => (new VideoThumbnailer('/no/overlay.png'))->generate($video, $output))->toThrow(RuntimeException::class, 'play overlay not found: /no/overlay.png');

    Process::assertRanTimes(fn (): bool => true, 1);
});

/** Fakes ffmpeg: the second pass of each encode leaves a gif of the next size. */
function reviewsG4GifEncoder(string $gif, int ...$sizes): ArrayObject
{
    $runs = new ArrayObject;
    Process::fake(function (PendingProcess $process) use ($runs, $gif, &$sizes): ProcessResult {
        $runs[] = [$process->command, $process->timeout];
        $target = $process->command[array_key_last($process->command)];
        file_put_contents($target, $target === $gif ? str_repeat('g', array_shift($sizes)) : 'palette');

        return Process::result();
    });

    return $runs;
}

it('cuts the opening and the first shot into a gif, in two passes', function (?float $firstShot, string $ranges): void {
    $gif = $this->dir . '/preview.gif';
    $runs = reviewsG4GifEncoder($gif, 1024);

    expect((new PreviewGifGenerator)->generate('/tmp/walkthrough.mp4', $gif, $firstShot))->toBe($gif);

    $palette = $runs[0][0][6];
    $filter = "select='{$ranges}',setpts=N/FRAME_RATE/TB,fps=12,scale=720:-1:flags=lanczos";

    expect($runs->getArrayCopy())->toBe([
        [['ffmpeg', '-y', '-i', '/tmp/walkthrough.mp4', '-vf', "{$filter},palettegen=stats_mode=diff", $palette], 180],
        [['ffmpeg', '-y', '-i', '/tmp/walkthrough.mp4', '-i', $palette, '-lavfi', "{$filter} [x]; [x][1:v] paletteuse=dither=bayer:bayer_scale=3", '-loop', '0', $gif], 180],
    ])
        ->and($palette)->toMatch('#^' . preg_quote(sys_get_temp_dir(), '#') . '/yak-palette-[0-9a-f]{12}\.png$#')
        ->and(file_exists($palette))->toBeFalse();
})->with([
    'with a first shot' => [8.1234, 'between(t,0,1.5)+between(t,8.123,14.123)'],
    'without shots' => [null, 'between(t,0,7.5)'],
]);

it('encodes a smaller gif only when the first one is over the cap', function (int $size, int $passes, string $scale): void {
    $gif = $this->dir . '/preview.gif';
    $runs = reviewsG4GifEncoder($gif, $size, 1024);

    (new PreviewGifGenerator)->generate('/tmp/walkthrough.mp4', $gif, 8.0);

    expect($runs)->toHaveCount($passes)
        ->and(implode(' ', $runs[$passes - 1][0]))->toContain($scale);
})->with([
    'at the cap' => [2_621_440, 2, 'fps=12,scale=720:'],
    'one byte over' => [2_621_441, 4, 'fps=10,scale=640:'],
]);

it('stops at a failed ffmpeg pass and removes the palette', function (): void {
    $palette = null;
    Process::fake(function (PendingProcess $process) use (&$palette): ProcessResult {
        $palette = $process->command[array_key_last($process->command)];
        file_put_contents($palette, 'half');

        return Process::result(errorOutput: "Unknown filter\n", exitCode: 3);
    });

    expect(fn () => (new PreviewGifGenerator)->generate('/tmp/walkthrough.mp4', $this->dir . '/preview.gif', 8.0))
        ->toThrow(RuntimeException::class, 'preview gif ffmpeg pass failed (exit 3): Unknown filter')
        ->and(file_exists($palette))->toBeFalse();
    Process::assertRanTimes(fn (): bool => true, 1);
});

it('fails when ffmpeg leaves no gif', function (?string $left): void {
    Process::fake();
    $gif = $this->dir . '/preview.gif';
    if ($left !== null) {
        file_put_contents($gif, $left);
    }

    expect(fn () => (new PreviewGifGenerator)->generate('/tmp/walkthrough.mp4', $gif, 8.0))
        ->toThrow(RuntimeException::class, "preview gif was not produced: {$gif}");
})->with(['no file' => null, 'an empty file' => '']);

/** A timeline of 8 s shots, so shot i is sampled at 10 + 8i seconds. */
function reviewsG4Shots(int $shots, float $duration = 40.0, array $overflow = []): WalkthroughTimeline
{
    $blocks = [['kind' => 'title', 'id' => 'title', 'startSeconds' => 0.0, 'durationSeconds' => 4.0]];
    for ($i = 0; $i < $shots; $i++) {
        $blocks[] = ['kind' => 'shot', 'id' => "shot-{$i}", 'startSeconds' => 4.0 + $i * 8, 'durationSeconds' => 8.0];
    }

    return new WalkthroughTimeline(30, 1440, 952, $duration, (int) ($duration * 30), $blocks, [], $overflow);
}

/**
 * The check over a cut of this length. `$frames` names the picture of each shot in turn: the same letter is the
 * same picture, `-` is a frame ffmpeg could not extract.
 */
function reviewsG4Qa(?float $actual, string $frames = '', ?ArrayObject $written = null): RenderQaCheck
{
    Process::fake(function (PendingProcess $process) use ($frames, $written): ProcessResult {
        $picture = $frames[(int) (((float) $process->command[3] - 10) / 8)] ?? '-';
        $path = $process->command[array_key_last($process->command)];
        $written?->append($path);

        // A frame ffmpeg cannot extract passes the gate, so one wrong argument would let every static cut through.
        expect($process->command)->toBe(['ffmpeg', '-y', '-ss', $process->command[3], '-i', '/tmp/x.mp4', '-frames:v', '1', '-q:v', '5', $path]);

        if ($picture !== '-') {
            $image = imagecreatetruecolor(9, 8);
            for ($x = 0; $x < 9; $x++) {
                $shade = $picture === 'a' ? $x * 28 : 252 - $x * 28;
                imageline($image, $x, 0, $x, 7, imagecolorallocate($image, $shade, $shade, $shade));
            }
            imagejpeg($image, $path, 100);
        }

        return Process::result();
    });

    $renderer = Mockery::mock(VideoRenderer::class);
    $renderer->shouldReceive('probeDurationSeconds')->andReturn($actual);

    return new RenderQaCheck($renderer);
}

it('rejects a cut for the first thing wrong with it', function (?float $actual, WalkthroughTimeline $timeline, string $message): void {
    config()->set('yak.video.duration_bounds', [30, 180]);

    expect(fn () => reviewsG4Qa($actual, 'ab')->assertPasses('/tmp/x.mp4', $timeline))->toThrow(RenderQaFailure::class, $message);
    Process::assertNothingRan();
})->with([
    'captions that overflow' => [null, reviewsG4Shots(2, overflow: [['shotId' => 'levels', 'width' => 3200.0], ['width' => 2900.0]]), 'caption too long for its box: levels, ?'],
    'no duration' => [null, reviewsG4Shots(2), "could not probe the rendered video's duration"],
    'under the bounds' => [12.0, reviewsG4Shots(2, 12.0), 'rendered video is 12.0s, outside the 30-180s bounds'],
    'over the bounds' => [240.0, reviewsG4Shots(2, 240.0), 'rendered video is 240.0s, outside the 30-180s bounds'],
    'longer than planned' => [44.1, reviewsG4Shots(2), 'rendered video is 44.1s but the timeline expected 40.0s (>10% off)'],
    'shorter than planned' => [35.9, reviewsG4Shots(2), 'timeline expected'],
]);

it('compares each shot with its neighbours on the timeline', function (string $frames, ?string $message, float $actual = 44.0): void {
    config()->set('yak.video.duration_bounds', [36, 44]);
    $written = new ArrayObject;
    $check = reviewsG4Qa($actual, $frames, $written);

    $run = fn () => $check->assertPasses('/tmp/x.mp4', reviewsG4Shots(strlen($frames)));

    $message === null ? $run() : expect($run)->toThrow(RenderQaFailure::class, $message);

    expect($written)->toHaveCount(strlen($frames) < 2 ? 0 : strlen($frames))
        ->and(array_filter($written->getArrayCopy(), file_exists(...)))->toBe([]);
})->with([
    'a static cut' => ['aaa', 'shots shot-0 and shot-1 render identical frames'],
    'a static cut of two shots' => ['aa', 'shots shot-0 and shot-1 render identical frames'],
    'a last shot like its only neighbour' => ['abb', 'shots shot-2 and shot-1 render identical frames'],
    'a pair inside the cut' => ['abba', null, 36.0],
    // The two equal shots are not neighbours: the frame between them is missing, not gone from the timeline.
    'a missing frame between equals' => ['a-ab', null],
    'one shot' => ['a', null],
]);

it('rejects a static cut with the installed ffmpeg, so the frame command is one it accepts', function (): void {
    $mp4 = $this->dir . '/static.mp4';
    // One small frame a second, long enough for the samples at 10 s and 18 s.
    Process::run(['ffmpeg', '-y', '-f', 'lavfi', '-i', 'color=c=black:s=64x64:r=1', '-t', '20', $mp4])->throw();
    config()->set('yak.video.duration_bounds', [30, 180]);
    $renderer = Mockery::mock(VideoRenderer::class);
    $renderer->shouldReceive('probeDurationSeconds')->andReturn(40.0);

    expect(fn () => (new RenderQaCheck($renderer))->assertPasses($mp4, reviewsG4Shots(2)))
        ->toThrow(RenderQaFailure::class, 'shots shot-0 and shot-1 render identical frames');
})->skip((new ExecutableFinder)->find('ffmpeg') === null, 'ffmpeg is not installed');
