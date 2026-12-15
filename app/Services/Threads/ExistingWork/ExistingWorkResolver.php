<?php

namespace App\Services\Threads\ExistingWork;

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\ExistingWork;
use App\Exceptions\ExistingWorkUnavailable;
use App\Models\Repository;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Checks with GitHub that a new thread can continue a pull request or a branch. The browser only names it.
 */
class ExistingWorkResolver
{
    /** Branch names are used in sandbox shell commands: only safe characters, no leading dash, no `..`, no trailing newline. */
    public const SAFE_BRANCH_PATTERN = '#^(?!-)(?!.*\.\.)[A-Za-z0-9._/-]+\z#';

    public function __construct(private readonly AppService $github) {}

    /**
     * @throws ExistingWorkUnavailable when GitHub does not answer
     * @throws ValidationException when the work cannot be continued, with the reason for the person
     */
    public function resolve(string $repo, ?int $pullRequestNumber, ?string $branch): ?ExistingWork
    {
        if ($pullRequestNumber === null && $branch === null) {
            return null;
        }

        $field = $pullRequestNumber !== null ? 'pull_request' : 'branch';
        $repository = Repository::query()->where('slug', $repo)->firstOrFail();

        if ($repository->is_workspace) {
            throw ValidationException::withMessages([$field => 'Pick the repository of the pull request or branch first.']);
        }

        try {
            return $pullRequestNumber !== null
                ? $this->pullRequest($repository, $pullRequestNumber)
                : $this->branch($repository, (string) $branch);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            throw ExistingWorkUnavailable::withMessages([$field => ExistingWorkUnavailable::MESSAGE]);
        }
    }

    /**
     * The refusals that need no GitHub call: a workspace without a repository, and a branch Yak must not use.
     *
     * @throws ValidationException
     */
    public function precheck(string $repo, ?int $pullRequestNumber, ?string $branch): void
    {
        if ($pullRequestNumber === null && $branch === null) {
            return;
        }

        $field = $pullRequestNumber !== null ? 'pull_request' : 'branch';
        $repository = Repository::query()->where('slug', $repo)->firstOrFail();

        if ($repository->is_workspace) {
            throw ValidationException::withMessages([$field => 'Pick the repository of the pull request or branch first.']);
        }

        if ($branch !== null && ($reason = $this->branchProblem($repository, $branch)) !== null) {
            throw ValidationException::withMessages(['branch' => $reason]);
        }
    }

    public static function isSafeBranch(string $branch): bool
    {
        return preg_match(self::SAFE_BRANCH_PATTERN, $branch) === 1;
    }

    private function pullRequest(Repository $repository, int $number): ExistingWork
    {
        $pullRequest = $this->github->getPullRequestOrFail($this->installationId(), $repository->github_full_name, $number, isTimeBounded: true);

        if ($pullRequest === null) {
            throw ValidationException::withMessages(['pull_request' => "Pull request #{$number} does not exist in {$repository->slug}."]);
        }

        $branch = (string) ($pullRequest['head']['ref'] ?? '');
        $reason = match (true) {
            ($pullRequest['state'] ?? null) !== 'open' => "Pull request #{$number} is not open.",
            ($pullRequest['head']['repo']['full_name'] ?? null) !== ($pullRequest['base']['repo']['full_name'] ?? null) => "Pull request #{$number} comes from a fork, and Yak cannot push to a fork.",
            default => $this->branchProblem($repository, $branch),
        };

        if ($reason !== null) {
            throw ValidationException::withMessages(['pull_request' => $reason]);
        }

        return new ExistingWork($branch, $pullRequest);
    }

    /** A branch that has an open pull request continues that pull request. */
    private function branch(Repository $repository, string $branch): ExistingWork
    {
        $reason = $this->branchProblem($repository, $branch);

        if ($reason === null && $this->github->findBranchHeadSha($this->installationId(), $repository->github_full_name, $branch, isTimeBounded: true) === null) {
            $reason = "The branch {$branch} does not exist in {$repository->slug}.";
        }

        if ($reason !== null) {
            throw ValidationException::withMessages(['branch' => $reason]);
        }

        $pullRequest = $this->github->findOpenPullRequestForBranchOrFail($this->installationId(), $repository->github_full_name, $branch, isTimeBounded: true);

        return new ExistingWork($branch, $pullRequest);
    }

    private function branchProblem(Repository $repository, string $branch): ?string
    {
        return match (true) {
            $branch === $repository->default_branch => "Yak does not push to {$branch}. Start from a new branch instead.",
            ! self::isSafeBranch($branch) => "Yak cannot use the branch name {$branch}. It may only have letters, numbers, dots, dashes, underscores and slashes.",
            default => null,
        };
    }

    private function installationId(): int
    {
        return (int) config('yak.channels.github.installation_id');
    }
}
