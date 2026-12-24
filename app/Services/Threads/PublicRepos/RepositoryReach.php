<?php

namespace App\Services\Threads\PublicRepos;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The repositories a GitHub token written into a sandbox may name. A token never names a repository of another
 * account, and a session that may use private repositories never names a public one, so it cannot hand out the
 * installation's private access to a public repository.
 */
class RepositoryReach
{
    /** The most repositories GitHub accepts in one token request. */
    public const MAX_NAMES = 500;

    private const CACHE_SECONDS = 600;

    private readonly int $installationId;

    /** @param int|null $installationId the installation the token is for; null for the one in the config */
    public function __construct(private AppService $github, ?int $installationId = null)
    {
        $this->installationId = $installationId ?? (int) config('yak.channels.github.installation_id');
    }

    /**
     * A public repository gives its own name; any other repository gives every non-public repository of the installation.
     *
     * @return list<string> short names, without the owner
     */
    public function namesFor(Repository $repository): array
    {
        if ($repository->isPublicOnGitHub()) {
            return $this->ownNames([$repository->github_full_name ?: $repository->slug]);
        }

        return $this->nonPublicNames();
    }

    /**
     * The private repositories of the installation. The list from GitHub is cached, so what Yak stores as public or
     * unknown is left out after the cache: a repository that turned public a minute ago is not named. Without a list
     * from GitHub, or with more names than a token takes, the private repositories registered in Yak stand in. A personal
     * account gives only what is on both lists: what its owner never added to Yak stays out of every sandbox, and GitHub
     * refuses a token that names a repository the app was taken off.
     *
     * @return list<string> short names, without the owner
     */
    public function nonPublicNames(): array
    {
        $registered = Repository::query()->where('is_workspace', false)->get();
        $knownPublic = $registered->filter(fn (Repository $repository): bool => $repository->isPublicOnGitHub())
            ->map(fn (Repository $repository): string => strtolower($repository->github_full_name ?: $repository->slug))
            ->all();
        $registeredPrivate = $registered->reject(fn (Repository $repository): bool => $repository->isPublicOnGitHub())
            ->map(fn (Repository $repository): string => $repository->github_full_name ?: $repository->slug)
            ->all();

        $isPersonal = $this->installationId !== (int) config('yak.channels.github.installation_id');
        $listed = $this->listedPrivateNames($this->installationId, isCached: ! $isPersonal) ?? $registeredPrivate;

        if ($isPersonal) {
            $listed = array_uintersect($listed, $registeredPrivate, strcasecmp(...));
        }

        $names = $this->ownNames(array_filter($listed, fn (string $fullName): bool => ! in_array(strtolower($fullName), $knownPublic, true)));

        if (count($names) > self::MAX_NAMES) {
            $names = $this->ownNames($registeredPrivate);
        }

        return array_slice($names, 0, self::MAX_NAMES);
    }

    /**
     * Full names of the private repositories GitHub lists, cached; null when GitHub gave no list. An answer with no
     * repository at all counts as no list, because a failed request reads the same way, and is not cached. A personal
     * account is always asked: its owner adds a repository to Yak right after choosing it on GitHub, or takes one away, and
     * an old list would leave the new one out of its own token or name the one that is gone.
     *
     * @return list<string>|null
     */
    private function listedPrivateNames(int $installationId, bool $isCached): ?array
    {
        $key = "repository-reach:private:{$installationId}";
        $cached = $isCached ? Cache::get($key) : null;

        if (is_array($cached)) {
            return array_values($cached);
        }

        try {
            $repositories = $this->github->listInstallationRepositories($installationId);
        } catch (Throwable $exception) {
            Log::warning('Listing the repositories of the installation failed', ['error' => $exception->getMessage()]);

            return null;
        }

        if ($repositories === []) {
            return null;
        }

        $names = array_values(array_map(
            fn (array $repository): string => $repository['full_name'],
            array_filter($repositories, fn (array $repository): bool => $repository['private']),
        ));

        if ($isCached) {
            Cache::put($key, $names, self::CACHE_SECONDS);
        }

        return $names;
    }

    /**
     * Keeps the repositories of the installation's own account.
     *
     * @param  iterable<string>  $fullNames  `owner/name`
     * @return list<string> short names, without the owner
     */
    public function ownNames(iterable $fullNames): array
    {
        $account = $this->accountLogin();
        $names = [];

        foreach ($fullNames as $fullName) {
            [$owner, $name] = array_pad(explode('/', $fullName, 2), 2, '');

            if ($name !== '' && strtolower($owner) === $account) {
                $names[strtolower($name)] ??= $name;
            }
        }

        return array_values($names);
    }

    private function accountLogin(): string
    {
        $installationId = $this->installationId;
        $key = "repository-reach:account:{$installationId}";
        $login = Cache::get($key);

        if (! is_string($login) || $login === '') {
            $login = strtolower($this->github->installationAccountLogin($installationId));

            if ($login === '') {
                throw new RuntimeException("GitHub installation {$installationId} has no account");
            }

            Cache::put($key, $login, self::CACHE_SECONDS);
        }

        return $login;
    }
}
