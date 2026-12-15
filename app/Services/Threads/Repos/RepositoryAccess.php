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
 * repository and the GitHub App installation must be able to read it.
 */
class RepositoryAccess
{
    private const FRESH_SECONDS = 300;

    public function __construct(private AppService $github) {}

    public function check(string $slug): RepositoryAccessResult
    {
        $denied = new RepositoryAccessResult(false, "Install the Yak GitHub app on {$slug}, or ask an admin.");

        if (! Repository::selectable()->where('slug', $slug)->where('is_active', true)->exists()) {
            return $denied;
        }

        try {
            $reachable = $this->github->getRepository((int) config('yak.channels.github.installation_id'), $slug, isTimeBounded: true) !== null;
        } catch (Throwable) {
            $reachable = false;
        }

        return $reachable ? new RepositoryAccessResult(true) : $denied;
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
