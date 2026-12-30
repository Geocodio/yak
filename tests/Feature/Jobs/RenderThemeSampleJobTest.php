<?php

use App\Jobs\RenderThemeSampleJob;
use App\Models\VideoTheme;
use App\Services\VideoRenderer;
use App\Services\VideoThemeResolver;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('artifacts');
    Cache::put(RenderThemeSampleJob::IN_FLIGHT_KEY, true, 1800);
});

afterEach(function (): void {
    @unlink(storage_path('app/private/theme-sample.mp4'));
});

/** Fakes Remotion; `$bytes` is what it leaves in the staged output file, null for no file. */
function mediaRunThemeSample(int $exitCode = 0, ?string $bytes = 'mp4-bytes'): void
{
    $output = storage_path('app/private/theme-sample.mp4');
    Process::preventStrayProcesses();
    Process::fake(['*PreviewWalkthrough*' => function () use ($output, $exitCode, $bytes) {
        if ($bytes !== null) {
            file_put_contents($output, $bytes);
        }

        return Process::result('', 'boom', $exitCode);
    }]);

    (new RenderThemeSampleJob)->handle(app(VideoRenderer::class), app(VideoThemeResolver::class));
}

it('publishes a sample rendered with the saved theme and clears the staged file and the in-flight flag', function (): void {
    VideoTheme::factory()->create(['id' => 1, 'theme' => ['colors' => ['accent' => '#112233']]]);

    mediaRunThemeSample();

    Process::assertRan(fn (PendingProcess $process): bool => str_contains(implode(' ', (array) $process->command), '"accent":"#112233"'));
    expect(Storage::disk('artifacts')->get('theme/sample.mp4'))->toBe('mp4-bytes')
        ->and(file_exists(storage_path('app/private/theme-sample.mp4')))->toBeFalse()
        ->and(Cache::has(RenderThemeSampleJob::IN_FLIGHT_KEY))->toBeFalse();
});

it('publishes nothing and clears the in-flight flag when the render fails or writes nothing', function (int $exitCode, ?string $bytes, string $message): void {
    expect(fn () => mediaRunThemeSample($exitCode, $bytes))->toThrow(RuntimeException::class, $message);

    Storage::disk('artifacts')->assertMissing('theme/sample.mp4');
    expect(Cache::has(RenderThemeSampleJob::IN_FLIGHT_KEY))->toBeFalse();
})->with([
    'non-zero exit' => [1, null, 'Theme sample render failed (exit 1): boom'],
    'no output file' => [0, null, 'produced no output'],
    'empty output file' => [0, '', 'produced no output'],
]);
