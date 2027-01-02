<?php

namespace App\Services\Threads\Repos;

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\RepositoryEntry;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadRequesters;
use Illuminate\Support\Collection;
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

    /**
     * Why Yak may not bring the repository into the thread, as the agent reads it, or null when everyone who asked there can
     * open it on GitHub. Work that nobody asked for may bring in only what everyone who sees the thread can open. A repository that is not on Yak has
     * nobody to check: {@see check()} then offers the card that connects it, which gives nothing private away.
     */
    public function refusalForThread(Thread $thread, string $slug): ?string
    {
        $known = $this->known($slug)?->slug;

        if ($known === null) {
            return null;
        }

        return match ($this->entryOf($thread, $known)) {
            RepositoryEntry::Open => null,
            RepositoryEntry::GitHubNotConnected, RepositoryEntry::NoAccount => 'A person in this thread has not connected GitHub, so Yak does not know which repositories they can open. They must connect GitHub first. Say so to the person and do not try another way.',
            RepositoryEntry::NotReadYet => "Yak could not check yet who can open {$slug} on GitHub. Say so to the person, and try again in a few minutes. Do not try another way.",
            RepositoryEntry::Closed => "Not everyone who asked in this thread can open {$slug} on GitHub, so Yak cannot bring it in. Say so to the person and do not try another way.",
        };
    }

    /**
     * The repositories that everyone who asked in the thread can open, for a list that Yak offers the agent to pick from.
     *
     * @param  Collection<int, Repository>  $repositories
     * @return Collection<int, Repository>
     */
    public function openToEveryoneIn(Thread $thread, Collection $repositories): Collection
    {
        $slugs = $this->slugsOpenToEveryoneIn($thread, array_values($repositories->map(fn (Repository $repository): string => $repository->slug)->all()));

        return $repositories->filter(fn (Repository $repository): bool => in_array($repository->slug, $slugs, true))->values();
    }

    /** Whether somebody who asked in the thread has not connected GitHub, which leaves {@see openToEveryoneIn()} empty. */
    public function isSomebodyNotConnectedIn(Thread $thread): bool
    {
        return array_any($this->askedIn($thread), fn (?User $person): bool => $person?->hasLinkedGitHub() !== true);
    }

    /**
     * @param  list<string>  $slugs
     * @return list<string>
     */
    public function slugsOpenToEveryoneIn(Thread $thread, array $slugs): array
    {
        $asked = $this->askedIn($thread);

        return $asked === []
            ? array_values(array_intersect($slugs, app(RepositoryPeople::class)->openToReadersOf($thread)))
            : array_values(array_filter($slugs, fn (string $slug): bool => app(RepositoryPeople::class)->entryForAll($asked, $slug) === RepositoryEntry::Open));
    }

    /**
     * @param  Thread|null  $thread  the thread that asks: only its requesters may learn that a private personal repository exists
     */
    public function check(string $slug, ?Thread $thread = null): RepositoryAccessResult
    {
        $known = $this->known($slug);
        $isInYak = (bool) $known?->is_active;
        // GitHub does not know the short name that a repository can have in Yak.
        $githubName = $known->github_full_name ?? $slug;

        try {
            $covering = $this->github->installationCovering($githubName);

            // A repository on Yak is reached through the installation stored for it, and through no other.
            if ($covering !== null && $known !== null && Repository::installationIdFor($known->slug) !== $covering['id']) {
                $covering = null;
            }

            $facts = $covering === null ? null : $this->github->getRepository($covering['id'], $githubName, isTimeBounded: true);

            // Nobody checked yet who can open a repository that is not on Yak, so a private personal one stays a secret of its owner.
            if ($facts !== null && $known === null && $facts['private'] && $covering['id'] !== (int) config('yak.channels.github.installation_id') && ! $this->isAskedOnlyBy($covering['accountId'], $thread)) {
                $facts = null;
            }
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

        $person = $audience->kind === 'user' ? User::query()->find($audience->id) : null;

        // A repository that the person cannot open on GitHub answers like one that Yak does not know.
        if (! Repository::selectable()->where('slug', $slug)->where('is_active', true)->exists() || ($person !== null && ! app(RepositoryPeople::class)->canSeeSlug($person, $slug))) {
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

    /**
     * Whether everyone who asked in the thread can open the repository. Work that nobody asked for, such as an alert, has no
     * such person: everyone who sees the thread stands in for them, so it never reads a repository that is only somebody's own.
     */
    private function entryOf(Thread $thread, string $slug): RepositoryEntry
    {
        $repositoryPeople = app(RepositoryPeople::class);
        $asked = $this->askedIn($thread);

        if ($asked !== []) {
            return $repositoryPeople->entryForAll($asked, $slug);
        }

        return in_array($slug, $repositoryPeople->openToReadersOf($thread), true) ? RepositoryEntry::Open : RepositoryEntry::Closed;
    }

    /** @return list<User|null> */
    private function askedIn(Thread $thread): array
    {
        return array_values(app(ThreadRequesters::class)->everyoneWhoAskedIn($thread, countsAlerts: false)->pluck('user')->all());
    }

    private function isAskedOnlyBy(int $githubId, ?Thread $thread): bool
    {
        $asked = $thread === null ? [] : $this->askedIn($thread);

        return $asked !== [] && array_all($asked, fn (?User $person): bool => (int) $person?->github_id === $githubId);
    }

    /** The repository of this slug or GitHub name, whatever its case; an active one first. */
    private function known(string $slug): ?Repository
    {
        $lowered = mb_strtolower(trim($slug));

        return Repository::selectable()->withoutVisibilityScope()->where(fn ($match) => $match->whereRaw('lower(slug) = ?', [$lowered])->orWhereRaw('lower(github_full_name) = ?', [$lowered]))->orderByDesc('is_active')->first(['slug', 'github_full_name', 'is_active']);
    }
}
