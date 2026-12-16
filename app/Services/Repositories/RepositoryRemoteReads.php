<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService;
use App\Channels\Sentry\Service as SentryService;
use App\Http\Resources\ApprovalSettingsPageData;
use App\Http\Resources\YakConfigData;
use App\Models\Repository;
use App\Models\User;
use App\Services\CoOwner\CoOwnerGateStatus;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\RepositoryConfig;
use App\Services\ReviewApprovalPolicy;

/**
 * The repository pages' reads from GitHub and Sentry. Each one answers from cache at once and refreshes in a
 * queued job; the repository's page reloads the named prop when the job finishes.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 */
final class RepositoryRemoteReads
{
    public const FRESH_SECONDS = 60;

    public const SENTRY_FRESH_SECONDS = 300;

    /**
     * The `.yak/` files on the default branch, shaped by {@see YakConfigData}.
     *
     * @return FetchedData
     */
    public static function yakConfig(Repository $repository): array
    {
        return RemoteRead::read(
            self::key($repository, 'yak-config'),
            self::FRESH_SECONDS,
            static fn (): array => YakConfigData::from($repository, app(RepositoryConfig::class)->snapshot($repository)),
            RemoteAudience::forRepository($repository, ['yakConfig']),
        );
    }

    /**
     * @return FetchedData data: `{present: bool, names: list<string>}`
     */
    public static function requiredChecks(Repository $repository): array
    {
        return RemoteRead::read(
            self::key($repository, 'required-checks'),
            self::FRESH_SECONDS,
            static fn (): array => app(AppService::class)->requiredStatusChecks(
                (int) config('yak.channels.github.installation_id'),
                (string) $repository->github_full_name,
                $repository->default_branch,
            ),
            RemoteAudience::forRepository($repository, ['requiredChecks', 'repositoryHolds']),
        );
    }

    /**
     * Holds that block every pull request: no concerns file (read from storage) and no required status checks
     * (read with {@see self::requiredChecks()}). `data` is null while the branch protection is unknown.
     *
     * @param  FetchedData  $requiredChecks
     * @return FetchedData
     */
    public static function repositoryHolds(Repository $repository, array $requiredChecks): array
    {
        $holds = [];

        if ($repository->storedSettings()->concerns() === null) {
            $holds[] = ReviewApprovalPolicy::CONCERNS_MISSING;
        }

        if (is_array($requiredChecks['data']) && ! $requiredChecks['data']['present']) {
            $holds[] = "Branch protection on {$repository->default_branch} has no required status checks.";
        }

        return [...$requiredChecks, 'data' => is_array($requiredChecks['data']) ? $holds : null];
    }

    /**
     * @return FetchedData data: `array{number: int, url: string}|null`
     */
    public static function concernsPullRequest(Repository $repository): array
    {
        return RemoteRead::read(
            self::key($repository, 'concerns-pr'),
            self::FRESH_SECONDS,
            static fn (): array => ['pullRequest' => ApprovalSettingsPageData::concernsPullRequestOrFail($repository)],
            RemoteAudience::forRepository($repository, ['concernsPullRequest']),
        );
    }

    /**
     * @return FetchedData
     */
    public static function coOwnerGate(Repository $repository): array
    {
        return RemoteRead::read(
            self::key($repository, 'co-owner-gate'),
            self::FRESH_SECONDS,
            static fn (): array => app(CoOwnerGateStatus::class)->for($repository),
            RemoteAudience::forRepository($repository, ['coOwnerGate']),
        );
    }

    /**
     * The Sentry projects a repository can be linked to, as `{value, label}` options. One list serves every
     * repository, so the person who opens the page is the audience.
     *
     * @return FetchedData
     */
    public static function sentryProjects(?User $user): array
    {
        return RemoteRead::read(
            'sentry-projects',
            self::SENTRY_FRESH_SECONDS,
            static fn (): array => collect(app(SentryService::class)->listProjects())
                ->map(fn (array $project): array => ['value' => $project['slug'], 'label' => $project['name']])
                ->values()
                ->all(),
            RemoteAudience::forUser($user ?? 0, ['sentryProjects']),
        );
    }

    /**
     * Marks every GitHub read of the repository due, keeping what the page shows. The config reader's own
     * pause after a failure is lifted too, so the next refresh asks GitHub.
     */
    public static function invalidate(Repository $repository): void
    {
        app(RepositoryConfig::class)->forget($repository);

        foreach (['yak-config', 'required-checks', 'concerns-pr', 'co-owner-gate'] as $name) {
            RemoteRead::invalidate(self::key($repository, $name));
        }
    }

    public static function key(Repository $repository, string $name): string
    {
        return "repo:{$repository->id}:{$name}";
    }
}
