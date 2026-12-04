<?php

use App\Services\PullRequestDescription\ImageRenderer;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

uses(TestCase::class);

it('runs remotion still for the composition at double scale', function (): void {
    Process::fake(['*' => Process::result('ok')]);
    $source = tempnam(sys_get_temp_dir(), 'frame');

    $path = (new ImageRenderer(base_path('video')))->render('PrFilesMap', ['theme' => 'light'], ['frame.png' => $source]);

    expect($path)->toEndWith('.png');
    Process::assertRan(fn (PendingProcess $process): bool => is_array($process->command)
        && in_array('remotion', $process->command, true)
        && in_array('still', $process->command, true)
        && in_array('PrFilesMap', $process->command, true)
        && in_array('--scale=2', $process->command, true)
        && in_array('--props={"theme":"light"}', $process->command, true)
        && $process->path === base_path('video')
        && $process->timeout === 30);
    unlink($source);
});

it('throws when remotion exits non-zero', function (): void {
    Process::fake(['*' => Process::result(errorOutput: 'boom', exitCode: 1)]);

    expect(fn () => (new ImageRenderer(base_path('video')))->render('PrFilesMap', []))
        ->toThrow(RuntimeException::class, 'boom');
});
