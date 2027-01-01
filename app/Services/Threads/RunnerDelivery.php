<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Puts the runner bundle the app image carries into a sandbox before a runner starts there. The bundle has
 * two parts with their own versions: `deps` (node_modules, rarely changes) and `src` (the runner's own files).
 * Only a part whose version differs from the sandbox's /opt/yak-runner/.{deps,src}-version is pushed (a missing
 * version file counts as different), a live runner is never swapped out, and one container is delivered to by
 * one caller at a time. A failed push is reported; the runner already in the sandbox (baked into yak-base)
 * still starts when it is whole. One from before held steps then refuses a thread's start line and exits.
 */
class RunnerDelivery
{
    public const RUNNER_DIRECTORY = '/opt/yak-runner';

    private const CACHE_SECONDS = 3600;

    private const RUNNING_EXIT_CODE = 3;

    /** What a runner exits with when it does not know its start line. */
    public const OUTDATED_EXIT_CODE = 2;

    /**
     * Covers the pushes and the unpack, which has its own 300 second timeout.
     */
    private const LOCK_SECONDS = 600;

    /**
     * How long a second caller waits for a delivery in flight. The caller may hold the thread's row lock,
     * so it gives up early and starts only a runner that is already whole; otherwise recovery tries again.
     */
    private const LOCK_WAIT_SECONDS = 30;

    /** What Incus says when a command is meant for a stopped container. */
    private const STOPPED = 'Instance is not running';

    public function __construct(private readonly IncusSandboxManager $sandbox) {}

    /**
     * @return bool false when the sandbox has no whole runner to start
     */
    public function ensure(string $container): bool
    {
        $directory = (string) config('yak.sandbox.runner_bundle_path');
        $deps = $this->bundleVersion($directory, 'deps');
        $src = $this->bundleVersion($directory, 'src');

        if ($deps === null || $src === null) {
            return true;
        }

        $cacheKey = "runner-delivery:{$container}";

        if (Cache::get($cacheKey) === "{$deps}:{$src}") {
            return true;
        }

        try {
            Cache::lock("{$cacheKey}:lock", self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, function () use ($container, $directory, $deps, $src, $cacheKey): void {
                if (Cache::get($cacheKey) === "{$deps}:{$src}") {
                    return;
                }

                [$installedDeps, $installedSrc] = $this->installedVersions($container);
                $pushDeps = $installedDeps !== $deps;
                $pushSrc = $installedSrc !== $src;

                if (($pushDeps || $pushSrc) && ! $this->push($container, $directory, $pushDeps, $pushSrc, $deps, $src)) {
                    return;
                }

                Cache::put($cacheKey, "{$deps}:{$src}", self::CACHE_SECONDS);
            });

            return true;
        } catch (Throwable $exception) {
            // A deploy, an out-of-memory restart or a person can stop a sandbox at any time. The caller tries again later.
            if (str_contains($exception->getMessage(), self::STOPPED)) {
                Log::channel('yak')->warning('Runner bundle not delivered: the sandbox is stopped', ['container' => $container]);

                return false;
            }

            Log::channel('yak')->warning('Runner bundle delivery failed; the sandbox keeps its current runner', [
                'container' => $container,
                'error' => $exception->getMessage(),
            ]);
            report($exception);

            return $this->installedRunnerIsWhole($container);
        }
    }

    /**
     * Delivers to a container that was just made, also when one with the same name had a delivery before. Unlike
     * {@see ensure()}, a whole runner of another version is not enough.
     */
    public function deliverToNew(string $container): bool
    {
        Cache::forget("runner-delivery:{$container}");

        if (! $this->ensure($container)) {
            return false;
        }

        $directory = (string) config('yak.sandbox.runner_bundle_path');
        $versions = [$this->bundleVersion($directory, 'deps'), $this->bundleVersion($directory, 'src')];

        // Without a whole bundle the image carries no runner, as in development, and the one of the template counts.
        return in_array(null, $versions, true) || $this->installedVersions($container) === $versions;
    }

    /**
     * Has the next start look at the sandbox's versions again: the runner there is not the one last delivered.
     */
    public static function forget(Thread $thread): void
    {
        Cache::forget('runner-delivery:' . SandboxReference::of($thread));
    }

    private function installedRunnerIsWhole(string $container): bool
    {
        $directory = self::RUNNER_DIRECTORY;

        try {
            return $this->sandbox->run($container, "test -f {$directory}/runner.mjs && test -d {$directory}/node_modules", timeout: 10, asRoot: true)->successful();
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * The version of one bundle part, or null when the image carries no such part.
     */
    private function bundleVersion(string $directory, string $part): ?string
    {
        $version = is_file("{$directory}/{$part}.version") ? trim((string) file_get_contents("{$directory}/{$part}.version")) : '';

        return $version !== '' && is_file("{$directory}/{$part}.tgz") ? $version : null;
    }

    /**
     * @return array{0: string, 1: string} the sandbox's deps and src versions, empty when absent
     */
    private function installedVersions(string $container): array
    {
        $directory = self::RUNNER_DIRECTORY;
        $command = "printf '%s\\n%s\\n' \"$(cat {$directory}/.deps-version 2>/dev/null)\" \"$(cat {$directory}/.src-version 2>/dev/null)\"";
        $result = $this->sandbox->run($container, $command, timeout: 10, asRoot: true);

        // Incus pushes files into a stopped container too, so without this check only the unpack would fail.
        if (str_contains($result->errorOutput(), self::STOPPED)) {
            throw new RuntimeException('Reading the runner versions failed: ' . trim($result->errorOutput()));
        }

        $lines = explode("\n", $result->output());

        return [trim($lines[0]), trim($lines[1] ?? '')];
    }

    /**
     * @return bool false when a runner is live in the sandbox and the swap was skipped
     */
    private function push(string $container, string $directory, bool $pushDeps, bool $pushSrc, string $deps, string $src): bool
    {
        foreach (['deps' => $pushDeps, 'src' => $pushSrc] as $part => $changed) {
            if ($changed) {
                $this->sandbox->pushFile($container, "{$directory}/{$part}.tgz", "/tmp/yak-runner-{$part}.tgz");
            }
        }

        $result = $this->sandbox->run($container, $this->swapScript($pushDeps, $pushSrc, $deps, $src), timeout: 300, asRoot: true);

        if ($result->exitCode() === self::RUNNING_EXIT_CODE) {
            // A research child shares its parent's sandbox, so another runner can be live; it is never touched.
            return false;
        }

        if (! $result->successful()) {
            throw new RuntimeException('Unpacking the runner bundle failed: ' . trim($result->errorOutput() . $result->output()));
        }

        return true;
    }

    /**
     * Assembles the new directory from hard links to the live one plus the pushed parts, then swaps with two
     * renames, so a failed unpack leaves the old runner and an unchanged part is never copied.
     */
    private function swapScript(bool $pushDeps, bool $pushSrc, string $deps, string $src): string
    {
        $directory = self::RUNNER_DIRECTORY;
        $lines = [
            'set -e',
            "if pgrep -f '[/]opt/yak-runner/runner.mjs' >/dev/null; then rm -f /tmp/yak-runner-deps.tgz /tmp/yak-runner-src.tgz; exit 3; fi",
            "rm -rf {$directory}.new {$directory}.old",
            "if [ -d {$directory} ]; then cp -al {$directory} {$directory}.new; else mkdir -p {$directory}.new; fi",
        ];

        if ($pushDeps) {
            $lines[] = "rm -rf {$directory}.new/node_modules";
            $lines[] = "tar -xzf /tmp/yak-runner-deps.tgz -C {$directory}.new";
            $lines[] = "echo {$deps} > {$directory}.new/.deps-version";
        }

        if ($pushSrc) {
            $lines[] = "find {$directory}.new -mindepth 1 -maxdepth 1 ! -name node_modules ! -name .deps-version -exec rm -rf {} +";
            $lines[] = "tar -xzf /tmp/yak-runner-src.tgz -C {$directory}.new";
            $lines[] = "echo {$src} > {$directory}.new/.src-version";
        }

        $lines[] = "test -f {$directory}.new/runner.mjs && test -d {$directory}.new/node_modules";
        $lines[] = "if [ -d {$directory} ]; then mv {$directory} {$directory}.old; fi";
        $lines[] = "mv {$directory}.new {$directory}";
        $lines[] = "rm -rf {$directory}.old /tmp/yak-runner-deps.tgz /tmp/yak-runner-src.tgz";

        return implode("\n", $lines);
    }
}
