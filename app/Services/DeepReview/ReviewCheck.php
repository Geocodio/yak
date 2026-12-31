<?php

namespace App\Services\DeepReview;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\DataTransferObjects\DeepReviewPlan;
use App\DataTransferObjects\ReviewFinding;
use App\DataTransferObjects\TaskStop;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\YakTask;
use App\Support\ReviewWording;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Log;

/**
 * The "Yak check" check on the reviewed commit, for a repository that has the
 * deep pass on: running while the review runs, completed when it is done. The
 * check run id lives in the task's context (`review_check_run_id`). Every call
 * is best effort: a failure is logged and never reaches the review, the task
 * or the approval.
 */
class ReviewCheck
{
    private const CONTEXT_KEY = 'review_check_run_id';

    private const COMPLETED_KEY = 'review_check_completed';

    /**
     * Creates the check when the review job starts. A retried job keeps the check of the earlier attempt.
     *
     * @param  array<string, mixed>  $metadata  the task's context, which gets the check run id
     */
    public function start(YakTask $task, Repository $repository, array &$metadata): void
    {
        try {
            if (! $repository->settings()->deepReviewEnabled() || isset($metadata[self::CONTEXT_KEY])) {
                return;
            }

            [$title, $summary] = ReviewWording::CHECK_REVIEWING;
            $checkRunId = app(GitHubAppService::class)->createCheckRun(
                $this->installationId(),
                $repository->github_full_name,
                array_filter([
                    'name' => ReviewWording::CHECK_NAME,
                    'head_sha' => (string) $metadata['head_sha'],
                    'status' => 'in_progress',
                    'details_url' => TaskPageUrl::forGitHub($task),
                    'output' => ['title' => $title, 'summary' => $summary],
                ], fn (mixed $value): bool => $value !== null),
            );

            if ($checkRunId === null) {
                return;
            }

            $metadata[self::CONTEXT_KEY] = $checkRunId;
            $context = json_decode((string) $task->context, true) ?: [];
            $context[self::CONTEXT_KEY] = $checkRunId;
            $task->update(['context' => json_encode($context)]);
        } catch (\Throwable $exception) {
            Log::warning('Could not create the Yak review check', ['task_id' => $task->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * The first review is posted: the check keeps running when a deep review follows, and is completed otherwise.
     *
     * @param  array<int, ReviewFinding>  $findings  the findings of the first review
     */
    public function firstReviewPosted(YakTask $task, DeepReviewPlan $plan, array $findings): void
    {
        if ($plan->shouldRun) {
            [$title, $summary] = ReviewWording::CHECK_DEEP_RUNNING;
            $this->update($task, ['status' => 'in_progress', 'output' => ['title' => $title, 'summary' => $summary]]);

            return;
        }

        $this->completeWith($task, ReviewWording::tally(array_column($findings, 'severity')));
    }

    /**
     * The review is done: completes the check with the counts of the whole review.
     */
    public function complete(YakTask $task, PrReview $review): void
    {
        try {
            $this->completeWith($task, $review->deep_review['tally'] ?? ReviewWording::tally($review->comments()->pluck('severity')->all()));
        } catch (\Throwable $exception) {
            Log::warning('Could not complete the Yak review check', ['task_id' => $task->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * The review did not finish. The title tells whether the first review made it onto the pull request.
     */
    public function failed(YakTask $task, ?TaskStop $stop = null): void
    {
        try {
            [$title, $summary] = PrReview::where('yak_task_id', $task->id)->exists()
                ? ReviewWording::CHECK_DEEP_FAILED
                : ReviewWording::CHECK_REVIEW_FAILED;

            if ($stop !== null && TaskStop::isAccountStop($stop)) {
                [$title, $summary] = ReviewWording::checkAccountStopped($title, $stop);
            }

            $this->finish($task, $this->completed('neutral', $title, $summary));
        } catch (\Throwable $exception) {
            Log::warning('Could not complete the Yak review check', ['task_id' => $task->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * A newer review round replaced this review's deep review before it started: the check completes as neutral.
     */
    public function superseded(YakTask $task): void
    {
        [$title, $summary] = ReviewWording::CHECK_SUPERSEDED;
        $this->finish($task, $this->completed('neutral', $title, $summary));
    }

    /**
     * @param  array{blocking: int, should_fix: int, questions: int, nits?: int}  $tally
     */
    private function completeWith(YakTask $task, array $tally): void
    {
        $this->finish($task, $this->completed(
            ReviewWording::checkConclusion($tally['blocking'], $tally['should_fix'], $tally['questions']),
            ReviewWording::checkTitle($tally['blocking'], $tally['should_fix'], $tally['questions'], $tally['nits'] ?? 0),
            ReviewWording::CHECK_DONE_SUMMARY,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function completed(string $conclusion, string $title, string $summary): array
    {
        return [
            'status' => 'completed',
            'conclusion' => $conclusion,
            'completed_at' => now()->toIso8601String(),
            'output' => ['title' => $title, 'summary' => $summary],
        ];
    }

    /**
     * Completes the check once: the context remembers that it was completed.
     *
     * @param  array<string, mixed>  $changes
     */
    private function finish(YakTask $task, array $changes): void
    {
        try {
            $context = json_decode((string) $task->context, true);
            if (! is_array($context) || ($context[self::COMPLETED_KEY] ?? false)) {
                return;
            }

            if ($this->update($task, $changes)) {
                $context[self::COMPLETED_KEY] = true;
                $task->update(['context' => json_encode($context)]);
            }
        } catch (\Throwable $exception) {
            Log::warning('Could not complete the Yak review check', ['task_id' => $task->id, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function update(YakTask $task, array $changes): bool
    {
        try {
            $context = json_decode((string) $task->context, true);
            $checkRunId = is_array($context) ? ($context[self::CONTEXT_KEY] ?? null) : null;
            $repositoryName = Repository::where('slug', $task->repo)->value('github_full_name');

            if ($checkRunId === null || $repositoryName === null) {
                return false;
            }

            return app(GitHubAppService::class)->updateCheckRun($this->installationId(), (string) $repositoryName, (int) $checkRunId, ['name' => ReviewWording::CHECK_NAME, ...$changes]);
        } catch (\Throwable $exception) {
            Log::warning('Could not update the Yak review check', ['task_id' => $task->id, 'error' => $exception->getMessage()]);

            return false;
        }
    }

    private function installationId(): int
    {
        return (int) config('yak.channels.github.installation_id');
    }
}
