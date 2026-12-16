<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Throwable;

/**
 * Whether every failing check is one the base branch does not require. A failure like that cannot stop a merge,
 * so it does not start a CI fix. Only the default branch's required checks are known here, so a pull request into
 * another branch, or one whose base GitHub cannot name, never counts as optional. The same goes when GitHub cannot say
 * which checks are required.
 */
class OptionalCheckFailures
{
    public function __construct(private readonly AppService $github) {}

    /**
     * @param  list<string>  $failingCheckNames
     * @param  int|null  $pullRequestNumber  the open pull request, when there is one; none means it will open against the default branch
     */
    public function areAllOptional(Repository $repository, array $failingCheckNames, ?int $pullRequestNumber = null): bool
    {
        if ($failingCheckNames === [] || (int) config('yak.channels.github.installation_id') === 0) {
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
        if (! $required['present'] || $required['names'] === []) {
            return false;
        }

        return array_intersect($failingCheckNames, $required['names']) === [];
    }
}
