<?php

namespace App\Services;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Whether anything on GitHub can start for a push to a branch that has no pull request, read from the workflow files of
 * the pushed commit. Everything that cannot be told for certain reads as "it can", so Yak waits for CI.
 */
class PushWorkflows
{
    /** Events that a push to a branch without a pull request never raises. `workflow_run` only follows another run. */
    private const array NEVER_ON_BRANCH_PUSH = [
        'pull_request', 'pull_request_target', 'pull_request_review', 'pull_request_review_comment', 'issues', 'issue_comment',
        'schedule', 'workflow_dispatch', 'repository_dispatch', 'workflow_call', 'workflow_run', 'merge_group', 'release',
        'delete', 'label', 'milestone',
    ];

    public function __construct(private readonly AppService $github) {}

    public function mayStart(Repository $repository, string $branch, string $sha): bool
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $repoFullName = (string) $repository->github_full_name;

        foreach ($this->github->workflowFiles($installationId, $repoFullName, $sha) as $path => $blobSha) {
            $content = Cache::remember("workflow-file:{$blobSha}", now()->addWeek(), fn (): ?string => $this->github->getFileContents($installationId, $repoFullName, $path, $sha));

            if ($content === null || self::runsOnPush($content, $branch)) {
                return true;
            }
        }

        // Another CI service builds branches without a workflow file. It shows on the default branch.
        return $this->github->hasOtherCi($installationId, $repoFullName, (string) $repository->default_branch);
    }

    /**
     * Whether a workflow file can start on a push that creates or moves this branch.
     */
    public static function runsOnPush(string $workflow, string $branch): bool
    {
        try {
            $parsed = Yaml::parse($workflow);
        } catch (ParseException) {
            return true;
        }

        $triggers = is_array($parsed) ? ($parsed['on'] ?? null) : null;

        if ($triggers === null) {
            return true;
        }

        // `on: push` and `on: [push, pull_request]` name events without filters.
        $triggers = is_string($triggers) || array_is_list($triggers) ? array_fill_keys((array) $triggers, null) : $triggers;

        foreach ($triggers as $event => $filters) {
            if ($event === 'push' ? self::matchesBranch((array) $filters, $branch) : ! in_array($event, self::NEVER_ON_BRANCH_PUSH, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<array-key, mixed>  $filters  the filters of the `push` event
     */
    private static function matchesBranch(array $filters, string $branch): bool
    {
        if (isset($filters['branches'])) {
            $matches = false;

            // The last pattern that fits wins, and `!` takes the branch out again.
            foreach ((array) $filters['branches'] as $pattern) {
                $isExclusion = str_starts_with((string) $pattern, '!');
                $fits = self::fits($isExclusion ? substr((string) $pattern, 1) : (string) $pattern, $branch);

                if ($fits !== false) {
                    // A pattern that cannot be read may add the branch, and never takes it out.
                    $matches = ! $isExclusion || ($fits === null && $matches);
                }
            }

            return $matches;
        }

        if (isset($filters['branches-ignore'])) {
            return array_all((array) $filters['branches-ignore'], fn (mixed $pattern): bool => self::fits((string) $pattern, $branch) !== true);
        }

        // A filter on tags alone leaves branch pushes out.
        return ! isset($filters['tags']) && ! isset($filters['tags-ignore']);
    }

    /**
     * Whether a branch filter pattern fits, or null for a pattern with syntax this does not read.
     */
    private static function fits(string $pattern, string $branch): ?bool
    {
        if (strpbrk($pattern, '?+[]{}()\\') !== false) {
            return null;
        }

        $regex = str_replace(['\*\*', '\*'], ['.*', '[^/]*'], preg_quote($pattern, '#'));

        return preg_match("#^{$regex}$#", $branch) === 1;
    }
}
