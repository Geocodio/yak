<?php

namespace App\Services\Plugins;

use App\DataTransferObjects\InstalledPlugin;
use App\Services\SkillManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use stdClass;

/**
 * The enabled Claude Code plugins of the app container as one archive for thread and task sandboxes.
 * Every plugin's install folder becomes a top-level folder of the archive. The hash covers each plugin's
 * `name@marketplace` and install path, which carries the version, so it changes when a plugin is
 * enabled, disabled or updated and the archive is rebuilt only then.
 *
 * Claude Code gives hook commands no credential, so every command hook in the bundle is prefixed to read
 * the thread placeholder from YAK_PLUGIN_AUTH_TOKEN as ANTHROPIC_AUTH_TOKEN, which the auth proxy swaps.
 * Setting that variable for the agent itself would sign it in with the token instead of the claude.ai login.
 */
class SandboxPluginBundle
{
    public const SANDBOX_DIRECTORY = '/opt/yak-plugins';

    public const HOOK_CREDENTIAL_PREFIX = 'ANTHROPIC_AUTH_TOKEN="$YAK_PLUGIN_AUTH_TOKEN" ';

    /** Changes the hash, and with it every sandbox's bundle, when the way the archive is built changes. */
    private const FORMAT = 'hook-credentials-1';

    public function __construct(private readonly SkillManager $skills) {}

    public function hash(): ?string
    {
        $folders = $this->folders();

        if ($folders === []) {
            return null;
        }

        return hash('sha256', self::FORMAT . "\n" . implode("\n", array_map(fn (InstalledPlugin $plugin): string => $plugin->key() . ' ' . $plugin->installPath, $folders)));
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

                $this->scopeHookCredentials("{$staging}/{$folder}");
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

    /**
     * Prefixes the command hooks of a copied plugin: those in hooks/hooks.json and in the files or inline
     * object its plugin.json names. Only regular files inside the plugin are rewritten, never a symlink.
     */
    private function scopeHookCredentials(string $plugin): void
    {
        $manifest = $this->readJson($plugin, '.claude-plugin/plugin.json');
        $declared = $manifest->hooks ?? null;
        $files = ['hooks/hooks.json', ...(is_string($declared) ? [$declared] : (is_array($declared) ? $declared : []))];

        foreach (array_unique(array_filter($files, 'is_string')) as $file) {
            $relative = (string) preg_replace('#^\./#', '', $file);
            $hooks = $this->readJson($plugin, $relative);

            if ($hooks !== null && $this->prefixCommands($hooks->hooks ?? null)) {
                $this->writeJson($plugin, $relative, $hooks);
            }
        }

        if ($manifest !== null && $declared instanceof stdClass && $this->prefixCommands($declared->hooks ?? $declared)) {
            $this->writeJson($plugin, '.claude-plugin/plugin.json', $manifest);
        }
    }

    /**
     * The file at a path inside the plugin, or null when it is missing, is not JSON, or the path leaves
     * the plugin or passes through a symlink: writing through one could change files outside the copy.
     */
    private function containedPath(string $plugin, string $relative): ?string
    {
        $base = realpath($plugin);
        $real = realpath("{$plugin}/{$relative}");

        return $base !== false && $real !== false && $real === "{$base}/{$relative}" && is_file($real) ? $real : null;
    }

    /** Decoded as objects, so an empty `{}` is written back as `{}` and not as `[]`. */
    private function readJson(string $plugin, string $relative): ?stdClass
    {
        $path = $this->containedPath($plugin, $relative);
        $decoded = $path === null ? null : json_decode((string) file_get_contents($path));

        return $decoded instanceof stdClass ? $decoded : null;
    }

    private function writeJson(string $plugin, string $relative, stdClass $contents): void
    {
        $path = $this->containedPath($plugin, $relative);

        if ($path !== null) {
            file_put_contents($path, json_encode($contents, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
    }

    /**
     * Prefixes each command hook in place: event name => list of matcher groups, each with a list of hooks.
     * Returns whether any command changed, so a file without one is left byte for byte as it was.
     */
    private function prefixCommands(mixed $events): bool
    {
        $changed = false;

        foreach ($events instanceof stdClass ? get_object_vars($events) : [] as $groups) {
            foreach (is_array($groups) ? $groups : [] as $group) {
                foreach ($group instanceof stdClass && is_array($group->hooks ?? null) ? $group->hooks : [] as $hook) {
                    if ($hook instanceof stdClass && ($hook->type ?? null) === 'command' && is_string($hook->command ?? null) && ! str_starts_with($hook->command, self::HOOK_CREDENTIAL_PREFIX)) {
                        $hook->command = self::HOOK_CREDENTIAL_PREFIX . $hook->command;
                        $changed = true;
                    }
                }
            }
        }

        return $changed;
    }
}
