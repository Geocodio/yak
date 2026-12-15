<?php

namespace App\Services\Threads;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;

/**
 * Fingerprint of a file the sandbox template is built from (.yak/setup.sh by default, or
 * .yak/preview.yml), stored with the template so a change on the default branch rebuilds it.
 */
class SetupScriptHash
{
    public const SCRIPT_PATH = '.yak/setup.sh';

    public const PREVIEW_MANIFEST_PATH = '.yak/preview.yml';

    public static function forContents(?string $contents): ?string
    {
        return $contents === null || $contents === '' ? null : hash('sha256', $contents);
    }

    /** Reads the file from a thread's sandbox, or from a container by name. */
    public function forSandbox(Thread|string $containerOrThread, string $path = self::SCRIPT_PATH): ?string
    {
        $result = $containerOrThread instanceof Thread
            ? app(SandboxManager::class)->exec($containerOrThread, ['cat', $path])
            : app(IncusSandboxManager::class)->run($containerOrThread, 'cat ' . escapeshellarg((string) config('yak.sandbox.workspace_path', '/workspace') . '/' . $path), timeout: 30);

        return $result->successful() ? self::forContents($result->output()) : null;
    }

    /** Null when the default branch lacks the file, or GitHub is not configured. */
    public function forDefaultBranch(Repository $repository, string $path = self::SCRIPT_PATH): ?string
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId === 0) {
            return null;
        }

        return self::forContents(app(AppService::class)->getFileContents(
            $installationId,
            $repository->github_full_name,
            $path,
            $repository->default_branch,
        ));
    }
}
