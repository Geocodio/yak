<?php

namespace App\Jobs\Reviews;

use App\Enums\DeploymentStatus;
use App\Exceptions\PreviewCommandFailed;
use App\Exceptions\ReviewCopyRefused;
use App\Models\ReviewCopy;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewManifestResolver;
use App\Services\Reviews\App\ReviewCopies;
use App\Services\Reviews\App\ReviewCopyCases;
use App\Services\Reviews\App\ReviewCopyShells;
use App\Services\Reviews\App\ReviewPullRequest;
use App\Support\SecretRedactor;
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

    public int $timeout = 900;

    public int $maxExceptions = 1;

    /**
     * @param  'case'|'remove'|'restart'|'shell'|'sleep'|'start'|'variables'|'wake'  $action
     * @param  string|null  $caseRun  the setup that a `case` job was made for
     */
    public function __construct(public int $copyId, public string $action, public ?string $caseRun = null)
    {
        // A start or a case takes minutes. The two workers of `yak-deployments` also wake threads and previews.
        $this->onQueue(in_array($action, ['remove', 'sleep'], true) ? 'yak-deployments' : 'yak-one-shots');
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping("review-copy:{$this->copyId}"))->releaseAfter(3)->expireAfter(960)];
    }

    public function handle(ReviewCopies $copies, ReviewCopyCases $cases, ReviewPullRequest $pullRequests, DeploymentContainerManager $containers, PreviewManifestResolver $manifests, ReviewCopyShells $shells): void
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
            default => $this->bringUp($copy, $copies, $cases, $pullRequests, $containers, $manifests, $shells),
        };
    }

    public function failed(?Throwable $exception): void
    {
        $copy = ReviewCopy::findAnyones($this->copyId);

        if ($copy !== null && $this->action === 'case') {
            app(ReviewCopyCases::class)->giveUp($copy, $this->caseRun);
        }

        if ($copy !== null && in_array($this->action, ['restart', 'start', 'wake'], true) && in_array($copy->status, [DeploymentStatus::Pending, DeploymentStatus::Starting], true)) {
            $this->failStart($copy, 'The start of your copy took too long.', app(ReviewCopies::class), app(ReviewCopyShells::class));
        }
    }

    private function bringUp(ReviewCopy $copy, ReviewCopies $copies, ReviewCopyCases $cases, ReviewPullRequest $pullRequests, DeploymentContainerManager $containers, PreviewManifestResolver $manifests, ReviewCopyShells $shells): void
    {
        if ($copy->status !== DeploymentStatus::Pending) {
            return;
        }

        if ($this->action === 'wake' && $cases->startsOver($copy)) {
            return;
        }

        try {
            if ($this->action === 'restart') {
                $containers->destroy($copy);
            }

            $commit = null;

            if ($this->action !== 'wake') {
                // The template can be a newer one since the person asked, and the earlier one is deleted then.
                $copy->update(['template_version' => $this->templateVersion($copy)]);
                $commit = $this->commit($copy, $pullRequests);

                // A branch can add the recipe itself, so the question is asked for its commit.
                if ($manifests->manifestFor($copy, $commit) === []) {
                    throw new ReviewCopyRefused('no_recipe', 'This repository has no .yak/preview.yml, so Yak does not know how to start the app.');
                }
            }

            if (! $copies->takePlace($copy)) {
                $copy->putState(['code' => 'waiting', 'waits_for' => $this->action]);

                return;
            }

            $copy->putState(['code' => null, 'step' => $commit === null ? 'start' : 'copy', 'started_at' => now()->getTimestamp(), 'builds' => $commit !== null]);

            if ($commit !== null) {
                $copy->putState(['variables_out' => null]);
                $containers->createFromTemplate($copy);
                $this->limit($copy);
                $copy->putState(['step' => 'start']);
            }

            $containers->start($copy, $commit, fn () => $copy->putState(['builds' => false]));
            $copy->putState(['step' => 'data']);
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
            Log::channel('yak')->log($exception instanceof PreviewCommandFailed ? 'info' : 'warning', 'A review copy did not start', ['copy' => $copy->id, 'error' => $exception->getMessage()]);
            $copy->putState(['code' => 'start_failed']);
            $this->failStart($copy, SecretRedactor::redact($exception->getMessage()), $copies, $shells);
        }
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

    private function commit(ReviewCopy $copy, ReviewPullRequest $pullRequests): string
    {
        $pullRequest = $pullRequests->read($copy->repository, (int) $copy->pr_number);
        $copy->putState(['latest_sha' => $pullRequest['headSha'], 'base_sha' => $pullRequest['baseSha']]);

        // Only a copy that starts over for clean data has a commit here: new commits wait until the person takes them.
        return $copy->current_commit_sha ?? ($copy->review_side === 'base' ? $pullRequest['baseSha'] : $pullRequest['headSha']);
    }

    private function templateVersion(ReviewCopy $copy): int
    {
        return (int) ($copy->repository->fresh()->current_template_version ?? $copy->template_version);
    }

    /** One copy can never take the memory of the others, also when its app starts a worker per processor. */
    private function limit(ReviewCopy $copy): void
    {
        $workers = max(1, (int) config('yak.review_app.web_workers'));

        foreach ([
            'limits.memory=' . max(512, (int) config('yak.review_app.memory_mb')) . 'MiB',
            "environment.WEB_CONCURRENCY={$workers}",
            "environment.PHP_CLI_SERVER_WORKERS={$workers}",
            "environment.OCTANE_WORKERS={$workers}",
        ] as $setting) {
            Process::timeout(30)->run(['incus', 'config', 'set', $copy->container_name, $setting])->throw();
        }
    }
}
