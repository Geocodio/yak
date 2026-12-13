<?php

namespace App\Services;

use App\DataTransferObjects\WalkthroughTimeline;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;

class VideoRenderer
{
    public function __construct(
        public string $videoDir,
        protected ?VideoThemeResolver $themeResolver = null,
    ) {}

    /**
     * Ask the composition's own `buildBlocks()` for the cut's shape before
     * rendering anything (spec §7). Runs on the host with `npx tsx`, the
     * same entry point the video project documents.
     */
    public function timeline(string $scriptPath, string $manifestPath, ?string $voiceoverJsonPath = null): WalkthroughTimeline
    {
        $command = [
            'npx', 'tsx', 'scripts/timeline.ts',
            '--script', $scriptPath,
            '--manifest', $manifestPath,
        ];

        if ($voiceoverJsonPath !== null) {
            $command[] = '--voiceover';
            $command[] = $voiceoverJsonPath;
        }

        $result = Process::path($this->videoDir)->timeout(120)->run($command);

        if (! $result->successful()) {
            throw new RuntimeException(
                'timeline.ts failed (exit ' . $result->exitCode() . '): ' . trim($result->errorOutput())
            );
        }

        return WalkthroughTimeline::fromJson($result->output());
    }

    public function render(string $webmPath, string $storyboardPath, string $outputPath): string
    {
        if (! file_exists($webmPath)) {
            throw new RuntimeException("walkthrough webm not found: {$webmPath}");
        }
        if (! file_exists($storyboardPath)) {
            throw new RuntimeException("storyboard.json not found: {$storyboardPath}");
        }

        $stagingDir = $this->makeStagingDir();

        $stagedName = 'walkthrough.webm';
        $stagedPath = "{$stagingDir}/{$stagedName}";
        if (! copy($webmPath, $stagedPath)) {
            throw new RuntimeException("failed to stage webm into {$stagedPath}");
        }

        try {
            $storyboardJson = file_get_contents($storyboardPath);
            if ($storyboardJson === false) {
                throw new RuntimeException("failed to read storyboard.json: {$storyboardPath}");
            }
            $storyboard = json_decode($storyboardJson, true);
            $props = json_encode([
                'videoUrl' => $stagedName,
                'storyboard' => $storyboard,
                'videoDurationSeconds' => $this->probeDurationSeconds($webmPath),
                'musicTrack' => null,
                // The `tier` prop belongs to the legacy composition
                // (WalkthroughV2); it is pinned here for that composition.
                'tier' => 'reviewer',
            ], JSON_UNESCAPED_SLASHES);

            $result = Process::path($this->videoDir)
                ->timeout(600)
                ->run([
                    'npx', 'remotion', 'render',
                    'src/index.ts', 'WalkthroughV2', $outputPath,
                    '--public-dir=' . $stagingDir . '/',
                    '--props=' . $props,
                ]);

            if (! $result->successful()) {
                throw new RuntimeException(
                    "Remotion render failed (exit {$result->exitCode()}): {$result->errorOutput()}"
                );
            }

            return $outputPath;
        } finally {
            File::deleteDirectory($stagingDir);
        }
    }

    /**
     * Render the v3 cut.
     *
     * Clips are staged into a directory the worker user owns, and the
     * manifest handed to Remotion points at each clip by its name relative
     * to that staging directory (`shots/<id>.webm`), which is passed as
     * `--public-dir`. Absolute paths are deliberately not used: Remotion
     * turns them into `file://` URLs its asset downloader refuses. Nothing
     * under /app/video ever needs to be writable (spec §11).
     *
     * @param  array<string, string>  $clipPaths  shot id => absolute path to its .webm
     * @param  array<string, array{file: string, durationSeconds: float}>|null  $voiceover
     * @param  array<string, mixed>  $theme
     */
    public function renderWalkthrough(
        string $scriptPath,
        string $manifestPath,
        array $clipPaths,
        ?array $voiceover,
        array $theme,
        ?string $publicOrigin,
        string $outputPath,
    ): string {
        // Spec §9: the installation's saved theme row wins over whatever the
        // caller passes, which is only ever the config defaults.
        $theme = ($this->themeResolver ?? app(VideoThemeResolver::class))->resolve($theme);

        $stagingDir = $this->makeStagingDir();

        try {
            $script = $this->readJson($scriptPath, 'script.json');
            $manifest = $this->readJson($manifestPath, 'manifest.json');

            if (! is_dir($stagingDir . '/shots') && ! mkdir($stagingDir . '/shots', 0775, true)) {
                throw new RuntimeException("cannot create staging shots dir in {$stagingDir}");
            }

            $shots = [];
            $missing = [];

            foreach ((array) ($manifest['shots'] ?? []) as $shot) {
                $id = (string) ($shot['id'] ?? '');
                $source = $clipPaths[$id] ?? null;

                if ($source === null || ! file_exists($source)) {
                    Log::channel('yak')->warning('VideoRenderer: shot has no clip on disk', ['shot' => $id]);
                    $missing[] = $id;

                    continue;
                }

                $staged = "{$stagingDir}/shots/{$id}.webm";
                if (! copy($source, $staged)) {
                    throw new RuntimeException("failed to stage clip for shot {$id}");
                }

                // Relative to the staging public dir, not absolute: the
                // composition hands absolute paths to Remotion as `file://`
                // URLs, which its asset downloader refuses. A bare
                // `shots/<id>.webm` resolves through `staticFile()` against
                // `--public-dir`, which is exactly where the clip was staged.
                $shot['clip'] = "shots/{$id}.webm";
                $shots[] = $shot;
            }

            /**
             * The timeline, chapters.json and the QA gate are all computed
             * from the full manifest, so quietly dropping a shot would leave
             * the cut describing itself wrongly. Fail loudly instead.
             */
            if ($missing !== []) {
                throw new RuntimeException(
                    'no clip on disk for manifest shot(s): ' . implode(', ', $missing)
                );
            }

            if ($shots === []) {
                throw new RuntimeException('no shot clips available to render');
            }

            $manifest['shots'] = $shots;

            $voiceover = $this->stageVoiceover($voiceover, $stagingDir);

            $props = json_encode([
                'script' => $script,
                'manifest' => $manifest,
                'voiceover' => $voiceover,
                'theme' => $theme,
                'publicOrigin' => $publicOrigin,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            $result = Process::path($this->videoDir)
                ->timeout(900)
                ->run([
                    'npx', 'remotion', 'render',
                    'src/index.ts', 'WalkthroughV3', $outputPath,
                    '--public-dir=' . $stagingDir . '/',
                    '--props=' . $props,
                ]);

            if (! $result->successful()) {
                throw new RuntimeException(
                    "Remotion render failed (exit {$result->exitCode()}): {$result->errorOutput()}"
                );
            }

            return $outputPath;
        } finally {
            File::deleteDirectory($stagingDir);
        }
    }

    /**
     * Stage voiceover MP3s alongside the clips and rewrite each line to a
     * name relative to the staging public dir.
     *
     * Absolute paths are deliberately not used, for the same reason as the
     * shot clips above: `classifySrc()` turns a leading-slash path into a
     * `file://` url, and Remotion's asset downloader refuses those ("Can
     * only download URLs starting with http:// or https://"). A bare
     * `vo/<id>.mp3` resolves through `staticFile()` against `--public-dir`.
     *
     * Unlike a missing clip, a missing line is dropped rather than fatal:
     * voiceover is best-effort, and the cut is expected to go out
     * captions-only rather than not at all.
     *
     * @param  array<string, array{file: string, durationSeconds: float}>|null  $voiceover
     * @return array<string, array{file: string, durationSeconds: float}>|null
     */
    private function stageVoiceover(?array $voiceover, string $stagingDir): ?array
    {
        if ($voiceover === null || $voiceover === []) {
            return null;
        }

        if (! is_dir($stagingDir . '/vo') && ! mkdir($stagingDir . '/vo', 0775, true)) {
            throw new RuntimeException("cannot create staging vo dir in {$stagingDir}");
        }

        $staged = [];

        foreach ($voiceover as $id => $line) {
            $source = (string) $line['file'];

            if ($source === '' || ! file_exists($source)) {
                Log::channel('yak')->warning('VideoRenderer: voiceover line has no file on disk', ['line' => $id]);

                continue;
            }

            if (! copy($source, "{$stagingDir}/vo/{$id}.mp3")) {
                Log::channel('yak')->warning('VideoRenderer: failed to stage voiceover line', ['line' => $id]);

                continue;
            }

            $line['file'] = "vo/{$id}.mp3";
            $staged[$id] = $line;
        }

        return $staged === [] ? null : $staged;
    }

    /**
     * Create a fresh per-render staging directory under the configured root.
     *
     * The worker user owns this tree; /app/video/public is root-owned in the
     * image, so nothing may be written there.
     */
    private function makeStagingDir(): string
    {
        $root = rtrim((string) config('yak.video.render_staging_path'), '/');
        $dir = $root . '/' . bin2hex(random_bytes(6));

        if (! is_dir($dir) && ! mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("cannot create render staging dir: {$dir}");
        }

        return $dir;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path, string $label): array
    {
        if (! file_exists($path)) {
            throw new RuntimeException("{$label} not found: {$path}");
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded)) {
            throw new RuntimeException("{$label} is not valid JSON: {$path}");
        }

        return $decoded;
    }

    public function probeDurationSeconds(string $webmPath): ?float
    {
        $result = Process::run([
            'ffprobe', '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'default=noprint_wrappers=1:nokey=1',
            $webmPath,
        ]);

        if (! $result->successful()) {
            return null;
        }

        $duration = (float) trim($result->output());

        return $duration > 0 ? $duration : null;
    }

    /**
     * The pixel size of the first video stream, or null when ffprobe cannot read it.
     *
     * @return ?array{width: int, height: int}
     */
    public function probeSize(string $videoPath): ?array
    {
        $result = Process::run([
            'ffprobe', '-v', 'error', '-select_streams', 'v:0',
            '-show_entries', 'stream=width,height',
            '-of', 'csv=s=x:p=0',
            $videoPath,
        ]);

        if (! $result->successful() || ! preg_match('/^(\d+)x(\d+)/', trim($result->output()), $matches)) {
            return null;
        }

        return ['width' => (int) $matches[1], 'height' => (int) $matches[2]];
    }
}
