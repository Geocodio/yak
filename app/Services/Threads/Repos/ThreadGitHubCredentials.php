<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Gives a thread sandbox its GitHub tokens. The git credential helper holds
 * a token with contents write limited to the thread's repositories (the
 * sandbox pushes work in progress). The agent's `gh` wrapper holds the
 * installation-wide agent token, which writes issues and pull requests and
 * reads everything else (see AppService::getAgentInstallationToken).
 * Token values travel on stdin only and never appear in a command line.
 */
class ThreadGitHubCredentials
{
    private const GIT_TOKEN_FILE = '/home/yak/.config/yak/git-token';

    private const GH_TOKEN_FILE = '/home/yak/.config/yak/gh-token';

    /** Installation tokens live an hour; anything older than this is replaced before Yak or Claude pushes. */
    private const FRESH_SECONDS = 45 * 60;

    private const CREDENTIAL_HELPER = '!f() { echo protocol=https; echo host=github.com; echo username=x-access-token; echo "password=$(cat ' . self::GIT_TOKEN_FILE . ')"; }; f';

    public function __construct(private AppService $github, private SandboxManager $sandboxes) {}

    public function install(Thread $thread): void
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId === 0) {
            return;
        }

        $names = $this->repositoryNames($thread);

        // A thread that works only in the workspace has no repository to give tokens for.
        if ($names === []) {
            return;
        }

        $gitPermissions = ['contents' => 'write', 'metadata' => 'read'];

        // GitHub rejects a push that touches .github/workflows/ unless the token holds workflows write,
        // and refuses to mint a token asking for a permission the installation has not accepted.
        if (($this->github->installationPermissions($installationId)['workflows'] ?? null) === 'write') {
            $gitPermissions['workflows'] = 'write';
        }

        $gitToken = $this->github->getScopedInstallationToken($installationId, $names, $gitPermissions);
        $ghToken = $this->github->getAgentInstallationToken($installationId);

        $this->writeTokenFile($thread, self::GIT_TOKEN_FILE, $gitToken);
        $this->writeTokenFile($thread, self::GH_TOKEN_FILE, $ghToken);

        $configured = $this->sandboxes->exec($thread, ['git', 'config', '--global', 'credential.https://github.com.helper', self::CREDENTIAL_HELPER]);

        if ($configured->failed()) {
            throw new RuntimeException('Could not configure the git credential helper in the sandbox');
        }

        Cache::put($this->freshKey($thread), true, self::FRESH_SECONDS);
    }

    /**
     * Mints new tokens when the ones in the sandbox may have expired, so a push long after the last turn or
     * restore still authenticates. Only a real sandbox holds tokens.
     */
    public function ensureFresh(Thread $thread): void
    {
        if (! $this->sandboxes instanceof IncusThreadSandboxManager || Cache::has($this->freshKey($thread))) {
            return;
        }

        try {
            $this->install($thread);
        } catch (Throwable $exception) {
            // The current token may still work; the push reports its own failure if it does not.
            Log::warning('Refreshing the sandbox GitHub token failed', ['thread' => $thread->id, 'error' => $exception->getMessage()]);
        }
    }

    /** Makes the next ensureFresh mint new tokens, so a permission granted since the last mint takes effect. */
    public function expire(Thread $thread): void
    {
        Cache::forget($this->freshKey($thread));
    }

    private function freshKey(Thread $thread): string
    {
        return "thread-git-token-fresh:{$thread->id}";
    }

    /** Mints fresh tokens, for a repository added to a running thread. */
    public function refresh(Thread $thread): void
    {
        $this->install($thread);
    }

    /**
     * @return list<string>
     */
    private function repositoryNames(Thread $thread): array
    {
        $slugs = array_values(array_filter(
            $thread->repositories()->pluck('repo')->all() ?: [$thread->repo],
            fn (string $slug): bool => $slug !== Repository::WORKSPACE_SLUG,
        ));

        return array_values(array_unique(array_map(fn (string $slug): string => Str::afterLast(Repository::githubNameFor($slug), '/'), $slugs)));
    }

    private function writeTokenFile(Thread $thread, string $path, string $token): void
    {
        $written = $this->sandboxes->exec($thread, ['sh', '-c', 'mkdir -p "$(dirname "$1")" && umask 077 && cat > "$1"', 'sh', $path], stdin: $token);

        if ($written->failed()) {
            throw new RuntimeException('Could not write a GitHub token into the sandbox');
        }
    }
}
