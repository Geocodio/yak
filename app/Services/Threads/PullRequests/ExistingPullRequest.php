<?php

namespace App\Services\Threads\PullRequests;

use App\Channels\GitHub\AppService;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use Throwable;

/**
 * Finds the open pull request that a thread's commits build on when a person opened it, and makes it the thread's own:
 * it shows with the thread's pull requests, and the next push goes to its branch. Only the repository row and the thread
 * carry the link. The task does not, because what Yak does with a task's pull request (a forced push on a retry, a new
 * description) is not for a person's pull request.
 */
class ExistingPullRequest
{
    private const MAX_COMMITS = 100;

    public function __construct(private readonly SandboxManager $sandboxes, private readonly AppService $github, private readonly ThreadPullRequestSync $sync) {}

    /**
     * Called before a push, with the sandbox awake. A failure leaves the thread on its own branch.
     */
    public function linkIfBuiltOn(Thread $thread, ThreadRepository $primary): void
    {
        if ($primary->pull_request_url !== null || $primary->isWorkspace() || blank($primary->sandbox_path)) {
            return;
        }

        // A task that waits for the checks of its own branch opens its own pull request after them.
        if (YakTask::query()->where('thread_id', $thread->id)->whereIn('status', [TaskStatus::AwaitingCi, TaskStatus::Retrying])->exists()) {
            return;
        }

        try {
            $pullRequest = $this->find($thread, $primary);

            if ($pullRequest !== null) {
                $this->link($thread, $primary, $pullRequest);
                $this->recordChecks($primary);
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The open pull request whose last commit is nearest to the checked-out commit, among the commits the default branch lacks.
     *
     * @return array<string, mixed>|null
     */
    private function find(Thread $thread, ThreadRepository $primary): ?array
    {
        $repository = Repository::query()->where('slug', $primary->repo)->first();
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($repository === null || blank($repository->github_full_name) || $installationId === 0) {
            return null;
        }

        $defaultBranch = $repository->default_branch ?: 'main';
        $log = $this->sandboxes->exec($thread, ['git', '-C', $primary->sandbox_path, 'rev-list', '--max-count=' . self::MAX_COMMITS, "origin/{$defaultBranch}..HEAD"]);
        $commits = $log->successful() ? array_filter(explode("\n", trim($log->output()))) : [];

        if ($commits === []) {
            return null;
        }

        $byHead = collect($this->github->listOpenPullRequests($installationId, $repository->github_full_name, orFail: true))
            ->filter(fn (array $pullRequest): bool => strcasecmp((string) data_get($pullRequest, 'head.repo.full_name'), $repository->github_full_name) === 0
                && data_get($pullRequest, 'head.ref') !== $defaultBranch
                // A thread that a person started on a branch stays on it, also when the branch builds on another pull request.
                && (! $thread->builds_on_existing_branch || data_get($pullRequest, 'head.ref') === $thread->branch))
            ->keyBy(fn (array $pullRequest): string => (string) data_get($pullRequest, 'head.sha'));

        foreach ($commits as $commit) {
            $pullRequest = $byHead->get($commit);

            if ($pullRequest !== null) {
                // Another thread's pull request is the base of this work, not its destination.
                return ThreadRepository::query()->where('pull_request_url', $pullRequest['html_url'])->exists() ? null : $pullRequest;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $pullRequest
     */
    private function link(Thread $thread, ThreadRepository $primary, array $pullRequest): void
    {
        $branch = (string) data_get($pullRequest, 'head.ref');
        $checkout = $this->sandboxes->exec($thread, ['git', '-C', $primary->sandbox_path, 'checkout', '-B', $branch]);

        if ($checkout->failed()) {
            throw new \RuntimeException('Could not check out the branch of an existing pull request: ' . mb_substr(trim($checkout->errorOutput()), 0, 300));
        }

        $thread->forceFill(['branch' => $branch])->save();
        $primary->forceFill(['branch' => $branch]);
        $this->sync->recordLinked($primary, $pullRequest);
        app(MergeOrder::class)->assignDefault($thread);
    }

    /**
     * The checks that ran before the link reported to nobody, so their answer is read once.
     */
    private function recordChecks(ThreadRepository $primary): void
    {
        $repository = $primary->repository()->first();

        if ($repository?->settings()->ciSystem() !== 'github_actions') {
            return;
        }

        $runs = $this->github->latestCommitWorkflowRunsForBranch((int) config('yak.channels.github.installation_id'), $repository->github_full_name, (string) $primary->branch);

        if ($runs === []) {
            return;
        }

        $primary->recordChecks(match (true) {
            array_any($runs, AppService::isUnfinishedWorkflowRun(...)) => 'running',
            array_all($runs, fn (array $run): bool => in_array($run['conclusion'], ['success', 'skipped', 'neutral'], true)) => 'passing',
            default => 'failing',
        }, $runs[0]['head_sha']);
    }
}
