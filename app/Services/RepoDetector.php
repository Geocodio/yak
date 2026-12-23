<?php

namespace App\Services;

use App\DataTransferObjects\RepoDetectionResult;
use App\DataTransferObjects\TaskDescription;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use App\Support\RepositoryMention;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class RepoDetector
{
    /** Said as `--repo=none`, they start a thread in the workspace. */
    private const NO_REPOSITORY_WORDS = ['none', 'no-repo', Repository::WORKSPACE_SLUG];

    /**
     * A name without an owner that can be a repository. One with a dot is a file, such as `deploy.sh`, unless it ends like
     * the address of a website, as `geocod.io` does.
     */
    private const string NAME_ALONE = '/^[\w\-]+(?:\.[\w\-]+)*\.(?:com|org|net|io|dev|app|ai|co|cloud|site|page|eu)$|^[\w\-]+$/i';

    public function __construct(
        private readonly RepoRouter $router = new RepoRouter,
    ) {}

    /**
     * The active repositories that the asker can open. A request without a person, such as a Sentry alert, sees all.
     *
     * @return Builder<Repository>
     */
    public static function activeFor(?User $asker): Builder
    {
        $query = Repository::selectable()->where('is_active', true);

        if ($asker !== null) {
            app(RepositoryPeople::class)->scopeRepositories($query, $asker);
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    public static function activeSlugsFor(?User $asker): array
    {
        return array_values(array_map(strval(...), self::activeFor($asker)->orderBy('slug')->pluck('slug')->all()));
    }

    /**
     * Everything here holds only what the asker can open. A name they cannot open reads like one that Yak does not have, so
     * an answer never says that a closed repository exists. A repository that a mapping gives is for the caller to check.
     */
    public function detect(TaskDescription $description, ?User $asker = null): RepoDetectionResult
    {
        // 1. Explicit mention: parsed by input driver or --repo= in body
        $explicitSlug = $description->repository ?? $this->detectRepoFlag($description->body);

        if ($explicitSlug !== null && in_array(strtolower($explicitSlug), self::NO_REPOSITORY_WORDS, true)) {
            return RepoDetectionResult::resolved([Repository::workspace()], isNamed: true);
        }

        if ($explicitSlug !== null) {
            $matching = self::matching($explicitSlug, $asker);

            if (count($matching) === 1) {
                return RepoDetectionResult::resolved($matching, isNamed: true);
            }

            if ($asker !== null && count($matching) > 1 && self::canAskBack($description)) {
                return RepoDetectionResult::needsClarification($matching);
            }

            if ($asker !== null && $this->isCertainlyRepository($explicitSlug, $description, $asker)) {
                return RepoDetectionResult::notFound($explicitSlug);
            }

            // A name on its own can be one that the asker cannot open, so Yak asks instead of working somewhere else, but
            // not about a path or a file: `in README.md: ...`.
            $isAskable = $asker !== null && $description->opensWithRepository && preg_match(self::NAME_ALONE, $explicitSlug) === 1 && self::canAskBack($description);
            $options = $isAskable ? array_values(self::activeFor($asker)->get()->all()) : [];

            if ($options !== []) {
                return RepoDetectionResult::needsClarification($options);
            }
        }

        // 1b. Multi-repo detection from body text
        $multiRepos = $this->detectMultipleRepos($description->body, $asker);
        if (count($multiRepos) > 1) {
            return RepoDetectionResult::resolved($multiRepos);
        }

        // 2. Sentry project mapping
        $sentryProject = $description->metadata['sentry_project'] ?? null;
        if ($sentryProject !== null && $sentryProject !== '') {
            $repo = Repository::forSentryProject((string) $sentryProject)
                ->where('is_active', true)
                ->first();

            if ($repo !== null) {
                return RepoDetectionResult::resolved([$repo]);
            }
        }

        // 3. Fallback logic
        $activeRepos = self::activeFor($asker)->get();

        if ($activeRepos->count() === 0) {
            return RepoDetectionResult::unresolved();
        }

        // Single active repo — always use it
        /** @var Repository $singleRepo */
        $singleRepo = $activeRepos->first();
        if ($activeRepos->count() === 1) {
            return RepoDetectionResult::resolved([$singleRepo]);
        }

        // Multi-repo, no explicit mention — ask Haiku to pick the best match from
        // the natural language description.
        $routed = $this->router->route($description->body, $activeRepos);
        if ($routed !== null) {
            return RepoDetectionResult::resolved([$routed]);
        }

        // Slack, Linear, and email low-confidence: ask the user in the thread,
        // the session, or (for email) the Yak thread page.
        if (self::canAskBack($description)) {
            return RepoDetectionResult::needsClarification(array_values($activeRepos->all()));
        }

        // Non-Slack: use default repo
        $defaultRepo = $activeRepos->where('is_default', true)->first();
        if ($defaultRepo !== null) {
            return RepoDetectionResult::resolved([$defaultRepo]);
        }

        return RepoDetectionResult::unresolved();
    }

    /**
     * Detect --repo= flag in message text.
     */
    private function detectRepoFlag(string $text): ?string
    {
        if (preg_match('/--repo=(' . RepositoryMention::NAME . ')/i', $text, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * The repository that the asker can open with this name in Yak, on GitHub, or in Yak before it was renamed. A name
     * without its owner is enough when only one repository has it.
     */
    public static function named(string $name, ?User $asker): ?Repository
    {
        $matching = self::matching($name, $asker);

        return count($matching) === 1 ? $matching[0] : null;
    }

    /**
     * Every repository that the asker can open and that this name can mean: the one with exactly this name, or all that
     * have it after their owner.
     *
     * @return list<Repository>
     */
    public static function matching(string $name, ?User $asker): array
    {
        $lowered = mb_strtolower($name);

        $exact = self::activeFor($asker)
            ->where(fn (Builder $match) => $match
                ->whereRaw('lower(slug) = ?', [$lowered])
                ->orWhereRaw('lower(github_full_name) = ?', [$lowered])
                ->orWhereHas('slugAliases', fn (Builder $alias) => $alias->whereRaw('lower(slug) = ?', [$lowered])))
            ->orderByRaw('case when lower(slug) = ? then 0 else 1 end', [$lowered])
            ->first();

        return $exact !== null ? [$exact] : array_values(self::activeFor($asker)->get()->filter(fn (Repository $repository): bool => mb_strtolower(Str::afterLast($repository->slug, '/')) === $lowered)->all());
    }

    /** Whether Yak can ask on this channel which repository was meant. */
    private static function canAskBack(TaskDescription $description): bool
    {
        return in_array($description->channel, ['slack', 'linear', 'email'], true);
    }

    /**
     * Whether a name that Yak did not find was meant as a repository: `in short: ...` and `in app/Models: ...` read the
     * same as a request. The `--repo=` flag and a `repo:` line of a Linear issue say so, and so does an owner that the asker
     * knows from their repositories.
     */
    private function isCertainlyRepository(string $name, TaskDescription $description, User $asker): bool
    {
        if ($description->repository === null || ($description->channel === 'linear' && ($description->opensWithRepository || str_contains($name, '/')))) {
            return true;
        }

        $owner = mb_strtolower(Str::before($name, '/'));

        return str_contains($name, '/') && self::activeFor($asker)->pluck('github_full_name')->contains(fn (?string $fullName): bool => mb_strtolower(Str::before((string) $fullName, '/')) === $owner);
    }

    /**
     * Detect multiple active repo slugs mentioned in text.
     *
     * @return list<Repository>
     */
    private function detectMultipleRepos(string $text, ?User $asker): array
    {
        $activeRepos = self::activeFor($asker)->get();
        $foundSlugs = [];

        foreach ($activeRepos as $repo) {
            if (preg_match('/\b' . preg_quote($repo->slug, '/') . '\b/i', $text)) {
                $foundSlugs[] = $repo->slug;
            }
        }

        if (count($foundSlugs) > 1) {
            return array_values($activeRepos->whereIn('slug', $foundSlugs)->all());
        }

        return [];
    }
}
