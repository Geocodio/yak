<?php

use App\Services\PreviewGifGenerator;
use Illuminate\Support\Facades\Process;

beforeEach(function (): void {
    $this->gif = sys_get_temp_dir() . '/preview-' . bin2hex(random_bytes(4)) . '.gif';
});

afterEach(fn () => @unlink($this->gif));

/** Fakes ffmpeg: the second pass of each encode leaves a gif of the next size. */
function fakeGifEncoder(string $gif, int ...$sizes): ArrayObject
{
    $runs = new ArrayObject;
    Process::fake(function ($process) use ($runs, $gif, &$sizes) {
        $runs[] = [$process->command, $process->timeout];
        if (end($process->command) === $gif) {
            file_put_contents($gif, str_repeat('g', array_shift($sizes)));
        } else {
            file_put_contents(end($process->command), 'palette');
        }

        return Process::result();
    });

    return $runs;
}

it('cuts the opening and the first shot into a gif, in two passes', function (?float $firstShot, string $ranges) {
    $runs = fakeGifEncoder($this->gif, 1024);

    expect((new PreviewGifGenerator)->generate('/tmp/walkthrough.mp4', $this->gif, $firstShot))->toBe($this->gif);

    $palette = $runs[0][0][6];
    $filter = "select='{$ranges}',setpts=N/FRAME_RATE/TB,fps=12,scale=720:-1:flags=lanczos";

    expect($runs->getArrayCopy())->toBe([
        [['ffmpeg', '-y', '-i', '/tmp/walkthrough.mp4', '-vf', "{$filter},palettegen=stats_mode=diff", $palette], 180],
        [['ffmpeg', '-y', '-i', '/tmp/walkthrough.mp4', '-i', $palette, '-lavfi', "{$filter} [x]; [x][1:v] paletteuse=dither=bayer:bayer_scale=3", '-loop', '0', $this->gif], 180],
    ])
        ->and($palette)->toMatch('#^' . preg_quote(sys_get_temp_dir(), '#') . '/yak-palette-[0-9a-f]{12}\.png$#')
        ->and(file_exists($palette))->toBeFalse();
})->with([
    'with a first shot' => [8.1234, 'between(t,0,1.5)+between(t,8.123,14.123)'],
    'without shots' => [null, 'between(t,0,7.5)'],
]);

it('encodes a smaller gif only when the first one is over the cap', function (int $size, int $passes) {
    $runs = fakeGifEncoder($this->gif, $size, 1024);

    (new PreviewGifGenerator)->generate('/tmp/walkthrough.mp4', $this->gif, 8.0);

    expect($runs)->toHaveCount($passes)
        ->and(implode(' ', $runs[$passes - 1][0]))->toContain($passes === 4 ? 'fps=10,scale=640:' : 'fps=12,scale=720:');
})->with([
    'at the cap' => [2_621_440, 2],
    'one byte over' => [2_621_441, 4],
]);

it('stops at a failed ffmpeg pass and removes the palette', function () {
    $palette = null;
    Process::fake(function ($process) use (&$palette) {
        $palette = end($process->command);
        file_put_contents($palette, 'half');

        return Process::result(errorOutput: "Unknown filter\n", exitCode: 3);
    });

    expect(fn () => (new PreviewGifGenerator)->generate('/tmp/walkthrough.mp4', $this->gif, 8.0))
        ->toThrow(RuntimeException::class, 'preview gif ffmpeg pass failed (exit 3): Unknown filter');

    expect(file_exists($palette))->toBeFalse();
    Process::assertRanTimes(fn (): bool => true, 1);
});

it('fails when ffmpeg leaves no gif', function (?string $left) {
    Process::fake();
    if ($left !== null) {
        file_put_contents($this->gif, $left);
    }

    expect(fn () => (new PreviewGifGenerator)->generate('/tmp/walkthrough.mp4', $this->gif, 8.0))
        ->toThrow(RuntimeException::class, "preview gif was not produced: {$this->gif}");
})->with(['no file' => null, 'an empty file' => '']);
