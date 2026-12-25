<?php

namespace App\Services\HealthCheck;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\Repository;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Support\Facades\Log;

/**
 * Verifies the GitHub App installation can reach each active repository.
 *
 * Repos are no longer cloned to the host (sandboxes do their own clones),
 * so this check uses the GitHub API instead of a local `git ls-remote`.
 */
class RepositoriesCheck implements HealthCheck
{
    public function id(): string
    {
        return 'repositories';
    }

    public function name(): string
    {
        return 'Repositories Reachable';
    }

    public function section(): HealthSection
    {
        return HealthSection::System;
    }

    public function run(): HealthResult
    {
        $repos = Repository::selectable()->where('is_active', true)->get();

        if ($repos->isEmpty()) {
            return HealthResult::ok('No active repositories');
        }

        $installationId = (int) config('yak.channels.github.installation_id');

        if (! $installationId) {
            return HealthResult::error('GitHub App installation_id not configured');
        }

        $total = $repos->count();
        $reachable = 0;
        $failures = [];

        foreach ($repos as $repo) {
            try {
                $response = app(GitHubAppService::class)->installationClient(Repository::installationIdFor($repo->github_full_name, $installationId))->timeout(10)->get("https://api.github.com/repos/{$repo->github_full_name}");

                if ($response->successful()) {
                    $reachable++;
                } else {
                    $failures[] = $repo->slug;
                }
            } catch (\Throwable) {
                $failures[] = $repo->slug;
            }
        }

        if ($reachable === $total) {
            // Nobody sees a repository whose people Yak could not read, so this needs a look before the last read runs out.
            $unread = $repos->filter(fn (Repository $repo): bool => $repo->people_read_at === null || $repo->people_read_at->lt(now()->subMinutes(RepositoryPeople::LATE_MINUTES)));

            if ($unread->isNotEmpty()) {
                Log::warning('Yak could not read lately who can open these repositories', ['repositories' => $unread->pluck('slug')->all()]);

                return HealthResult::warn("Reachable, but Yak could not read lately who can open {$unread->count()} of them. The log names them.");
            }

            if (blank(config('services.github.client_id'))) {
                return HealthResult::warn('Reachable, but nobody can connect GitHub, so nobody sees them. Set YAK_GITHUB_APP_CLIENT_ID and YAK_GITHUB_APP_CLIENT_SECRET.');
            }

            return HealthResult::ok("{$reachable}/{$total} reachable via GitHub API");
        }

        // Everybody reads the health page, and not everybody can open these repositories.
        Log::warning('Repositories that the GitHub App cannot reach', ['repositories' => $failures]);

        return HealthResult::error("{$reachable}/{$total} reachable. The log names the others.");
    }
}
