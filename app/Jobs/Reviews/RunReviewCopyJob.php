<?php

namespace App\Jobs\Reviews;

use App\DataTransferObjects\PreviewManifest;
use App\Enums\DeploymentStatus;
use App\Exceptions\PreviewCommandFailed;
use App\Exceptions\ReviewCopyRefused;
use App\Jobs\Reviews\Concerns\StartsReviewSandbox;
use App\Models\Dataset;
use App\Models\ReviewBuild;
use App\Models\ReviewCopy;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewManifestResolver;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\App\ReviewCopyCases;
use App\Services\Reviews\App\ReviewCopyOutput;
use App\Services\Reviews\App\ReviewCopyShells;
use App\Services\Reviews\App\ReviewPullRequest;
use App\Services\Reviews\App\ReviewStartLimit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/** All work in the sandbox of one copy. Two of these never run for the same copy at the same time. */
class RunReviewCopyJob implements ShouldQueue
{
    use Queueable;
    use StartsReviewSandbox;

    /** The limit of a case, a sleep and a removal. A start takes its own from ReviewStartLimit. */
    private const int SHORT_SECONDS = 900;

    public int $timeout = self::SHORT_SECONDS;

    public int $maxExceptions = 1;

    /**
     * @param  'case'|'remove'|'restart'|'shell'|'sleep'|'start'|'variables'|'wake'  $action
     * @param  string|null  $caseRun  the setup that a `case` job was made for
     */
    public function __construct(public int $copyId, public string $action, public ?string $caseRun = null)
    {
        // A start or a case takes minutes. The two workers of `yak-deployments` also wake threads and previews.
        $this->onQueue(in_array($action, ['remove', 'sleep'], true) ? 'yak-deployments' : 'yak-one-shots');

        if ($this->isStart()) {
            $this->timeout = ReviewStartLimit::JOB_SECONDS;
        }
    }

    public function retryUntil(): \DateTimeInterface
    {
        // Long enough to wait behind a start of the same copy.
        return now()->addSeconds(2 * ReviewStartLimit::LOCK_SECONDS);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("review-copy:{$this->copyId}"))->releaseAfter(3)->expireAfter($this->timeout + 60)];
    }

    public function handle(ReviewCopies $copies, ReviewCopyCases $cases, ReviewPullRequest $pullRequests, DeploymentContainerManager $containers, PreviewManifestResolver $manifests, ReviewBuilds $builds, ReviewCopyShells $shells): void
    {
        $copy = ReviewCopy::findAnyones($this->copyId);

        if ($copy === null) {
            return;
        }

        match ($this->action) {
            'remove' => $copies->remove($copy),
            // The person can have come back since the sweep asked for the sleep.
            'sleep' => $copies->isIdle($copy) ? $copies->sleep($copy) : null,
            'shell' => $shells->startSandbox($copy),
            'variables' => $shells->restartWithoutVariables($copy),
            'case' => $copy->status === DeploymentStatus::Running ? $cases->prepare($copy) : null,
            default => $this->bringUp($copy, $copies, $cases, $pullRequests, $containers, $manifests, $builds, $shells),
        };
    }

    public function failed(?Throwable $exception): void
    {
        $copy = ReviewCopy::findAnyones($this->copyId);

        if ($copy !== null && $this->action === 'case') {
            app(ReviewCopyCases::class)->giveUp($copy, $this->caseRun);
        }

        if ($copy !== null && $this->isStart() && in_array($copy->status, [DeploymentStatus::Pending, DeploymentStatus::Starting], true)) {
            $startedAt = $copy->review_state['started_at'] ?? null;
            $reason = $startedAt === null ? 'The start of your copy took too long.' : sprintf('Yak stopped waiting after %s. “%s” was still busy.', self::minutes(now()->getTimestamp() - $startedAt), $this->busyStep($copy));
            $copy->putState(['code' => 'too_slow', 'note' => $reason]);
            $this->failStart($copy, $reason, app(ReviewCopies::class), app(ReviewCopyShells::class));
        }
    }

    private function isStart(): bool
    {
        return in_array($this->action, ['restart', 'start', 'wake'], true);
    }

    private function bringUp(ReviewCopy $copy, ReviewCopies $copies, ReviewCopyCases $cases, ReviewPullRequest $pullRequests, DeploymentContainerManager $containers, PreviewManifestResolver $manifests, ReviewBuilds $builds, ReviewCopyShells $shells): void
    {
        if ($copy->status !== DeploymentStatus::Pending) {
            return;
        }

        if ($this->action === 'wake' && $cases->startsOver($copy)) {
            return;
        }

        $lastMoment = now()->getTimestamp() + ReviewStartLimit::MAX_SECONDS;
        $deadline = $lastMoment;

        try {
            if ($this->action === 'restart') {
                $containers->destroy($copy);
            }

            $commit = null;
            $recipe = $copy->preview_manifest ?? [];
            $build = null;

            if ($this->action !== 'wake') {
                // The template can be a newer one since the person asked, and the earlier one is deleted then.
                $copy->update(['template_version' => $this->templateVersion($copy)]);
                $commit = $this->commit($copy, $pullRequests);

                // A branch can add the recipe itself, so the question is asked for its commit.
                $recipe = $manifests->manifestFor($copy, $commit);

                if ($recipe === []) {
                    throw new ReviewCopyRefused('no_recipe', 'This repository has no .yak/preview.yml, so Yak does not know how to start the app.');
                }

                if (ReviewBuilds::saves($copy->repository, $recipe)) {
                    $build = $this->build($copy, $commit, $recipe, $builds);

                    if ($build->status !== DeploymentStatus::Hibernated) {
                        $build->status === DeploymentStatus::Failed ? $this->failLike($copy, $build, $copies, $containers) : $this->waitFor($copy, $build, $recipe);

                        return;
                    }
                }
            }

            if (! $copies->takePlace($copy)) {
                $copy->putState(['code' => 'waiting', 'waits_for' => $this->action]);

                return;
            }

            $allowed = ReviewStartLimit::allowed(PreviewManifest::fromArray($recipe), isWake: $commit === null || ($build !== null && ! $this->hasDataset($copy)));
            $deadline = min($lastMoment, now()->getTimestamp() + $allowed);
            $copy->forceFill(['preview_manifest' => $recipe])->saveQuietly();
            $copy->putState(['code' => null, 'note' => null, 'step' => $commit === null ? 'start' : 'copy', 'started_at' => now()->getTimestamp(), 'allowed' => $allowed, 'is_wake' => $commit === null, 'is_built' => $build !== null, 'builds' => $commit !== null]);

            if ($commit !== null) {
                $copy->putState(['variables_out' => null]);
                $containers->createFromTemplate($copy, $build?->container_name);
                $this->limit($copy);
                $copy->putState(['step' => 'start']);
            }

            $containers->start($copy, $commit, $deadline, fn () => $copy->putState(['builds' => false]), isBuilt: $build !== null);
            $copy->putState(['step' => 'data', 'step_at' => now()->getTimestamp()]);
            $cases->afterStart($copy, isNew: $commit !== null);

            // It starts over for a case that was picked meanwhile, in a job of its own.
            if ($copy->status !== DeploymentStatus::Starting) {
                return;
            }

            $copies->move($copy, DeploymentStatus::Running, ['failure_reason' => null, 'last_accessed_at' => now()]);

            // The person can have chosen another case while this one was set up.
            $chosen = $copy->review_state['case'] ?? null;

            if (($chosen['status'] ?? null) === 'setting') {
                self::dispatch($copy->id, 'case', $chosen['run']);
            }
        } catch (ReviewCopyRefused $refused) {
            $copy->putState(['code' => $refused->reason]);
            $copies->fail($copy, $refused->getMessage());
        } catch (Throwable $exception) {
            // A command of the branch that fails is a fact about the pull request, and the person reads it on the page.
            Log::channel('yak')->log($exception instanceof PreviewCommandFailed ? 'info' : 'warning', 'A review copy did not start', ['copy' => $copy->id, 'error' => ReviewCopyOutput::redact($exception->getMessage())]);
            // Read before the stop, which forgets what was killed.
            [$code, $note] = $this->explain($copy, $exception, $deadline);
            $copy->putState(['code' => $code, 'note' => $note]);
            $this->failStart($copy, trim("{$note}\n\n" . ($code === 'too_slow' ? '' : ReviewCopyOutput::redact($exception->getMessage()))), $copies, $shells);
        }
    }

    /**
     * The build that the copy starts from. The one it waited for counts also when it failed: a new one would fail again.
     *
     * @param  array<string, mixed>  $recipe
     */
    private function build(ReviewCopy $copy, string $commit, array $recipe, ReviewBuilds $builds): ReviewBuild
    {
        $waitedFor = $this->waitedFor($copy);

        return $waitedFor?->status === DeploymentStatus::Failed
            ? $waitedFor
            : $builds->request($copy->repository, (int) $copy->pr_number, $commit, $recipe, $copy->review_side);
    }

    private function waitedFor(ReviewCopy $copy): ?ReviewBuild
    {
        $id = $copy->review_state['build'] ?? null;

        return $id === null ? null : ReviewBuild::query()->withoutGlobalScopes()->whereKey($id)->first();
    }

    /**
     * The build starts this job again when it ends, so the copy holds no worker and no place meanwhile.
     *
     * @param  array<string, mixed>  $recipe
     */
    private function waitFor(ReviewCopy $copy, ReviewBuild $build, array $recipe): void
    {
        $copy->forceFill(['preview_manifest' => $recipe])->saveQuietly();
        $copy->putState([
            'code' => 'building', 'note' => null, 'build' => $build->id, 'waits_for' => 'start', 'is_wake' => false, 'is_built' => false,
            'started_at' => $copy->review_state['started_at'] ?? now()->getTimestamp(),
            'allowed' => ReviewStartLimit::allowed(PreviewManifest::fromArray($recipe), isWake: false),
        ]);

        // It can have ended before the copy said that it waits.
        if (! in_array($build->fresh()?->status, [DeploymentStatus::Pending, DeploymentStatus::Starting], true)) {
            self::dispatch($copy->id, 'start');
        }
    }

    private function failLike(ReviewCopy $copy, ReviewBuild $build, ReviewCopies $copies, DeploymentContainerManager $containers): void
    {
        $code = $build->review_state['code'] ?? 'start_failed';

        // The sandbox of the failed build, stopped, so the person can look for the cause in a terminal. It takes no place.
        if (! in_array($code, ['closed', 'refused'], true)) {
            rescue(function () use ($copy, $build, $containers): void {
                $containers->createFromTemplate($copy, $build->container_name);
                $this->limit($copy);
            }, report: false);
        }

        $copy->putState(['code' => $code, 'note' => $build->review_state['note'] ?? null]);
        $copies->fail($copy, (string) $build->failure_reason);
    }

    /**
     * A copy that failed is in no place, so it may use no memory either. But a person with a terminal in it looks for the
     * cause right now, so their sandbox runs on and keeps its place until nobody uses it.
     */
    private function failStart(ReviewCopy $copy, string $reason, ReviewCopies $copies, ReviewCopyShells $shells): void
    {
        $isKept = $shells->hasOpenShell($copy);
        $copy->putState(['awake' => $isKept ? now()->getTimestamp() : null, 'builds' => false]);
        $copies->fail($copy, $reason);

        if (! $isKept) {
            Process::timeout(60)->run("incus stop {$copy->container_name} --force 2>/dev/null");
        }
    }

    private function hasDataset(ReviewCopy $copy): bool
    {
        return Dataset::query()->where('repository_id', $copy->repository_id)->whereNotNull('current_version_id')->exists();
    }

    private function commit(ReviewCopy $copy, ReviewPullRequest $pullRequests): string
    {
        $pullRequest = $pullRequests->read($copy->repository, (int) $copy->pr_number);
        $copy->putState(['latest_sha' => $pullRequest['headSha'], 'base_sha' => $pullRequest['baseSha']]);

        // Only a copy that starts over for clean data has a commit here: new commits wait until the person takes them.
        // The same goes for the commit whose build the copy waited for.
        return $copy->current_commit_sha ?? $this->waitedFor($copy)->current_commit_sha ?? ($copy->review_side === 'base' ? $pullRequest['baseSha'] : $pullRequest['headSha']);
    }

    private function templateVersion(ReviewCopy $copy): int
    {
        return (int) ($copy->repository->fresh()->current_template_version ?? $copy->template_version);
    }
}
