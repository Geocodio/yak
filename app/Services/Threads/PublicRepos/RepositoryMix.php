<?php

namespace App\Services\Threads\PublicRepos;

use App\Enums\RepositoryRole;
use App\Models\Repository;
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

    public static function publicChanges(string $repo): string
    {
        return "{$repo} is public on GitHub. Add it with role context to read it, and give its work to a sub-thread.";
    }

    public static function separateThread(string $repo): string
    {
        return "Start a separate thread for {$repo}.";
    }

    /**
     * Whether the stored visibility of the repository says public. A slug without a row counts as private, as it does
     * for a thread; an unknown stored value counts as public.
     */
    public function isPublic(string $slug): bool
    {
        return Repository::query()->where('slug', $slug)->first()?->isPublicOnGitHub() === true;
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
     * repositories never share a thread.
     *
     * @param  list<array{repo: string, role: string}>  $extras
     * @return array{primary: string, extras: list<array{repo: string, role: string}>}
     *
     * @throws ValidationException on `repos`
     */
    public function arrange(string $primary, array $extras): array
    {
        $entries = [['repo' => $primary, 'role' => RepositoryRole::Primary->value], ...$extras];
        $isPublic = [];

        foreach ($entries as $entry) {
            $isPublic[$entry['repo']] = $this->isPublic($entry['repo']);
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
