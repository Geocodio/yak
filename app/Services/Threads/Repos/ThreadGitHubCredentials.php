<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\AppService;
use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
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
 * Gives a thread sandbox GitHub tokens limited to the repositories of the
 * thread; the read-only one also covers the repositories its open research sub-threads look at. The git credential helper holds a token with contents write (the
 * sandbox pushes work in progress), the agent's `gh` wrapper a read-only one
 * that can also edit pull requests, so the agent updates its own PR's title
 * and description.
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

        $gitPermissions = ['contents' => 'write', 'metadata' => 'read'];

        // GitHub rejects a push that touches .github/workflows/ unless the token holds workflows write,
        // and refuses to mint a token asking for a permission the installation has not accepted.
        if (($this->github->installationPermissions($installationId)['workflows'] ?? null) === 'write') {
            $gitPermissions['workflows'] = 'write';
        }

        $gitToken = $this->github->getScopedInstallationToken($installationId, $names, $gitPermissions);
        $ghToken = $this->github->getReadOnlyInstallationToken($installationId, [...$names, ...$this->researchRepositoryNames($thread, $names)], ['pull_requests']);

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
        $slugs = $thread->repositories()->pluck('repo')->all();

        if ($slugs === []) {
            $slugs = [$thread->repo];
        }

        return array_values(array_unique(array_map(fn (string $slug): string => Str::afterLast(Repository::githubNameFor($slug), '/'), $slugs)));
    }

    /**
     * Repositories that open research sub-threads look at. Only the read-only token covers them.
     *
     * @param  list<string>  $own
     * @return list<string>
     */
    private function researchRepositoryNames(Thread $thread, array $own): array
    {
        $slugs = Thread::query()->withoutGlobalScopes()
            ->where('parent_thread_id', $thread->id)
            ->where('kind', ThreadKind::Research)
            ->where('status', ThreadStatus::Open)
            ->whereNotNull('repo')
            ->pluck('repo')
            ->all();

        return array_values(array_diff(array_unique(array_map(fn (string $slug): string => Str::afterLast(Repository::githubNameFor($slug), '/'), $slugs)), $own));
    }

    private function writeTokenFile(Thread $thread, string $path, string $token): void
    {
        $written = $this->sandboxes->exec($thread, ['sh', '-c', 'mkdir -p "$(dirname "$1")" && umask 077 && cat > "$1"', 'sh', $path], stdin: $token);

        if ($written->failed()) {
            throw new RuntimeException('Could not write a GitHub token into the sandbox');
        }
    }
}
