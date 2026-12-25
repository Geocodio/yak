<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\RepositoryRole;
use App\Models\Repository;
use App\Models\Thread;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Which repositories may work together in one thread. A public repository never shares a thread's changes with
 * another repository: it gets a thread of its own, or joins a private thread as context to be read. The stored
 * visibility decides; GitHub is never asked here.
 */
class RepositoryMix
{
    public const ONE_THREAD_EACH = 'Start one thread for each public repo.';

    public const SUB_THREADS_STAY = 'This thread works in a public repo, so its sub-threads work there too.';

    public const LIMITED_THREAD_HAS_NO_EXTRAS = 'This thread works in a public repo, so it works in no other repo.';

    public const AUTOMATION_CHECK = 'An automation on a public repo cannot check a connection.';

    /**
     * Whether a sub-thread was refused because its limited parent works in another repo. A public sub-thread of a
     * parent without limits is the road the limits are for, and is not refused.
     */
    public static function isRefusedSubThread(Thread $thread): bool
    {
        if (! $thread->isChild() || ! $thread->hasPublicRepoLimits()) {
            return false;
        }

        $parent = Thread::query()->withoutGlobalScopes()->find($thread->parent_thread_id);

        return $parent !== null && $parent->hasPublicRepoLimits() && strcasecmp($parent->repo, $thread->repo) !== 0;
    }

    /**
     * Whether text of `$from` goes from private work into a public repository. Yak then adds no name of a person or of
     * the private thread to it.
     */
    public static function leavesPrivateWork(Thread $from, Thread $to): bool
    {
        return $to->hasPublicRepoLimits() && ! $from->hasPublicRepoLimits();
    }

    public static function publicChanges(string $repo): string
    {
        return "{$repo} counts as public. Add it with role context to read it, and give its work to a sub-thread.";
    }

    public static function separateThread(string $repo): string
    {
        return "Start a separate thread for {$repo}.";
    }

    /**
     * Whether the stored visibility of the repository says public, or is unknown. A name without a repository counts as
     * public here: nobody registered it, so nothing says it is private. Names are compared
     * without regard to case. The workspace never counts.
     */
    public function isPublic(string $slug): bool
    {
        return $this->publicOf([$slug]) !== [];
    }

    /**
     * The names among `$slugs`, as given, that count as public, found with one query.
     *
     * @param  array<int, string>  $slugs
     * @return list<string>
     */
    public function publicOf(array $slugs): array
    {
        return Repository::publicAmongSlugs($slugs);
    }

    /**
     * The refusal for the first repository in another GitHub account than `$primary`, or null. A sandbox holds the git
     * token of one installation, so work in a personal account and in the company's each get their own thread. A
     * repository that is not on Yak has no known account and is not refused here, and the workspace belongs to no
     * account. Names are compared without regard to case, and found with one query.
     */
    public function otherAccount(string $primary, string ...$slugs): ?string
    {
        if ($primary === Repository::WORKSPACE_SLUG && $slugs !== []) {
            return $this->otherAccount(...$slugs);
        }

        if ($slugs === []) {
            return null;
        }

        $installations = Repository::query()->withoutVisibilityScope()
            ->whereIn(DB::raw('lower(slug)'), array_map(mb_strtolower(...), [$primary, ...$slugs]))
            ->get(['slug', 'github_installation_id'])
            ->mapWithKeys(fn (Repository $repository): array => [mb_strtolower($repository->slug) => $repository->github_installation_id]);
        $other = array_find($slugs, fn (string $slug): bool => $installations->has(mb_strtolower($slug)) && $installations->get(mb_strtolower($slug)) !== $installations->get(mb_strtolower($primary)));

        return $other === null ? null : "{$other} belongs to another GitHub account. Start a new thread for it.";
    }

    /**
     * {@see otherAccount()} for repositories that join a thread. One that started without a repository takes the account
     * of the first one that joined.
     */
    public function otherAccountInThread(Thread $thread, string ...$slugs): ?string
    {
        $held = array_find([$thread->repo, ...$thread->repositories()->orderBy('id')->pluck('repo')->all()], fn (string $slug): bool => $slug !== Repository::WORKSPACE_SLUG);

        return $this->otherAccount($held ?? Repository::WORKSPACE_SLUG, ...$slugs);
    }

    /**
     * The refusal for an automation that reads a connection and works in a public repository, or null.
     */
    public function automationCheckRefusal(?string $repository, bool $hasCheck): ?string
    {
        return $hasCheck && $repository !== null && $this->isPublic($repository) ? self::AUTOMATION_CHECK : null;
    }

    /**
     * One public repository alone is a limited thread. A public repository with private ones joins as context, and the
     * first private one in the order given becomes the primary; the rest keep their order and roles. Two public
     * repositories never share a thread, and neither do two GitHub accounts.
     *
     * @param  list<array{repo: string, role: string}>  $extras
     * @return array{primary: string, extras: list<array{repo: string, role: string}>}
     *
     * @throws ValidationException on `repos`
     */
    public function arrange(string $primary, array $extras): array
    {
        $otherAccount = $this->otherAccount($primary, ...array_column($extras, 'repo'));

        if ($otherAccount !== null) {
            throw ValidationException::withMessages(['repos' => $otherAccount]);
        }

        $entries = [['repo' => $primary, 'role' => RepositoryRole::Primary->value], ...$extras];
        $publicSlugs = $this->publicOf(array_column($entries, 'repo'));
        $isPublic = [];

        foreach ($entries as $entry) {
            $isPublic[$entry['repo']] = in_array($entry['repo'], $publicSlugs, true);
        }

        $publicCount = count(array_filter($isPublic));

        if ($publicCount > 1) {
            throw ValidationException::withMessages(['repos' => self::ONE_THREAD_EACH]);
        }

        if ($publicCount === 0 || $publicCount === count($isPublic)) {
            return ['primary' => $primary, 'extras' => $extras];
        }

        $primaryEntry = null;
        $rest = [];

        foreach ($entries as $entry) {
            if ($primaryEntry === null && ! $isPublic[$entry['repo']]) {
                $primaryEntry = $entry;
            } else {
                $rest[] = $isPublic[$entry['repo']] ? ['repo' => $entry['repo'], 'role' => RepositoryRole::Context->value] : $entry;
            }
        }

        return ['primary' => $primaryEntry['repo'] ?? $primary, 'extras' => $rest];
    }
}
