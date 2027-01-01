<?php

namespace App\Jobs\Reviews;

use App\DataTransferObjects\PreviewManifest;
use App\Enums\DeploymentStatus;
use App\Exceptions\PreviewCommandFailed;
use App\Exceptions\ReviewCopyRefused;
use App\Jobs\Reviews\Concerns\StartsReviewSandbox;
use App\Models\ReviewBuild;
use App\Services\DeploymentContainerManager;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\App\ReviewCopyOutput;
use App\Services\Reviews\App\ReviewPullRequest;
use App\Services\Reviews\App\ReviewStartLimit;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Builds the app of one commit and keeps its stopped sandbox, or removes that sandbox. */
class RunReviewBuildJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;
    use StartsReviewSandbox;

    public int $timeout = ReviewStartLimit::JOB_SECONDS;

    public int $maxExceptions = 1;

    /** The sweep asks every minute for a build that waits in the line. A job that was lost blocks it no longer than this. */
    public int $uniqueFor = 600;

    /** @param  'build'|'remove'  $action */
    public function __construct(public int $buildId, public string $action)
    {
        $this->onQueue($action === 'remove' ? 'yak-deployments' : 'yak-one-shots');
    }

    public function uniqueId(): string
    {
        return "{$this->buildId}:{$this->action}";
    }

    public function retryUntil(): \DateTimeInterface
    {
        // Long enough for a removal to wait behind the build.
        return now()->addSeconds(2 * ReviewStartLimit::LOCK_SECONDS);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("review-build:{$this->buildId}"))->releaseAfter(30)->expireAfter($this->timeout + 60)];
    }

    public function handle(ReviewBuilds $builds, ReviewCopies $copies, ReviewPullRequest $pullRequests, DeploymentContainerManager $containers): void
    {
        $build = $this->find();

        if ($build === null) {
            return;
        }

        if ($this->action === 'remove') {
            $containers->destroy($build);
            $build->delete();

            return;
        }

        if ($build->status !== DeploymentStatus::Pending || ! $builds->takePlace($build)) {
            return;
        }

        // Setup can have made a new template while the build waited, and the earlier one is deleted then.
        $build->update(['template_version' => (int) ($build->repository->fresh()->current_template_version ?? $build->template_version)]);
        $allowed = ReviewStartLimit::allowed(PreviewManifest::fromArray($build->preview_manifest), isWake: false);
        $deadline = now()->getTimestamp() + min($allowed, ReviewStartLimit::MAX_SECONDS);

        try {
            if ($build->pr_number !== null) {
                // The author can have lost their access, or the pull request can be closed, since the build was asked for.
                $pullRequest = $pullRequests->read($build->repository, $build->pr_number);
                $build->putState(['is_newest' => in_array($build->current_commit_sha, [$pullRequest['headSha'], $pullRequest['baseSha']], true)]);
            }

            $build->putState(['step' => 'copy', 'started_at' => now()->getTimestamp(), 'allowed' => $allowed]);
            $nightly = $builds->startingPointOf($build);
            $build->putState(['started_from' => $nightly?->id]);
            $containers->createFromTemplate($build, $nightly?->container_name);
            $this->limit($build);
            $build->putState(['step' => 'start']);
            $containers->start($build, $build->current_commit_sha, $deadline);
            $build->putState(['step' => 'save', 'step_at' => now()->getTimestamp()]);
            $containers->stopForCloning($build);
            $build->putState(['saved_at' => now()->getTimestamp()]);
            $copies->move($build, DeploymentStatus::Hibernated);
            Log::channel('yak')->info('Saved the build of a commit', ['build' => $build->id, 'repository' => $build->repository->slug, 'pr_number' => $build->pr_number, 'seconds' => array_column(ReviewCopyOutput::progress($build)['steps'], 'seconds', 'key')]);
        } catch (ReviewCopyRefused $refused) {
            $build->putState(['code' => $refused->reason]);
            $copies->fail($build, $refused->getMessage());
        } catch (Throwable $exception) {
            Log::channel('yak')->log($exception instanceof PreviewCommandFailed ? 'info' : 'warning', 'The build of a commit failed', ['build' => $build->id, 'error' => ReviewCopyOutput::redact($exception->getMessage())]);
            // Read before the sandbox goes, which forgets what was killed.
            [$code, $note] = $this->explain($build, $exception, $deadline);
            $build->putState(['code' => $code, 'note' => $note]);
            // Before the build reads as failed, because a copy that waits is cloned from it then.
            $this->keepFailed($build, $containers);
            $copies->fail($build, trim("{$note}\n\n" . ($code === 'too_slow' ? '' : ReviewCopyOutput::redact($exception->getMessage()))));
        }

        $builds->finished($build);
    }

    public function failed(?Throwable $exception): void
    {
        $build = $this->find();

        if ($build === null || $this->action !== 'build' || $build->status !== DeploymentStatus::Starting) {
            return;
        }

        $reason = sprintf('Yak stopped waiting after %s. “%s” was still busy.', self::minutes(now()->getTimestamp() - (int) ($build->review_state['started_at'] ?? now()->getTimestamp())), $this->busyStep($build));
        $build->putState(['code' => 'too_slow', 'note' => $reason]);
        $this->keepFailed($build, app(DeploymentContainerManager::class));
        app(ReviewCopies::class)->fail($build, $reason);
        app(ReviewBuilds::class)->finished($build);
    }

    /** Stopped, so it uses no memory. The copies that waited are cloned from it, for a terminal in which a person looks for the cause. */
    private function keepFailed(ReviewBuild $build, DeploymentContainerManager $containers): void
    {
        try {
            $containers->stopForCloning($build);
        } catch (Throwable) {
            // It never came to be, or it does not stop. The sweep tries the removal again with the row.
            rescue(fn () => $containers->destroy($build));
        }
    }

    private function find(): ?ReviewBuild
    {
        return ReviewBuild::query()->withoutGlobalScopes()->where('review_side', ReviewBuild::SIDE)->find($this->buildId);
    }
}
