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
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\PullRequestOpening;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\Repos\JoinedRepositoryGate;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Opens the pull request for a changes repo of a thread once its CI is green.
 * Context repos never get one, and opening twice finds the first.
 */
class OpenRepositoryPullRequestJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Long enough for every attempt; a worker that dies leaves the lock behind. */
    public int $uniqueFor = 300;

    public function __construct(public readonly int $threadRepositoryId, public readonly bool $isApprovedByCoOwner = false)
    {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->threadRepositoryId . ':' . ($this->isApprovedByCoOwner ? 'approved' : 'unapproved');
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
        $this->finishOpening($thread);
    }

    public function failed(?\Throwable $exception): void
    {
        $row = ThreadRepository::query()->find($this->threadRepositoryId);
        $thread = $row === null ? null : Thread::query()->withoutGlobalScopes()->find($row->thread_id);

        if ($thread !== null) {
            $this->finishOpening($thread, $exception ?? new \RuntimeException('Job failed without exception'));
        }
    }

    /** An opening belongs to the primary's own pull request, unless the thread changed only its extra repositories. */
    private function finishOpening(Thread $thread, ?\Throwable $failure = null): void
    {
        $task = $thread->pullRequestTask();

        if ($task !== null && OpenPullRequest::changesOnlyExtras($thread)) {
            app(PullRequestOpening::class)->finish($task, $failure);
        }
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
        $base = $repository?->default_branch ?: 'main';
        $pull = $github->findOpenPullRequestForBranch($installationId, $fullName, $branch);
        $person = PullRequestAuthor::forThread($thread);
        $isOpenedNow = false;
        $asPerson = false;

        if ($pull === null) {
            try {
                // The task's summary speaks for the task's own repository only, and only when it is the "## Summary" report the prompt asks for: a turn can end on a
                // wrap-up line after waiting on background work. Otherwise the pull request is described by the subjects of its own commits.
                $isTaskReport = $task !== null && $task->repo === $row->repo && preg_match('/^##\s+Summary\s*$/mi', (string) $task->result_summary) === 1;
                $subjects = $isTaskReport ? null : self::commitSubjects($github->branchCommitMessages($installationId, $fullName, $base, $branch));
                $summary = $subjects === null ? $task->result_summary : ($subjects === [] ? null : "## Summary\n\n- " . implode("\n- ", $subjects));
                $prData = [
                    'title' => $this->title($thread, $task, $row->repo, $subjects),
                    'head' => $branch,
                    'base' => $base,
                    'body' => mb_convert_encoding(app(PullRequestBodyBuilder::class)->buildForThreadRepository(AgentSummaryParts::fromMarkdown($summary), $thread, $row), 'UTF-8', 'UTF-8'),
                ];
                ['pull' => $pull, 'asPerson' => $asPerson] = app(PullRequestAuthor::class)->open(
                    $person,
                    fn (?string $userToken): array => $github->createPullRequest($installationId, $fullName, $prData, $userToken),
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
     * The title of a pull request. For the task's own repository with a "## Summary" report: the generated title, else the
     * first line of the summary that is not a heading. Otherwise `$subjects` are the branch's commit subjects: a title
     * generated from them, else the first of them. Else a neutral fallback.
     *
     * @param  list<string>|null  $subjects
     */
    private function title(Thread $thread, ?YakTask $task, string $repoSlug, ?array $subjects): string
    {
        $fallback = Repository::isPublicByName($repoSlug) ? 'Changes by Yak' : $thread->title;

        if ($subjects !== null) {
            return (app(PullRequestTitle::class)->fromCommits($subjects) ?? Str::limit($subjects[0] ?? '', 100)) ?: $fallback;
        }

        $generated = $task === null ? null : app(PullRequestTitle::class)->generate($task);

        if ($generated !== null) {
            return $generated;
        }

        $firstLine = (string) Str::of((string) $task?->result_summary)->explode("\n")
            ->map(fn (string $line): string => trim($line))
            ->first(fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'));
        $firstLine = Str::of($firstLine)->replaceMatches('/^[>*\-\s]+/', '')->trim()->limit(100)->toString();

        return $firstLine !== '' ? $firstLine : $fallback;
    }

    /**
     * The first line of each commit message, without the task tag Yak puts in front ("[1234-followup-56] ").
     *
     * @param  list<string>  $messages
     * @return list<string>
     */
    private static function commitSubjects(array $messages): array
    {
        return array_values(array_filter(array_map(
            fn (string $message): string => trim((string) preg_replace('/^\[[^\]\s]+\]\s*/', '', strtok($message, "\n") ?: '')),
            $messages,
        )));
    }
}
