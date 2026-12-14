<?php

namespace App\Jobs\Threads;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\AgentSummaryParts;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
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
        $summary = YakTask::query()->where('thread_id', $thread->id)->whereNotNull('result_summary')->latest('id')->value('result_summary');
        $title = $this->title($thread, $summary, $row->repo);

        $pull = $github->findOpenPullRequestForBranch($installationId, $fullName, $branch)
            ?? $github->createPullRequest($installationId, $fullName, [
                'title' => $title,
                'head' => $branch,
                'base' => $repository?->default_branch ?: 'main',
                'body' => mb_convert_encoding(app(PullRequestBodyBuilder::class)->buildForThreadRepository(AgentSummaryParts::fromMarkdown($summary), $thread, $row), 'UTF-8', 'UTF-8'),
            ]);

        if (! isset($pull['number'], $pull['html_url'])) {
            throw new \RuntimeException('GitHub PR creation failed: ' . ($pull['message'] ?? json_encode($pull)));
        }

        $sync->recordOpened($row, (int) $pull['number'], (string) $pull['html_url'], (string) ($pull['title'] ?? $title), $pull);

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

    private function title(Thread $thread, ?string $summary, string $repoSlug): string
    {
        $firstLine = Str::of((string) $summary)->trim()->before("\n")->replaceMatches('/^[#>*\-\s]+/', '')->trim()->limit(100)->toString();

        if ($firstLine !== '') {
            return $firstLine;
        }

        return Repository::isPublicByName($repoSlug) ? 'Changes by Yak' : $thread->title;
    }
}
