<?php

namespace App\Services\Threads\Files;

use App\Enums\FileScope;
use App\Models\Thread;

/**
 * Maps a requested path to an absolute sandbox path inside the scope root.
 * The path is refused before anything runs when it is empty, carries a NUL
 * byte, has a `..` segment or leaves the root. Symlinks are checked in the
 * sandbox by SandboxFiles, which is the only place that can see them.
 */
class SandboxPath
{
    /** `$repo` names one of the thread's repositories; null means the primary one. */
    public static function root(Thread $thread, FileScope $scope, ?string $repo = null): string
    {
        $workspace = rtrim((string) config('yak.sandbox.workspace_path'), '/');

        if ($scope === FileScope::Sandbox) {
            return '/';
        }

        // The primary repository is cloned into its recorded sandbox_path (the workspace itself).
        $query = $repo === null ? $thread->primaryRepository() : $thread->repositories()->where('repo', $repo);

        return rtrim((string) ($query->value('sandbox_path') ?? $workspace), '/') ?: $workspace;
    }

    public static function resolve(Thread $thread, FileScope $scope, string $path, ?string $repo = null): string
    {
        if ($path === '') {
            throw new InvalidFilePath('A file path is required.');
        }

        if (str_contains($path, "\0")) {
            throw new InvalidFilePath('The path contains a NUL byte.');
        }

        $root = self::root($thread, $scope, $repo);
        $isAbsolute = str_starts_with($path, '/');
        $segments = [];

        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                throw new InvalidFilePath('The path may not contain "..".');
            }

            if ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        $joined = '/' . implode('/', $segments);
        $absolute = $isAbsolute ? $joined : rtrim($root, '/') . $joined;

        if (! self::isWithin($absolute, $root)) {
            throw new InvalidFilePath('The path is outside the allowed folder.');
        }

        self::assertNotLocked($absolute);

        return $absolute;
    }

    /**
     * Folders that hold GitHub sign-ins (`/home/yak/.config/yak`) and process secrets (`/proc`), by path and with the
     * reason shown. The sandbox shell repeats the check on the real path, which sees through symlinks.
     */
    public const LOCKED = [
        '/home/yak/.config/yak' => 'Yak keeps GitHub sign-ins here.',
        '/proc' => 'Running processes keep their secrets here.',
    ];

    public static function assertNotLocked(string $absolute): void
    {
        foreach (self::LOCKED as $folder => $reason) {
            if (self::isWithin($absolute, $folder)) {
                throw new LockedFilePath($reason);
            }
        }
    }

    /** Files Yak's own shell runs at login: an editor write there would run as `yak`, which holds the GitHub sign-ins. */
    public const SHELL_STARTUP_FILES = ['.profile', '.bash_profile', '.bash_login', '.bashrc', '.bash_aliases', '.bash_logout', '.zshrc', '.zshenv', '.zprofile', '.zlogin'];

    /** The shell test the sandbox repeats on the real path of a write, so a symlink does not get past it. */
    public static function protectedShellPattern(): string
    {
        $files = array_map(fn (string $name): string => escapeshellarg('/home/yak/' . $name), self::SHELL_STARTUP_FILES);

        return implode('|', [...$files, "'/home/yak/.config'", "'/home/yak/.config/'*", "'/home/yak/.ssh'", "'/home/yak/.ssh/'*"]);
    }

    /** The editor never writes a shell startup file or anything under ~/.config. */
    public static function assertEditable(string $absolute): void
    {
        if (self::isProtected($absolute)) {
            throw new LockedFilePath('Yak keeps shell startup files and settings out of the editor.');
        }
    }

    public static function isProtected(string $absolute): bool
    {
        return in_array($absolute, array_map(fn (string $name): string => '/home/yak/' . $name, self::SHELL_STARTUP_FILES), true)
            || self::isWithin($absolute, '/home/yak/.config')
            || self::isWithin($absolute, '/home/yak/.ssh');
    }

    /** Like resolve(), but an empty path means the scope root. */
    public static function resolveDirectory(Thread $thread, FileScope $scope, string $path, ?string $repo = null): string
    {
        return $path === '' ? self::root($thread, $scope, $repo) : self::resolve($thread, $scope, $path, $repo);
    }

    public static function isWritable(string $absolute): bool
    {
        $workspace = rtrim((string) config('yak.sandbox.workspace_path'), '/');

        return ! self::isProtected($absolute) && (self::isWithin($absolute, '/home/yak') || self::isWithin($absolute, $workspace));
    }

    /** The path as the browser shows it: relative to the repo root in repo scope, absolute otherwise. */
    public static function display(Thread $thread, FileScope $scope, string $absolute, ?string $repo = null): string
    {
        if ($scope === FileScope::Sandbox) {
            return $absolute;
        }

        return ltrim(substr($absolute, strlen(rtrim(self::root($thread, $scope, $repo), '/'))), '/');
    }

    private static function isWithin(string $absolute, string $root): bool
    {
        $root = rtrim($root, '/');

        return $root === '' || $absolute === $root || str_starts_with($absolute, $root . '/');
    }
}
