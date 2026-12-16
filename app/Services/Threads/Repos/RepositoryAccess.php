<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\RepositoryAccessResult;
use App\Models\Repository;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Throwable;

/**
 * Whether Yak may clone a repository into a thread: it must be a known, active
 * repository and the GitHub App must be installed on it. A denial
 * says which of the two is missing.
 */
class RepositoryAccess
{
    private const FRESH_SECONDS = 300;

    public function __construct(private AppService $github) {}

    public function check(string $slug): RepositoryAccessResult
    {
        $lowered = mb_strtolower($slug);
        $known = Repository::selectable()->where(fn ($match) => $match->whereRaw('lower(slug) = ?', [$lowered])->orWhereRaw('lower(github_full_name) = ?', [$lowered]))->orderByDesc('is_active')->first(['slug', 'is_active']);
        $isInYak = (bool) $known?->is_active;

        try {
            $installationId = (int) config('yak.channels.github.installation_id');
            $facts = $this->github->getRepository($installationId, $slug, isTimeBounded: true);
            $facts = $facts !== null && $this->github->isInstalledOn($installationId, $slug) ? $facts : null;
        } catch (Throwable) {
            $facts = null;
        }

        if ($facts === null) {
            return new RepositoryAccessResult(false, "Install the Yak GitHub app on {$slug}, or ask an admin.", RepositoryAccessResult::APP_MISSING);
        }

        if ($isInYak) {
            return new RepositoryAccessResult(true);
        }

        // Anyone who can see the thread sees the card, and may have no access to a private repository on GitHub.
        $isPrivate = (bool) $facts['private'];
        $isInactive = $known !== null;
        $reason = $isInactive ? "{$slug} is switched off in Yak. An admin can turn it back on." : "{$slug} is not connected to Yak yet. An admin can connect it.";

        return new RepositoryAccessResult(false, $reason, $isInactive ? RepositoryAccessResult::INACTIVE : RepositoryAccessResult::NOT_IN_YAK, [
            'description' => $isPrivate ? null : $facts['description'],
            'isPrivate' => $isPrivate,
            'language' => $isPrivate ? null : $facts['language'],
            'defaultBranch' => $isPrivate ? null : $facts['default_branch'],
            'pushedAt' => $isPrivate ? null : $facts['pushed_at'],
        ], $known?->slug);
    }

    /**
     * The same question, answered without waiting for GitHub. The database part is always current; whether GitHub can
     * reach the repository is what a queued job read last. While nothing is read yet, `state` is `loading` and the
     * answer is not allowed, with a reason that says Yak is still checking.
     *
     * @return array{result: RepositoryAccessResult, state: 'loading'|'ready'|'refreshing'|'unreachable'}
     */
    public function lookup(string $slug, RemoteAudience $audience): array
    {
        $denied = new RepositoryAccessResult(false, "Install the Yak GitHub app on {$slug}, or ask an admin.");

        if (! Repository::selectable()->where('slug', $slug)->where('is_active', true)->exists()) {
            return ['result' => $denied, 'state' => 'ready'];
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $fetched = RemoteRead::read(
            "repository-access:{$installationId}:{$slug}",
            self::FRESH_SECONDS,
            static fn (): array => ['isReachable' => app(AppService::class)->getRepository($installationId, $slug, isTimeBounded: true) !== null],
            $audience,
        );

        return match (true) {
            $fetched['data'] !== null => ['result' => $fetched['data']['isReachable'] ? new RepositoryAccessResult(true) : $denied, 'state' => $fetched['state']],
            $fetched['state'] === 'loading' => ['result' => new RepositoryAccessResult(false, "Yak is still checking whether it can reach {$slug}. Try again in a moment."), 'state' => 'loading'],
            default => ['result' => $denied, 'state' => $fetched['state']],
        };
    }
}
