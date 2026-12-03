<?php

namespace App\Services\PullRequestDescription;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Renders one still composition of the video project to a PNG.
 */
class ImageRenderer
{
    public function __construct(public string $videoDir) {}

    /**
     * Staged files are copied into a throwaway public directory the
     * composition reads by name. The PNG lands in a temporary file outside
     * it, which the caller removes after storing it.
     *
     * @param  array<string, mixed>  $props
     * @param  array<string, string>  $stagedFiles  staged name => source path
     * @return string path of the PNG
     */
    public function render(string $composition, array $props, array $stagedFiles = []): string
    {
        $stagingDir = rtrim((string) config('yak.video.render_staging_path'), '/') . '/' . bin2hex(random_bytes(6));
        $outputPath = sys_get_temp_dir() . '/yak-pr-image-' . bin2hex(random_bytes(6)) . '.png';

        try {
            File::ensureDirectoryExists($stagingDir, 0775);

            foreach ($stagedFiles as $name => $source) {
                if (! copy($source, "{$stagingDir}/{$name}")) {
                    throw new RuntimeException("failed to stage {$source} as {$name}");
                }
            }

            $result = Process::path($this->videoDir)->timeout(30)->run([
                'npx', 'remotion', 'still',
                'src/index.ts', $composition, $outputPath,
                '--props=' . json_encode($props, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                '--scale=2',
                '--public-dir=' . $stagingDir . '/',
            ]);

            if (! $result->successful()) {
                throw new RuntimeException(
                    "Remotion still {$composition} failed (exit {$result->exitCode()}): " . trim($result->errorOutput())
                );
            }

            return $outputPath;
        } catch (\Throwable $e) {
            @unlink($outputPath);

            throw $e;
        } finally {
            File::deleteDirectory($stagingDir);
        }
    }
}
