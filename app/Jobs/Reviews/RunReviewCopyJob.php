<?php

namespace App\Jobs\Reviews;

use App\DataTransferObjects\PreviewManifest;
use App\Enums\DeploymentStatus;
use App\Exceptions\DeploymentStartTimeoutException;
use App\Exceptions\PreviewCommandFailed;
use App\Exceptions\PreviewStartTooSlow;
use App\Exceptions\ReviewCopyRefused;
use App\Models\ReviewCopy;
use App\Services\DeploymentContainerManager;
use App\Services\PreviewManifestResolver;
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

    private function bringUp(ReviewCopy $copy, ReviewCopies $copies, ReviewCopyCases $cases, ReviewPullRequest $pullRequests, DeploymentContainerManager $containers, PreviewManifestResolver $manifests, ReviewCopyShells $shells): void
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

            if ($this->action !== 'wake') {
                // The template can be a newer one since the person asked, and the earlier one is deleted then.
                $copy->update(['template_version' => $this->templateVersion($copy)]);
                $commit = $this->commit($copy, $pullRequests);

                // A branch can add the recipe itself, so the question is asked for its commit.
                $recipe = $manifests->manifestFor($copy, $commit);

                if ($recipe === []) {
                    throw new ReviewCopyRefused('no_recipe', 'This repository has no .yak/preview.yml, so Yak does not know how to start the app.');
                }
            }

            if (! $copies->takePlace($copy)) {
                $copy->putState(['code' => 'waiting', 'waits_for' => $this->action]);

                return;
            }

            $allowed = ReviewStartLimit::allowed(PreviewManifest::fromArray($recipe), isWake: $commit === null);
            $deadline = min($lastMoment, now()->getTimestamp() + $allowed);
            $copy->forceFill(['preview_manifest' => $recipe])->saveQuietly();
            $copy->putState(['code' => null, 'note' => null, 'step' => $commit === null ? 'start' : 'copy', 'started_at' => now()->getTimestamp(), 'allowed' => $allowed, 'is_wake' => $commit === null, 'builds' => $commit !== null]);

            if ($commit !== null) {
                $copy->putState(['variables_out' => null]);
                $containers->createFromTemplate($copy);
                $this->limit($copy);
                $copy->putState(['step' => 'start']);
            }

            $containers->start($copy, $commit, $deadline, fn () => $copy->putState(['builds' => false]));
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
     * The code of the failure, and Yak's own sentence about it when the output alone does not say it.
     *
     * @return array{'start_failed'|'too_slow', string|null}
     */
    private function explain(ReviewCopy $copy, Throwable $exception, int $deadline): array
    {
        // The count of killed processes covers the whole life of the sandbox, so it says nothing about a start that ran into its limit.
        if (! $exception instanceof PreviewStartTooSlow && $this->ranOutOfMemory($copy)) {
            return ['start_failed', sprintf('A process was stopped because the copy ran out of memory. A copy has %s GB.', round((int) config('yak.review_app.memory_mb') / 1024, 1))];
        }

        $isProbe = $exception instanceof DeploymentStartTimeoutException && $exception->phase === 'health_probe';

        if (($exception instanceof PreviewStartTooSlow && $exception->isWholeStart) || ($isProbe && now()->getTimestamp() >= $deadline)) {
            $seconds = min((int) ($copy->review_state['allowed'] ?? 0), ReviewStartLimit::MAX_SECONDS);

            return ['too_slow', sprintf('Yak waits %s for a start of this repository. “%s” was still busy.', self::minutes($seconds), $this->busyStep($copy))];
        }

        if ($exception instanceof PreviewStartTooSlow) {
            return ['too_slow', sprintf('The recipe allows %s for “%s”. It was still busy.', self::minutes($exception->seconds), $this->busyStep($copy))];
        }

        if ($isProbe) {
            $manifest = PreviewManifest::fromArray($copy->preview_manifest);

            return ['start_failed', "The app did not answer at {$manifest->healthProbePath} within {$manifest->healthProbeTimeoutSeconds} seconds. The recipe sets this in health_probe_timeout_seconds."];
        }

        return ['start_failed', null];
    }

    /** The count of the whole sandbox, so it also has the processes of the containers inside it. */
    private function ranOutOfMemory(ReviewCopy $copy): bool
    {
        $events = rescue(fn (): string => Process::timeout(30)->run("incus exec {$copy->container_name} -- cat /sys/fs/cgroup/memory.events")->output(), '', report: false);

        return preg_match('/^oom_kill [1-9]/m', $events) === 1;
    }

    private function busyStep(ReviewCopy $copy): string
    {
        $progress = ReviewCopyOutput::progress($copy);

        return collect($progress['steps'])->firstWhere('key', $progress['step'])['label'] ?? 'The start';
    }

    private static function minutes(int $seconds): string
    {
        $minutes = max(1, (int) round($seconds / 60));

        return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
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
