<?php

namespace App\Jobs;

use App\Ai\Agents\PullRequestNotesWriter;
use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\AgentSummaryParts;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\ChainMediaResolver;
use App\Services\PullRequestBodyUpdater;
use App\Services\PullRequestDescription\DescriptionImages;
use App\Services\PullRequestDescription\LegacyBody;
use App\Services\PullRequestDescription\OwnedPullRequest;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\ResponsibleAssignee;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Rebuilds the description of one open pull request that Yak opened before the structured description:
 * the summary and change list stay, the notes come from one model call over the diff, and text a person
 * added is kept at the end. A pull request that is closed, already rebuilt or not Yak's is left alone.
 */
class BackfillPullRequestDescriptionJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    /** Covers the three waits for a concurrent edit (see `handle`) as well as retries after an error. */
    public int $tries = 4;

    /** How often the job waits for a person who edits the description while the model writes. */
    public const int MAXIMUM_EDIT_WAITS = 3;

    public int $backoff = 60;

    /** Longer than the longest fan-out, so the lock outlasts the delay before the job runs. */
    public int $uniqueFor = 43200;

    public function __construct(
        public readonly string $repoSlug,
        public readonly int $prNumber,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return "{$this->repoSlug}#{$this->prNumber}";
    }

    public function handle(GitHubAppService $github, PullRequestBodyBuilder $builder, PullRequestBodyUpdater $updater, ResponsibleAssignee $assignee, DescriptionImages $images): void
    {
        $owned = OwnedPullRequest::find($this->repoSlug, $this->prNumber);
        $repository = Repository::where('slug', $this->repoSlug)->first();

        if ($owned === null || $repository === null) {
            return;
        }

        $installationId = (int) config('yak.channels.github.installation_id');
        $fullName = $repository->github_full_name;
        $pullRequest = $github->getPullRequest($installationId, $fullName, $this->prNumber);

        $botLogin = $github->confirmedAppBotLogin();

        if ($botLogin === null) {
            throw new \RuntimeException('Yak could not confirm its own bot login, so the pull request\'s author cannot be checked.');
        }

        if (! OwnedPullRequest::isYours($pullRequest, $botLogin, $fullName, $this->prNumber)) {
            Log::channel('yak')->warning('BackfillPullRequestDescriptionJob: the description was not rebuilt because the pull request\'s author is not Yak\'s bot', [
                'repo' => $this->repoSlug,
                'pr_number' => $this->prNumber,
                'author_login' => (string) ($pullRequest['user']['login'] ?? ''),
                'bot_login' => $botLogin,
            ]);

            return;
        }

        $legacy = LegacyBody::parse((string) ($pullRequest['body'] ?? ''));

        if (($pullRequest['state'] ?? null) !== 'open' || $legacy->isNewShape) {
            return;
        }

        // A thread repository pull request needs its thread to be rebuilt, so a missing one costs no model call.
        if ($owned->task === null && ($owned->threadRepository === null || Thread::query()->withoutGlobalScopes()->find($owned->threadRepository->thread_id) === null)) {
            return;
        }

        $oldDescription = filled($legacy->description) ? $legacy->description : $this->storedSummary($owned);
        $old = AgentSummaryParts::fromMarkdown($oldDescription);
        $notes = $this->notes($github, $installationId, $fullName, $oldDescription);
        $parts = new AgentSummaryParts($old->summary, $notes->whatToCheck ?? $old->whatToCheck, $notes->verified ?? $old->verified, $old->changes, $old->mergeDanger);
        $this->drawPoster($owned, $images);
        $isEditedMeanwhile = false;

        $isWritten = $updater->rewriteUsing($fullName, $this->prNumber, function (array $live) use ($owned, $builder, $legacy, $parts, &$isEditedMeanwhile): ?array {
            $liveBody = LegacyBody::parse((string) ($live['body'] ?? ''));

            if (($live['state'] ?? null) !== 'open' || $liveBody->isNewShape) {
                return null;
            }

            // A person's edit to the description is never overwritten: the job tries again from the edited text.
            if ($liveBody->description !== $legacy->description) {
                $isEditedMeanwhile = true;

                return null;
            }

            $body = $this->body($owned, $builder, $parts);

            if ($body === null) {
                return null;
            }

            $body = mb_convert_encoding($liveBody->extras === '' ? $body : "{$body}\n\n---\n\n{$liveBody->extras}", 'UTF-8', 'UTF-8');
            $title = (string) ($live['title'] ?? '');
            $newTitle = (string) preg_replace('/^Yak (?:Fix|Research): /', '', $title);

            return $newTitle === $title ? ['body' => $body] : ['title' => $newTitle, 'body' => $body];
        });

        if ($isEditedMeanwhile) {
            $this->waitForEdit();

            return;
        }

        if (! $isWritten) {
            return;
        }

        $this->afterWrite($owned, $repository, $installationId, $assignee);
    }

    /** Runs again in a minute, at most three times, then leaves the pull request as it is. */
    private function waitForEdit(): void
    {
        if ($this->attempts() <= self::MAXIMUM_EDIT_WAITS) {
            $this->release(60);

            return;
        }

        Log::channel('yak')->info('BackfillPullRequestDescriptionJob: the description kept changing, so it was left as it is', [
            'repo' => $this->repoSlug,
            'pr_number' => $this->prNumber,
        ]);
    }

    /**
     * Draws the walkthrough poster before the body lock, so the rebuilt body can show it. Best effort: without
     * it the body shows the thumbnail.
     */
    private function drawPoster(OwnedPullRequest $owned, DescriptionImages $images): void
    {
        try {
            $cutOwner = $owned->task === null ? null : app(ChainMediaResolver::class)->newestWithRole($owned->task, 'cut');

            if ($cutOwner !== null) {
                $images->poster($cutOwner);
            }
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('BackfillPullRequestDescriptionJob: drawing the poster failed', [
                'repo' => $this->repoSlug,
                'pr_number' => $this->prNumber,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function body(OwnedPullRequest $owned, PullRequestBodyBuilder $builder, AgentSummaryParts $parts): ?string
    {
        if ($owned->task !== null) {
            return $builder->build($owned->task, parts: $parts);
        }

        $thread = $owned->threadRepository === null ? null : Thread::query()->withoutGlobalScopes()->find($owned->threadRepository->thread_id);

        return $thread === null ? null : $builder->buildForThreadRepository($parts, $thread, $owned->threadRepository);
    }

    /** The task's or the thread's own summary, for a body that has no description block. */
    private function storedSummary(OwnedPullRequest $owned): ?string
    {
        if ($owned->task !== null) {
            return $owned->task->result_summary;
        }

        return YakTask::query()->withoutGlobalScopes()
            ->where('thread_id', $owned->threadRepository?->thread_id)
            ->whereNotNull('result_summary')
            ->latest('id')
            ->value('result_summary');
    }

    /** The notes from one model call, or null when there is nothing to rewrite or the call fails. */
    private function notes(GitHubAppService $github, int $installationId, string $fullName, ?string $oldDescription): ?AgentSummaryParts
    {
        if (trim((string) $oldDescription) === '') {
            return null;
        }

        try {
            $files = array_values($github->listPullRequestFilesOrFail($installationId, $fullName, $this->prNumber));
            $answer = (string) (new PullRequestNotesWriter)->prompt(PullRequestNotesWriter::input((string) $oldDescription, $files));

            return PullRequestNotesWriter::notes($answer);
        } catch (\Throwable $exception) {
            Log::channel('yak')->warning('BackfillPullRequestDescriptionJob: the notes writer failed', [
                'repo' => $this->repoSlug,
                'pr_number' => $this->prNumber,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /** The body is already written, so nothing here fails the job: a retry would find the new shape and stop. */
    private function afterWrite(OwnedPullRequest $owned, Repository $repository, int $installationId, ResponsibleAssignee $assignee): void
    {
        $steps = [
            fn () => ($owned->task ?? $owned->imageOwner) === null ? null : $assignee->assign($owned->task ?? $owned->imageOwner, $repository, $installationId, $this->prNumber),
            fn () => SyncPullRequestDescriptionJob::dispatch($this->repoSlug, $this->prNumber),
            fn () => $owned->task?->thread_id === null ? null : RefreshSiblingBlocksJob::dispatch($owned->task->thread_id),
        ];

        foreach ($steps as $step) {
            try {
                $step();
            } catch (\Throwable $exception) {
                Log::channel('yak')->warning('BackfillPullRequestDescriptionJob: a step after the rewrite failed', [
                    'repo' => $this->repoSlug,
                    'pr_number' => $this->prNumber,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
