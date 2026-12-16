<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Throwable;

/**
 * Whether every failing check is one the base branch does not require. A failure like that cannot stop a merge,
 * so it does not start a CI fix. When GitHub cannot say which checks are required, nothing counts as optional.
 */
class OptionalCheckFailures
{
    public function __construct(private readonly AppService $github) {}

    /**
     * @param  list<string>  $failingCheckNames
     */
    public function areAllOptional(Repository $repository, array $failingCheckNames): bool
    {
        if ($failingCheckNames === [] || (int) config('yak.channels.github.installation_id') === 0) {
            return false;
        }

        try {
            $required = $this->github->requiredStatusChecks((int) config('yak.channels.github.installation_id'), Repository::githubNameFor($repository->slug), $repository->default_branch);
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
