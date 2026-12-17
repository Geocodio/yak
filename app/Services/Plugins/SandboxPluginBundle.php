<?php

namespace App\Services\Plugins;

use App\DataTransferObjects\InstalledPlugin;
use App\Services\SkillManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * The enabled Claude Code plugins of the app container as one archive for thread and task sandboxes.
 * Every plugin's install folder becomes a top-level folder of the archive. The hash covers each plugin's
 * `name@marketplace` and install path, which carries the version, so it changes when a plugin is
 * enabled, disabled or updated and the archive is rebuilt only then.
 */
class SandboxPluginBundle
{
    public const SANDBOX_DIRECTORY = '/opt/yak-plugins';

    public function __construct(private readonly SkillManager $skills) {}

    public function hash(): ?string
    {
        $folders = $this->folders();

        if ($folders === []) {
            return null;
        }

        return hash('sha256', implode("\n", array_map(fn (InstalledPlugin $plugin): string => $plugin->key() . ' ' . $plugin->installPath, $folders)));
    }

    /**
     * The archive for the current hash, built when it is not there yet.
     */
    public function archivePath(): ?string
    {
        $hash = $this->hash();

        if ($hash === null) {
            return null;
        }

        $directory = storage_path('app/sandbox-plugins');
        $archive = "{$directory}/{$hash}.tar.gz";

        if (is_file($archive)) {
            return $archive;
        }

        $this->build($directory, $archive);

        return $archive;
    }

    /**
     * @return list<array{type: 'local', path: string}>
     */
    public function pluginPaths(): array
    {
        return array_map(
            fn (string $folder): array => ['type' => 'local', 'path' => self::SANDBOX_DIRECTORY . '/' . $folder],
            array_keys($this->folders()),
        );
    }

    /**
     * Folder name in the archive => the plugin installed there, sorted by folder name.
     *
     * @return array<string, InstalledPlugin>
     */
    private function folders(): array
    {
        $enabled = $this->skills->listInstalled()
            ->filter(fn (InstalledPlugin $plugin): bool => $plugin->enabled && $plugin->installPath !== '' && is_dir($plugin->installPath) && ! $this->isTurnedOff($plugin))
            ->groupBy(fn (InstalledPlugin $plugin): string => $plugin->key())
            ->map(fn ($installs): InstalledPlugin => $installs->firstWhere('scope', 'user') ?? $installs->firstOrFail())
            ->sortKeys();

        $shortNameCounts = $enabled->countBy(fn (InstalledPlugin $plugin): string => $plugin->name);
        $folders = [];

        foreach ($enabled as $plugin) {
            $folders[$shortNameCounts[$plugin->name] > 1 ? "{$plugin->name}-{$plugin->marketplace}" : $plugin->name] = $plugin;
        }

        ksort($folders);

        return $folders;
    }

    /** The Claude settings file lists a plugin the person switched off with `false`. */
    private function isTurnedOff(InstalledPlugin $plugin): bool
    {
        $path = dirname((string) config('yak.plugins_dir')) . '/settings.json';
        $settings = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($settings) && ($settings['enabledPlugins'][$plugin->key()] ?? null) === false;
    }

    private function build(string $directory, string $archive): void
    {
        $staging = "{$directory}/staging-" . uniqid();
        File::ensureDirectoryExists($staging);

        try {
            // Symlinks inside a plugin stay links, never followed: one pointing outside its folder must not copy host files into sandboxes.
            foreach ($this->folders() as $folder => $plugin) {
                $copy = Process::timeout(120)->run(['cp', '-R', (string) realpath($plugin->installPath), "{$staging}/{$folder}"]);

                if ($copy->failed()) {
                    throw new RuntimeException('Copying a plugin for the sandbox bundle failed: ' . trim($copy->errorOutput()));
                }
            }

            $temporary = "{$archive}." . uniqid() . '.tmp';
            $result = Process::timeout(120)->run(['tar', '-czf', $temporary, '-C', $staging, '.']);

            if ($result->failed()) {
                throw new RuntimeException('Bundling the plugins failed: ' . trim($result->errorOutput()));
            }

            rename($temporary, $archive);

            foreach (glob("{$directory}/*.tar.gz") ?: [] as $stale) {
                if ($stale !== $archive) {
                    @unlink($stale);
                }
            }
        } finally {
            File::deleteDirectory($staging);
        }
    }
}
