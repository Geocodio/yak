<?php

namespace App\Services;

use App\DataTransferObjects\RepoDetectionResult;
use App\DataTransferObjects\TaskDescription;
use App\Models\Repository;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Database\Eloquent\Builder;

class RepoDetector
{
    /** Said as `--repo=none`, they start a thread in the workspace. */
    private const NO_REPOSITORY_WORDS = ['none', 'no-repo', Repository::WORKSPACE_SLUG];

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
     * Names the person typed, or that a mapping gives, stay as they are for the caller to check against the asker. What
     * Yak picks for them, through the default, the router and the list to choose from, holds only what the asker can open.
     */
    public function detect(TaskDescription $description, ?User $asker = null): RepoDetectionResult
    {
        // 1. Explicit mention: parsed by input driver or --repo= in body
        $explicitSlug = $description->repository ?? $this->detectRepoFlag($description->body);

        if ($explicitSlug !== null && in_array(strtolower($explicitSlug), self::NO_REPOSITORY_WORDS, true)) {
            return RepoDetectionResult::resolved([Repository::workspace()]);
        }

        if ($explicitSlug !== null) {
            $repo = Repository::selectable()->where('slug', $explicitSlug)
                ->where('is_active', true)
                ->first();

            if ($repo !== null) {
                return RepoDetectionResult::resolved([$repo]);
            }
        }

        // 1b. Multi-repo detection from body text
        $multiRepos = $this->detectMultipleRepos($description->body);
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
        if (in_array($description->channel, ['slack', 'linear', 'email'], true)) {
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
        if (preg_match('/--repo=([\w\-\/]+)/i', $text, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Detect multiple active repo slugs mentioned in text.
     *
     * @return list<Repository>
     */
    private function detectMultipleRepos(string $text): array
    {
        $activeRepos = Repository::selectable()->where('is_active', true)->get();
        $foundSlugs = [];

        foreach ($activeRepos as $repo) {
            if (preg_match('/\b' . preg_quote($repo->slug, '/') . '\b/i', $text)) {
                $foundSlugs[] = $repo->slug;
            }
        }

        if (count($foundSlugs) > 1) {
            return array_values(
                Repository::selectable()->where('is_active', true)
                    ->whereIn('slug', $foundSlugs)
                    ->get()
                    ->all(),
            );
        }

        return [];
    }
}
