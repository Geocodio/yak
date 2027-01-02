<?php

namespace App\Services\Threads\PullRequests;

use App\Enums\CoOwnerRequestStatus;
use App\Enums\RepositoryRole;
use App\Enums\RepositorySetupStatus;
use App\Enums\TaskMode;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\Repos\ThreadRepositoryBranches;
use App\Services\Threads\Secrets\SecretPushGuard;
use App\Services\Threads\ThreadPublishGuard;
use App\Support\LocalLinkFiles;
use App\Support\SecretFilePatterns;
use App\Support\SecretRedactor;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

/**
 * Publishes the extra changes repos of a thread after a turn: commits stray
 * work, pushes each repo that is ahead of its default branch and hands it to
 * CI. Context repos and repos without commits are never touched. A repo whose
 * setup never finished is still pushed, and every failure flags the thread so
 * the sweep retries it and the thread shows it.
 */
class ThreadRepositoryPullRequests
{
    public function __construct(
        private readonly SandboxManager $sandboxes,
        private readonly RepositoryCiRetry $ciRetry,
        private readonly PullRequestOpening $opening,
    ) {}

    public function publishForTask(YakTask $task): void
    {
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        if ($thread !== null) {
            $this->publishChangedRepositories($thread);
        }
    }

    /**
     * @param  bool  $isRetry  Retries the pushes an earlier publish could not make: a repository GitHub has already is skipped,
     *                         and a failure counts one attempt for the thread's push.
     * @param  bool  $commitsLooseFiles  Whether files the turn left uncommitted are committed first.
     */
    public function publishChangedRepositories(Thread $thread, bool $isRetry = false, bool $commitsLooseFiles = true): void
    {
        $rows = ThreadRepository::query()
            ->where('thread_id', $thread->id)
            ->where('role', RepositoryRole::Changes->value)
            ->whereNotIn('setup_status', [RepositorySetupStatus::Pending->value, RepositorySetupStatus::Cloning->value])
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            try {
                $this->publish($thread, $row, $isRetry, $commitsLooseFiles);
            } catch (\Throwable $exception) {
                Log::channel('yak')->warning('Publishing a changes repository failed', ['thread_id' => $thread->id, 'repo' => $row->repo, 'error' => $exception->getMessage()]);
                $this->flagUnpushed($thread, "Could not push {$row->repo}: {$exception->getMessage()}", $isRetry);
            }
        }
    }

    /**
     * Opens the pull requests a person asked for, without waiting for CI, on a thread that changed only its extra repositories.
     * The opening ends once every one of them is done, or with the first that fails.
     *
     * @return bool Whether there was one to open.
     */
    public function openRequested(Thread $thread): bool
    {
        $rows = ThreadRepository::query()
            ->where('thread_id', $thread->id)
            ->where('role', RepositoryRole::Changes->value)
            ->whereNotNull('last_pushed_sha')
            ->whereNull('pull_request_url')
            ->orderBy('id')
            ->get();

        $task = $thread->pullRequestTask();

        if ($rows->isEmpty() || $task === null) {
            return false;
        }

        Bus::batch($rows->map(fn (ThreadRepository $row): OpenRepositoryPullRequestJob => new OpenRepositoryPullRequestJob($row->id))->all())
            ->allowFailures()
            ->catch(static fn (Batch $batch, \Throwable $failure) => app(PullRequestOpening::class)->finish($task, $failure))
            ->finally(static fn () => app(PullRequestOpening::class)->finish($task))
            ->onQueue('default')
            ->dispatch();

        return true;
    }

    private function publish(Thread $thread, ThreadRepository $row, bool $isRetry, bool $commitsLooseFiles): void
    {
        $repository = Repository::query()->where('slug', $row->repo)->first();
        $defaultBranch = $repository !== null && $repository->default_branch !== '' ? $repository->default_branch : 'main';

        // The loose files of a research thread are notes, so only what it committed is published, whichever way it gets here.
        if ($commitsLooseFiles && $thread->pullRequestTask()?->mode !== TaskMode::Research) {
            $this->commitStrayWork($thread, $row);
        }

        $ahead = (int) trim($this->git($thread, $row, ['rev-list', '--count', "origin/{$defaultBranch}..HEAD"])->output());

        if ($ahead === 0 || ($row->hasEnded() && $row->endedWith($this->head($thread, $row)))) {
            return;
        }

        // A retry leaves alone what GitHub has already, so the same commit does not go to CI twice.
        if ($isRetry && $row->last_pushed_sha !== null && $row->last_pushed_sha === $this->head($thread, $row)) {
            // Open PR claims the opening before it pushes, and then opens these pull requests itself.
            if ($this->opening->flag($thread->id) !== 'opening') {
                $this->openWhenPassing($row);
            }

            return;
        }

        $push = null;

        ThreadPublishGuard::publish($thread, function () use ($thread, $row, &$push): void {
            if ($row->branch === null) {
                $row->forceFill(['branch' => ThreadRepositoryBranches::extraBranchFor($thread)])->save();
            }

            $push = app(SecretPushGuard::class)->refusal($thread, fn (array $arguments) => $this->git($thread, $row, $arguments)) ?? $this->git($thread, $row, ['push', 'origin', "HEAD:refs/heads/{$row->branch}"]);
        }, $row->repo);

        if ($push === null) {
            return;
        }

        if ($push->failed()) {
            Log::channel('yak')->warning('Pushing a changes repository failed', ['thread_id' => $thread->id, 'repo' => $row->repo, 'error' => $push->errorOutput()]);

            $this->flagUnpushed($thread, "Could not push {$row->repo}: " . trim($push->errorOutput()), $isRetry);

            return;
        }

        $row->recordPush($thread, $this->head($thread, $row));

        if ($repository?->settings()->ciSystem() === 'none') {
            $this->ciRetry->handleResult($row, true, null, null);
        } else {
            $this->openWhenPassing($row);
        }
    }

    /**
     * GitHub has this commit already, so no new CI result comes to open a pull request that waited for the owner or failed to open.
     * A commit that a co-owner was asked about is left to their answer.
     */
    private function openWhenPassing(ThreadRepository $row): void
    {
        if ($row->ci_status !== 'passing' || $row->pull_request_url !== null) {
            return;
        }

        $wasJudged = CoOwnerRequest::query()
            ->where('thread_repository_id', $row->id)
            ->where('judged_commit_sha', $row->last_pushed_sha)
            ->where('status', '!=', CoOwnerRequestStatus::Superseded)
            ->exists();

        if (! $wasJudged) {
            OpenRepositoryPullRequestJob::dispatch($row->id);
        }
    }

    /**
     * Only the thread's push counts an attempt, once however many repositories fail in it: the publish after a turn is
     * retried by that push straight away. Work that still waits for the owner stays marked held, so its release finds it.
     */
    private function flagUnpushed(Thread $thread, string $error, bool $countsAttempt): void
    {
        if (ThreadPublishGuard::hold($thread)) {
            return;
        }

        if ($countsAttempt && $thread->unpushed_commits_error === null) {
            $thread->unpushed_commits_attempts = min(255, (int) $thread->unpushed_commits_attempts + 1);
        }

        $thread->forceFill(['unpushed_commits_error' => mb_substr(SecretRedactor::redact($error), 0, 500), 'unpushed_commits_at' => now()])->save();
    }

    private function head(Thread $thread, ThreadRepository $row): string
    {
        return trim($this->git($thread, $row, ['rev-parse', 'HEAD'])->output());
    }

    private function commitStrayWork(Thread $thread, ThreadRepository $row): void
    {
        $names = array_values(array_filter(explode("\n", trim($this->git($thread, $row, ['ls-files', '--others', '--modified', '--exclude-standard'])->output()))));
        $addable = array_values(array_filter(
            array_diff($names, SecretFilePatterns::filter($names)),
            fn (string $name): bool => ! LocalLinkFiles::isManifest($name)
                || ! LocalLinkFiles::carriesLocalLink($this->git($thread, $row, ['diff', 'HEAD', '--', $name])->output()),
        ));

        if ($addable === []) {
            return;
        }

        $this->git($thread, $row, ['add', '--', ...$addable]);
        $this->git($thread, $row, [...CommitAuthor::gitArguments($thread), 'commit', '-m', $thread->title]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(Thread $thread, ThreadRepository $row, array $arguments): ProcessResult
    {
        return $this->sandboxes->exec($thread, ['git', '-C', $row->sandbox_path, ...$arguments]);
    }
}
