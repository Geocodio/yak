<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Throwable;

/**
 * Whether every failing check is one the base branch does not require. A failure like that cannot stop a merge,
 * so it does not start a CI fix. Only the default branch's required checks are known here, so a pull request into
 * another branch, or one whose base GitHub cannot name, never counts as optional. The same goes when GitHub cannot say
 * which checks are required, and when a required check is not seen passing among the check runs (a required check
 * reported as a commit status never appears there, so its failure could hide behind the optional ones).
 *
 * Calls GitHub: run it in a job, never in a web request.
 */
class OptionalCheckFailures
{
    public function __construct(private readonly AppService $github) {}

    /**
     * @param  list<array{name: string, state: string}>  $checks  every check run of the commit with its state
     * @param  int|null  $pullRequestNumber  the open pull request, when there is one; none means it will open against the default branch
     */
    public function areAllOptional(Repository $repository, array $checks, ?int $pullRequestNumber = null): bool
    {
        $failing = array_column(array_filter($checks, fn (array $check): bool => $check['state'] === 'failing'), 'name');

        if ($failing === [] || (int) config('yak.channels.github.installation_id') === 0) {
            return false;
        }

        $installationId = (int) config('yak.channels.github.installation_id');

        try {
            if ($pullRequestNumber !== null) {
                $base = data_get($this->github->getPullRequest($installationId, Repository::githubNameFor($repository->slug), $pullRequestNumber), 'base.ref');

                if ($base !== $repository->default_branch) {
                    return false;
                }
            }

            $required = $this->github->requiredStatusChecks($installationId, Repository::githubNameFor($repository->slug), $repository->default_branch);
        } catch (Throwable) {
            return false;
        }

        // `present` without names (a ruleset, or a rule GitHub does not list) cannot be matched against a check.
        if (! $required['present'] || $required['names'] === [] || array_intersect($failing, $required['names']) !== []) {
            return false;
        }

        $passing = array_column(array_filter($checks, fn (array $check): bool => $check['state'] === 'passing'), 'name');

        return array_diff($required['names'], $passing) === [];
    }
}
