<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\GitHub\PullRequestAuthor;
use App\DataTransferObjects\AgentSummaryParts;
use App\Exceptions\PullRequestHasNoChanges;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\PullRequestTitle;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\Repos\JoinedRepositoryGate;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Opens the pull request for a changes repo of a thread once its CI is green.
 * Context repos never get one, and opening twice finds the first.
 */
class OpenRepositoryPullRequestJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $threadRepositoryId, public readonly bool $isApprovedByCoOwner = false)
    {
        $this->onQueue('default');
    }

    public function handle(GitHubAppService $github, ThreadPullRequestSync $sync): void
    {
        $row = ThreadRepository::query()->find($this->threadRepositoryId);
        $thread = $row === null ? null : Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        if ($row === null || $thread === null || ! $row->isChangesRepo() || $row->pull_request_url !== null || $row->branch === null) {
            return;
        }

        $branch = $row->branch;

        ThreadPublishGuard::publish($thread, fn () => $this->open($github, $sync, $thread, $row, $branch), $row->repo);
    }

    private function open(GitHubAppService $github, ThreadPullRequestSync $sync, Thread $thread, ThreadRepository $row, string $branch): void
    {
        $repository = Repository::query()->where('slug', $row->repo)->first();

        if ($this->isHeldByCoOwnerGate($thread, $row, $repository)) {
            return;
        }

        $fullName = Repository::githubNameFor($row->repo);
        $installationId = (int) config('yak.channels.github.installation_id');
        $task = YakTask::query()->where('thread_id', $thread->id)->whereNotNull('result_summary')->latest('id')->first();
        $summary = $task?->result_summary;
        $pull = $github->findOpenPullRequestForBranch($installationId, $fullName, $branch);
        $person = PullRequestAuthor::forThread($thread);
        $isOpenedNow = false;
        $asPerson = false;

        if ($pull === null) {
            try {
                $prData = [
                    'title' => $this->title($thread, $task, $row->repo),
                    'head' => $branch,
                    'base' => $repository?->default_branch ?: 'main',
                    'body' => mb_convert_encoding(app(PullRequestBodyBuilder::class)->buildForThreadRepository(AgentSummaryParts::fromMarkdown($summary), $thread, $row), 'UTF-8', 'UTF-8'),
                ];
                ['pull' => $pull, 'asPerson' => $asPerson] = app(PullRequestAuthor::class)->open(
                    $person,
                    fn (?string $userToken): array => $github->createPullRequest($installationId, $fullName, $prData, $userToken),
                    $task,
                );
                $isOpenedNow = true;
            } catch (PullRequestHasNoChanges $exception) {
                Log::channel('yak')->info('OpenRepositoryPullRequestJob: no pull request opened, the branch has no changes', ['thread_repository_id' => $row->id, 'branch' => $branch]);

                return;
            }
        }

        if (! isset($pull['number'], $pull['html_url'])) {
            throw new \RuntimeException('GitHub PR creation failed: ' . ($pull['message'] ?? json_encode($pull)));
        }

        $sync->recordOpened($row, (int) $pull['number'], (string) $pull['html_url'], (string) ($pull['title'] ?? ''), $pull);

        if ($isOpenedNow) {
            app(PullRequestAuthor::class)->assignWhenOpenedByBot($github, $person, $asPerson, $installationId, $fullName, (int) $pull['number']);
        }

        try {
            SyncPullRequestDescriptionJob::dispatch($row->repo, (int) $pull['number']);
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('OpenRepositoryPullRequestJob: could not queue the description sync', ['repo' => $row->repo, 'error' => $exception->getMessage()]);
        }
    }

    private function isHeldByCoOwnerGate(Thread $thread, ThreadRepository $row, ?Repository $repository): bool
    {
        $gate = app(JoinedRepositoryGate::class);

        return ! $this->isApprovedByCoOwner && $repository !== null && $gate->holds($thread, $row, $repository);
    }

    /**
     * The generated title when the writer gives one, else the first line of the summary that is not a heading
     * (a summary starts with "## Summary"), else a neutral fallback.
     */
    private function title(Thread $thread, ?YakTask $task, string $repoSlug): string
    {
        // The writer judges what may be public by the task's repository, so it titles only a pull request in that repository.
        $generated = $task === null || $task->repo !== $repoSlug ? null : app(PullRequestTitle::class)->generate($task);

        if ($generated !== null) {
            return $generated;
        }

        $firstLine = (string) Str::of((string) $task?->result_summary)->explode("\n")
            ->map(fn (string $line): string => trim($line))
            ->first(fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'));
        $firstLine = Str::of($firstLine)->replaceMatches('/^[>*\-\s]+/', '')->trim()->limit(100)->toString();

        if ($firstLine !== '') {
            return $firstLine;
        }

        return Repository::isPublicByName($repoSlug) ? 'Changes by Yak' : $thread->title;
    }
}
