<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * The repository of LocalGitSandboxManager, made once per process and copied for each test.
 */
class TeleportGitTemplate
{
    private static ?string $template = null;

    public static function copyTo(string $tempDir): LocalGitSandboxManager
    {
        if (self::$template === null) {
            self::$template = sys_get_temp_dir() . '/yak-teleport-template-' . uniqid();
            LocalGitSandboxManager::withRepository(self::$template);
            register_shutdown_function(static fn (string $path) => exec('rm -rf ' . escapeshellarg($path)), self::$template);
        }

        File::ensureDirectoryExists(dirname($tempDir));
        Process::run(['cp', '-a', self::$template, $tempDir])->throw();

        $config = "{$tempDir}/workspace/.git/config";
        File::put($config, str_replace(self::$template, $tempDir, File::get($config)));

        $git = new LocalGitSandboxManager;
        $git->bare = "{$tempDir}/origin.git";
        $git->workspace = "{$tempDir}/workspace";

        return $git;
    }
}
