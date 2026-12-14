<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService;
use App\Enums\ConcernCheckFailure;
use App\Enums\CoOwnerRequestStatus;
use App\Models\CoOwnerRequest;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\ConcernCheck;
use App\Services\ReviewApprovalPolicy;
use App\Services\TaskLogger;
use App\Support\MarkdownText;
use App\Support\PersonName;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells the co-owner of an approved pull request when a follow-up push
 * touches a concern the approval did not cover. Each concern is flagged once.
 */
class PostScopeWideningCommentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Two classifier runs plus the GitHub calls. */
    public int $timeout = 150;

    public int $backoff = 300;

    public function __construct(
        public readonly YakTask $task,
        public readonly int $prNumber,
    ) {
        $this->onQueue('default');
    }

    public function handle(AppService $github, ConcernCheck $concernCheck): void
    {
        $request = CoOwnerRequest::where('root_task_id', $this->task->rootTask()->id)
            ->where('status', CoOwnerRequestStatus::Approved)
            ->latest('id')
            ->first();
        $repository = Repository::where('slug', $this->task->repo)->first();

        if ($request === null || $repository === null) {
            return;
        }

        if (! in_array('concern', $request->hold_reasons, true) || $request->matched_areas === []) {
            TaskLogger::info($this->task, 'Scope-widening check skipped on PR #' . $this->prNumber . ': the approval had no concern baseline.');

            return;
        }

        $concerns = $repository->settings()->concerns();

        if ($concerns === null) {
            return;
        }

        try {
            $installationId = (int) config('yak.channels.github.installation_id');
            $changed = $github->listPullRequestFilesOrFail($installationId, $repository->github_full_name, $this->prNumber);

            if (array_filter($changed, fn (array $file): bool => ! is_string($file['patch'] ?? null)) !== []) {
                $changed = app(ReviewApprovalPolicy::class)->withMissingPatches(
                    $repository,
                    $github->getPullRequestOrFail($installationId, $repository->github_full_name, $this->prNumber) ?? [],
                    $changed,
                );
            }

            $result = $concernCheck->check($concerns, array_values($changed));

            if ($result->failureCode === ConcernCheckFailure::ClassifierError) {
                throw new \RuntimeException('The concern classifier failed: ' . $result->failure);
            }

            if ($result->failure !== null || $result->isUncertain) {
                TaskLogger::info($this->task, 'Scope-widening check skipped on PR #' . $this->prNumber . ': ' . ($result->failure ?? 'the classifier was unsure') . '.');

                return;
            }

            $touched = array_values(array_unique(array_column($result->touchedConcerns, 'name')));

            foreach ($touched as $concern) {
                DB::transaction(function () use ($github, $request, $repository, $concern): void {
                    $locked = CoOwnerRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
                    $covered = [...array_column($locked->matched_areas, 'name'), ...$locked->notified_areas];

                    if (in_array($concern, $covered, true)) {
                        return;
                    }

                    TaskLogger::info($this->task, "Follow-up touches {$concern}");
                    $github->commentOnPullRequestOrFail(
                        (int) config('yak.channels.github.installation_id'),
                        $repository->github_full_name,
                        $this->prNumber,
                        $this->body($locked, $concern, $repository->isPublicOnGitHub()),
                    );

                    $locked->update(['notified_areas' => [...$locked->notified_areas, $concern]]);
                });
            }
        } catch (Throwable $exception) {
            $detail = $exception instanceof RequestException
                ? $exception->response->status() . ' ' . ($exception->response->json('message') ?? $exception->response->reason())
                : $exception->getMessage();
            $retry = $this->attempts() < $this->tries ? " Retrying in 5m ({$this->attempts()} of {$this->tries})." : '';
            TaskLogger::warning($this->task, "Could not post the scope-widening comment on PR #{$this->prNumber}: {$detail}. The PR is unchanged. Reviewers may not be notified of every new concern.{$retry}");

            throw $exception;
        }
    }

    private function body(CoOwnerRequest $request, string $concern, bool $isPublic): string
    {
        $login = (string) ($request->decided_by_login ?? $request->decidedBy?->github_login);
        $hasValidLogin = preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\z/', $login) === 1;
        // A public repository sees the GitHub login only, never a name from Yak's user table.
        $name = $isPublic ? '' : (PersonName::first((string) $request->decidedBy?->name) ?: ($hasValidLogin ? $login : ''));
        $mention = $hasValidLogin ? " @{$login}" : '';
        $concernName = MarkdownText::inline($concern);

        if ($isPublic && $hasValidLogin) {
            return "The latest push touches **{$concernName}**, which was not part of what @{$login} approved. @{$login}, can you take a look before this merges?";
        }

        if ($name === '') {
            return "The latest push touches **{$concernName}**, which was not part of what the co-owner approved. Can the co-owner take a look before this merges?";
        }

        $name = MarkdownText::inline($name);

        return "The latest push touches **{$concernName}**, which was not part of what **{$name}**{$mention} approved. {$name}, can you take a look before this merges?";
    }
}
