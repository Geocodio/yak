<?php

use App\Services\PullRequestDescription\ImageRenderer;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

it('runs remotion still for the composition at double scale with the staged files', function (): void {
    $source = tempnam(sys_get_temp_dir(), 'frame');
    $stagingDir = null;
    $wasStaged = false;
    Process::fake(['*' => function (PendingProcess $process) use (&$stagingDir, &$wasStaged) {
        $stagingDir = substr((string) collect($process->command)->first(fn (string $part): bool => str_starts_with($part, '--public-dir=')), strlen('--public-dir='));
        $wasStaged = is_file($stagingDir . 'frame.png');

        return Process::result('ok');
    }]);

    $path = (new ImageRenderer(base_path('video')))->render('PrFilesMap', ['theme' => 'light'], ['frame.png' => $source]);
    unlink($source);

    expect($path)->toEndWith('.png')
        ->and($wasStaged)->toBeTrue()
        ->and(is_dir($stagingDir))->toBeFalse();
    Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command)
        && in_array('remotion', $process->command, true)
        && in_array('still', $process->command, true)
        && in_array('PrFilesMap', $process->command, true)
        && in_array('--scale=2', $process->command, true)
        && in_array('--props={"theme":"light"}', $process->command, true)
        && $process->path === base_path('video')
        && $process->timeout === 30);
});

it('throws when remotion exits non-zero', function (): void {
    Process::fake(['*' => Process::result(errorOutput: 'boom', exitCode: 1)]);

    expect(fn () => (new ImageRenderer(base_path('video')))->render('PrFilesMap', []))
        ->toThrow(RuntimeException::class, 'boom');
});
