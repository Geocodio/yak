<?php

use App\Services\VideoProcessor;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/** A recording on disk, removed with the test. */
function rawRecording(): string
{
    $directory = sys_get_temp_dir() . '/yak-video-' . uniqid('', true);
    File::ensureDirectoryExists($directory);
    File::put("{$directory}/walk.webm", 'original');
    test()->beforeApplicationDestroyed(fn () => File::deleteDirectory($directory));

    return "{$directory}/walk.webm";
}

/** Answers for ffprobe and ffmpeg; a successful encode writes its output file. */
function fakeFfmpeg(string $duration, string $scenes, string $filters = 'T.C drawtext V->V', int $exitCode = 0): void
{
    Process::fake(function (PendingProcess $process) use ($duration, $scenes, $filters, $exitCode) {
        $command = (string) $process->command;
        if (str_starts_with($command, 'ffmpeg -y')) {
            File::put((string) preg_replace("/^.*'([^']+_processed\.webm)' 2>&1$/s", '$1', $command), 'processed');

            return Process::result(exitCode: $exitCode);
        }

        return Process::result(match (true) {
            str_contains($command, 'format=duration') => $duration,
            str_contains($command, 'select=gt') => $scenes,
            default => $filters,
        });
    });
}

it('leaves a recording alone when there is nothing to speed up or trim', function (string $duration, string $scenes) {
    $path = rawRecording();
    fakeFfmpeg($duration, $scenes);

    expect(VideoProcessor::process($path))->toBe($path)
        ->and(file_get_contents($path))->toBe('original');
    Process::assertDidntRun(fn ($process): bool => str_starts_with($process->command, 'ffmpeg -y'));
})->with([
    'shorter than five seconds' => ['4.9', "1.0\n"],
    'no scene change' => ['30.0', ''],
    'busy from the start' => ['5.0', "0.9\n2.0\n"],
]);

it('returns a missing path without running anything', function () {
    Process::fake();

    expect(VideoProcessor::process('/nonexistent/video.webm'))->toBe('/nonexistent/video.webm');
    Process::assertNothingRan();
});

it('trims the dead start, speeds up idle stretches and replaces the recording', function (string $duration, string $filters, array $expected) {
    $path = rawRecording();
    fakeFfmpeg($duration, "16.0\n2.0\n3.0\n15.0\n", $filters);

    expect(VideoProcessor::process($path))->toBe($path)
        ->and(file_get_contents($path))->toBe('processed')
        ->and(glob(dirname($path) . '/*_processed.webm'))->toBe([]);
    Process::assertRan(fn ($process): bool => str_contains($process->command, "movie={$path},select=gt(scene\\,0.02)"));
    Process::assertRan(function ($process) use ($path, $expected): bool {
        if (! str_starts_with($process->command, 'ffmpeg -y')) {
            return false;
        }
        $output = str_replace('.webm', '_processed.webm', $path);

        return $process->command === "ffmpeg -y -i '{$path}' -filter_complex " . escapeshellarg(implode(';', $expected))
            . " -map \"[outv]\" -c:v libvpx-vp9 -crf 30 -b:v 0 -deadline good -cpu-used 4 -an '{$output}' 2>&1";
    });
})->with(function () {
    $trim = fn (int $index, string $start, string $end): string => "[0:v]trim=start={$start}:end={$end},setpts=PTS-STARTPTS[seg{$index}v_trimmed]";
    $keep = fn (int $index): string => "[seg{$index}v_trimmed]copy[seg{$index}v]";
    $fast = fn (int $index): string => "[seg{$index}v_trimmed]setpts=0.1250*PTS[seg{$index}v_fast]";
    $label = fn (int $index): string => "[seg{$index}v_fast]drawbox=x=w-100:y=12:w=80:h=36:color=black@0.5:t=fill,drawtext=text=' 8x':fontfile=/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf:fontsize=22:fontcolor=white:x=w-94:y=18[seg{$index}v]";

    return [
        'idle in the middle, a short tail' => ['20.0', 'T.C drawtext V->V', [
            $trim(0, '1.500', '4.000'), $keep(0), $trim(1, '4.000', '15.000'), $fast(1), $label(1), $trim(2, '15.000', '20.000'), $keep(2),
            '[seg0v][seg1v][seg2v]concat=n=3:v=1:a=0[outv]',
        ]],
        'idle tail, ffmpeg without drawtext' => ['20.5', 'T.C scale V->V', [
            $trim(0, '1.500', '4.000'), $keep(0), $trim(1, '4.000', '15.000'), $fast(1), '[seg1v_fast]copy[seg1v]',
            $trim(2, '15.000', '17.000'), $keep(2), $trim(3, '17.000', '20.500'), $fast(3), '[seg3v_fast]copy[seg3v]',
            '[seg0v][seg1v][seg2v][seg3v]concat=n=4:v=1:a=0[outv]',
        ]],
    ];
});

it('keeps the recording and removes the partial output when ffmpeg fails', function () {
    $path = rawRecording();
    fakeFfmpeg('20.0', "2.0\n15.0\n", exitCode: 1);

    expect(VideoProcessor::process($path))->toBe($path)
        ->and(file_get_contents($path))->toBe('original')
        ->and(glob(dirname($path) . '/*_processed.webm'))->toBe([]);
});
