<?php

namespace App\Services\Reviews;

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubReviewsAsPerson;
use App\Exceptions\GitHubNeedsToken;
use App\Models\Repository;
use App\Models\User;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Http\Client\RequestException;

/**
 * What the review page shows of a pull request on GitHub. Every read answers from {@see RemoteRead}; GitHub is asked in a
 * job. The pull request itself is read as the person, because the pending review and the viewed files are theirs. The
 * files of one commit are the same for everybody.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 * @phpstan-import-type ReviewedPullRequest from GitHubReviewsAsPerson
 *
 * @phpstan-type PullAnswer array{access: 'ready'|'needs_token'|'missing', pull: ReviewedPullRequest|null}
 * @phpstan-type ReviewFile array{path: string, oldPath: ?string, status: string, additions: int, deletions: int, patch: ?string}
 */
final class ReviewReads
{
    private const PULL_FRESH_SECONDS = 25;

    /** A commit never changes, so what was read of it stays right. */
    private const COMMIT_FRESH_SECONDS = RemoteRead::TTL_SECONDS;

    /** The page draws no file that is larger than this. */
    private const MAX_CONTENT_BYTES = 1_000_000;

    /**
     * @return FetchedData its data is a PullAnswer
     */
    public static function pull(User $user, Repository $repository, int $number, bool $isRetry = false): array
    {
        $userId = $user->id;
        $repositoryId = $repository->id;

        return self::read(self::pullKey($user, $repository, $number), self::PULL_FRESH_SECONDS, static fn (): array => self::fetchPull(User::query()->findOrFail($userId), Repository::query()->withoutGlobalScopes()->findOrFail($repositoryId), $number), $user, ['pull', 'draft'], $isRetry);
    }

    /**
     * What the page last knew of the pull request, without asking for more.
     *
     * @return ReviewedPullRequest|null
     */
    public static function knownPull(User $user, Repository $repository, int $number): ?array
    {
        return RemoteRead::lastGood(self::pullKey($user, $repository, $number))['pull'] ?? null;
    }

    /**
     * Reads the pull request now and keeps the answer. For a job that changed something on GitHub.
     *
     * @return ReviewedPullRequest|null
     */
    public static function refreshPull(User $user, Repository $repository, int $number): ?array
    {
        $answer = self::fetchPull($user, $repository, $number);
        RemoteRead::put(self::pullKey($user, $repository, $number), $answer);

        return $answer['pull'];
    }

    /**
     * Every file of the pull request with its diff, at one head commit.
     *
     * @return FetchedData its data is `{files: list<ReviewFile>, isRewritten: false, isTruncated: bool}`
     */
    public static function files(User $user, Repository $repository, int $number, string $headSha, string $baseBranch, bool $isRetry): array
    {
        $repoFullName = $repository->github_full_name;

        return self::read("review-files:{$repoFullName}:{$number}:{$headSha}:" . sha1($baseBranch), self::COMMIT_FRESH_SECONDS, static function () use ($repoFullName, $number, $headSha, $baseBranch): array {
            $github = app(AppService::class);
            $files = $github->listPullRequestFilesOrFail(self::installationId(), $repoFullName, $number);
            $pull = $github->getPullRequestOrFail(self::installationId(), $repoFullName, $number);

            // GitHub lists the files of the newest commit only. After a push that is not the commit on screen any more.
            if (data_get($pull, 'head.sha') !== $headSha || data_get($pull, 'base.ref') !== $baseBranch) {
                return self::compared($github, $repoFullName, $baseBranch, $headSha);
            }

            return ['files' => array_values(array_map(fn (array $file): array => [
                'path' => (string) $file['filename'],
                'oldPath' => $file['previous_filename'] ?? null,
                'status' => (string) $file['status'],
                'additions' => (int) $file['additions'],
                'deletions' => (int) $file['deletions'],
                'patch' => $file['patch'] ?? null,
            ], $files)), 'isRewritten' => false, 'isTruncated' => false];
        }, $user, [], $isRetry);
    }

    /**
     * What changed between two commits of the branch. `isRewritten` says that the older one is not part of the branch any
     * more, after a force push: there is then nothing to compare with. `isTruncated` says that GitHub can have left files out.
     *
     * @return FetchedData its data is `{files: list<ReviewFile>, isRewritten: bool, isTruncated: bool}`
     */
    public static function range(User $user, Repository $repository, string $fromSha, string $headSha, bool $isRetry): array
    {
        $repoFullName = $repository->github_full_name;

        return self::read("review-range:{$repoFullName}:{$fromSha}:{$headSha}", self::COMMIT_FRESH_SECONDS, static function () use ($repoFullName, $fromSha, $headSha): array {
            $github = app(AppService::class);

            return self::isPartOf($github, $repoFullName, $fromSha, $headSha)
                ? self::compared($github, $repoFullName, $fromSha, $headSha)
                : ['files' => [], 'isRewritten' => true, 'isTruncated' => false];
        }, $user, [], $isRetry);
    }

    /**
     * Whether a file is the same in two commits of a branch; false also when the older commit is gone.
     */
    public static function isUnchanged(string $repoFullName, string $path, string $fromSha, string $headSha): bool
    {
        $github = app(AppService::class);

        if (! self::isPartOf($github, $repoFullName, $fromSha, $headSha)) {
            return false;
        }

        $comparison = $github->compareForReview(self::installationId(), $repoFullName, $fromSha, $headSha);

        return ! $comparison['isTruncated'] && ! array_any($comparison['files'], fn (array $file): bool => $file['path'] === $path || $file['oldPath'] === $path);
    }

    /**
     * Every file of the repository at a commit. Null data when GitHub does not list them all.
     *
     * @return FetchedData
     */
    public static function tree(User $user, Repository $repository, string $headSha, bool $isRetry): array
    {
        $repoFullName = $repository->github_full_name;

        return self::read("review-tree:{$repoFullName}:{$headSha}", self::COMMIT_FRESH_SECONDS, static fn (): array => ['paths' => app(AppService::class)->listTreePaths(self::installationId(), $repoFullName, $headSha)], $user, [], $isRetry);
    }

    /**
     * One file at a commit; `content` is null for a file that is gone, binary or too large.
     *
     * @return FetchedData its data is `{content: ?string}`
     */
    public static function content(User $user, Repository $repository, string $headSha, string $path, bool $isRetry): array
    {
        $repoFullName = $repository->github_full_name;

        return self::read("review-content:{$repoFullName}:{$headSha}:" . sha1($path), self::COMMIT_FRESH_SECONDS, static function () use ($repoFullName, $headSha, $path): array {
            $content = app(AppService::class)->getFileContents(self::installationId(), $repoFullName, $path, $headSha);
            $isShown = $content !== null && strlen($content) <= self::MAX_CONTENT_BYTES && mb_check_encoding($content, 'UTF-8') && ! str_contains($content, "\0");

            return ['content' => $isShown ? $content : null];
        }, $user, [], $isRetry);
    }

    /**
     * How many of the last hundred commits on the default branch each GitHub login wrote.
     *
     * @return array<string, int> by lower-cased login
     */
    public static function recentCommits(User $user, Repository $repository): array
    {
        $repoFullName = $repository->github_full_name;

        return self::read("review-committers:{$repoFullName}", 21_600, static fn (): array => array_count_values(array_map(strtolower(...), array_filter((array) data_get(
            app(AppService::class)->installationClient(Repository::installationIdFor($repoFullName, self::installationId()))->timeout(20)->get("https://api.github.com/repos/{$repoFullName}/commits", ['per_page' => 100])->throw()->json(),
            '*.author.login',
        ), is_string(...)))), $user, ['reviewers'], false)['data'] ?? [];
    }

    public static function installationId(): int
    {
        return (int) config('yak.channels.github.installation_id');
    }

    /**
     * @return PullAnswer
     */
    private static function fetchPull(User $user, Repository $repository, int $number): array
    {
        try {
            $pull = app(GitHubReviewsAsPerson::class)->pullRequest($user, $repository->github_full_name, $number);
        } catch (GitHubNeedsToken) {
            return ['access' => 'needs_token', 'pull' => null];
        }

        if ($pull !== null) {
            UnsentComments::count($user, $repository, $number, UnsentComments::pendingIds($pull));
        }

        return ['access' => $pull === null ? 'missing' : 'ready', 'pull' => $pull];
    }

    /**
     * @return array{files: list<ReviewFile>, isRewritten: false, isTruncated: bool}
     */
    private static function compared(AppService $github, string $repoFullName, string $from, string $headSha): array
    {
        $files = $github->compareForReview(self::installationId(), $repoFullName, $from, $headSha)['files'];

        return ['files' => $files, 'isRewritten' => false, 'isTruncated' => count($files) >= AppService::MAX_COMPARED_FILES];
    }

    /** GitHub answers 404 for a commit that a force push took away. */
    private static function isPartOf(AppService $github, string $repoFullName, string $fromSha, string $headSha): bool
    {
        try {
            return $github->isAncestor(self::installationId(), $repoFullName, $fromSha, $headSha);
        } catch (RequestException $exception) {
            return $exception->response->status() === 404 ? false : throw $exception;
        }
    }

    private static function pullKey(User $user, Repository $repository, int $number): string
    {
        return "review-pull:{$user->id}:{$repository->id}:{$number}";
    }

    /**
     * @param  list<string>  $props
     * @return FetchedData
     */
    private static function read(string $key, int $freshSeconds, \Closure $fetch, User $user, array $props, bool $isRetry): array
    {
        $audience = RemoteAudience::forUser($user, $props);
        $fetched = RemoteRead::read($key, $freshSeconds, $fetch, $audience);

        if ($isRetry && $fetched['state'] === 'unreachable') {
            RemoteRead::retry($key, $fetched);
            $fetched = RemoteRead::read($key, $freshSeconds, $fetch, $audience);
        }

        return $fetched;
    }
}
