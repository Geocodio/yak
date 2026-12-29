<?php

namespace App\Services\Reviews\App;

use App\DataTransferObjects\PreviewManifest;
use App\Enums\DeploymentStatus;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Models\ReviewCopy;
use App\Support\SecretRedactor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sets a copy up for a case. The case starts from the data that the copy had when it was made, so it is right again after
 * a person changed things by hand.
 *
 * @phpstan-import-type ReviewCase from ReviewCasePlan
 * @phpstan-import-type Plan from ReviewCasePlan
 * @phpstan-import-type Session from ReviewCaseRunner
 */
class ReviewCopyCases
{
    public function __construct(private readonly ReviewCaseRunner $runner, private readonly ReviewCopies $copies) {}

    /**
     * The cases a person sees for a commit: the ones Yak picked, then their own.
     *
     * @return Collection<int, ReviewCaseSet>
     */
    public function setsFor(Repository $repository, int $number, int $userId, ?string $headSha): Collection
    {
        return ReviewCaseSet::query()->where('repository_id', $repository->id)->where('pr_number', $number)
            ->when($headSha !== null, fn ($query) => $query->where('head_sha', $headSha))
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', $userId))
            ->orderByRaw('user_id is not null')->oldest('id')->get();
    }

    /**
     * Whether the person opened the app before any case said how to save its data. What they changed would then become
     * the start of every case, so the copy has to start over first.
     */
    public function needsCleanData(ReviewCopy $copy): bool
    {
        return ($copy->review_state['opened'] ?? false) === true && ! isset($copy->review_state['saved'])
            && in_array($copy->status, [DeploymentStatus::Running, DeploymentStatus::Hibernated], true);
    }

    /**
     * The same question for the job, once it is about to set up a case: the person can have picked it while the copy woke
     * up. The case stays, and the copy that starts over shows it.
     */
    public function startsOver(ReviewCopy $copy): bool
    {
        $state = $copy->fresh()->review_state ?? [];

        if (($state['opened'] ?? false) !== true || isset($state['saved']) || ($state['case']['status'] ?? null) !== 'setting') {
            return false;
        }

        $this->copies->restart($copy, keepsCommit: true);
        $copy->putState(['case' => $state['case']]);

        return true;
    }

    /** Remembers the case to show and lets the job of the copy set it up. */
    public function choose(ReviewCopy $copy, ReviewCaseSet $set, string $key): void
    {
        if ($this->needsCleanData($copy)) {
            $this->copies->restart($copy, keepsCommit: true);
        }

        $run = Str::random(8);
        $copy->putState(['case' => ['set' => $set->id, 'key' => $key, 'status' => 'setting', 'run' => $run]]);

        // Read after the write: a copy that becomes ready in between looks for this case itself.
        if ($copy->fresh()?->status === DeploymentStatus::Running) {
            RunReviewCopyJob::dispatch($copy->id, 'case', $run);
        }
    }

    /** The app runs: keep its data as the start of every case, and set up the case that the person sees first. */
    public function afterStart(ReviewCopy $copy, bool $isNew): void
    {
        $this->runner->install($copy->container_name);

        $isChosen = ($copy->review_state['case']['status'] ?? null) === 'setting';

        if ($isNew && ! $isChosen && $copy->review_side === 'head') {
            $set = $this->setsFor($copy->repository, (int) $copy->pr_number, $copy->review_user_id, $copy->current_commit_sha)->first(fn (ReviewCaseSet $set): bool => $set->status === 'ready');
            $first = collect($set->plan['cases'] ?? [])->firstWhere('kind', 'page');

            if ($set !== null && $first !== null) {
                $copy->putState(['case' => ['set' => $set->id, 'key' => $first['key'], 'status' => 'setting', 'run' => Str::random(8)]]);
                $isChosen = true;
            } elseif ($set?->plan !== null) {
                // No case opens by itself, but the person can use the app before they pick one. A save that fails is tried again then.
                rescue(fn () => $this->saveData($copy, $set->plan), report: false);
            }
        }

        if ($isChosen) {
            $this->prepare($copy, $isNew);
        }
    }

    /** @param  bool  $isNew  the copy was just made, so its data is clean */
    public function prepare(ReviewCopy $copy, bool $isNew = false): void
    {
        if (! $isNew && $this->startsOver($copy)) {
            return;
        }

        $chosen = $copy->fresh()->review_state['case'] ?? null;
        $set = $chosen === null ? null : ReviewCaseSet::query()->find((int) $chosen['set']);
        $case = collect($set->plan['cases'] ?? [])->firstWhere('key', $chosen['key'] ?? null);

        if ($chosen === null || $chosen['status'] !== 'setting') {
            return;
        }

        if ($set === null || $set->plan === null || $case === null) {
            $this->finish($copy, $chosen, ['status' => 'failed', 'error' => 'This case is gone. Yak picks new cases after new commits.']);

            return;
        }

        try {
            $this->saveData($copy, $set->plan);
            $result = $this->runner->run($copy->container_name, 'prepare', $this->urlInside($copy), $set->plan, $case, $copy->review_side === 'base');

            $this->finish($copy, $chosen, [
                'status' => $result['ok'] ? 'ready' : 'failed',
                'error' => $result['error'],
                'page' => $result['page'] ?? '/',
                // The app of the base branch does not have the new steps and texts yet.
                'steps' => $copy->review_side === 'base' ? [] : $result['steps'],
                'expect' => $copy->review_side === 'base' ? [] : $result['expect'],
                'ran' => $result['ran'],
                'output' => $result['output'],
                'exit_code' => $result['exitCode'],
                'session' => Crypt::encryptString(json_encode($result['session'], JSON_THROW_ON_ERROR)),
            ]);
        } catch (Throwable $exception) {
            $this->finish($copy, $chosen, ['status' => 'failed', 'error' => Str::limit(SecretRedactor::redact($exception->getMessage()), 500)]);
        }
    }

    /** The job of a case was lost. A case that the person chose after it has a job of its own. */
    public function giveUp(ReviewCopy $copy, ?string $run): void
    {
        $chosen = $copy->review_state['case'] ?? null;

        if ($chosen !== null && $chosen['status'] === 'setting' && $chosen['run'] === $run) {
            $this->finish($copy, $chosen, ['status' => 'failed', 'error' => 'Yak took too long to set this case up. Try again.']);
        }
    }

    /**
     * What the reviewer's browser needs to be signed in, once the case is ready.
     *
     * @return Session
     */
    public function sessionOf(ReviewCopy $copy): array
    {
        $sealed = $copy->review_state['case']['session'] ?? null;
        $empty = ['cookies' => [], 'storage' => []];

        return is_string($sealed) ? (rescue(fn () => json_decode(Crypt::decryptString($sealed), true)) ?? $empty) : $empty;
    }

    /** Port of the app as the tool inside the sandbox reaches it. */
    private function urlInside(ReviewCopy $copy): string
    {
        return 'http://localhost:' . PreviewManifest::fromArray($copy->preview_manifest)->defaultPort();
    }

    /**
     * The data is saved once per copy and per way to save it. The person's own case can bring other commands, and the copy
     * may have been changed by hand by then, so the first saved data goes back before it is saved the second way.
     *
     * @param  Plan  $plan
     */
    private function saveData(ReviewCopy $copy, array $plan): void
    {
        $saved = $copy->review_state['saved'] ?? null;
        $hash = hash('sha256', $plan['save'] . "\0" . $plan['restore']);

        if (($saved['hash'] ?? null) === $hash) {
            return;
        }

        // One by one: after a restore that failed, the changed data must not become the start of every case.
        foreach (array_filter([$saved['restore'] ?? '', $plan['save']]) as $command) {
            $result = $this->runner->run($copy->container_name, 'save', $this->urlInside($copy), ['save' => $command], null);

            if (! $result['ok']) {
                throw new \RuntimeException('Yak could not save the data of your copy. ' . $result['error']);
            }
        }

        $copy->putState(['saved' => ['hash' => $hash, 'restore' => $plan['restore']]]);
    }

    /**
     * A case that the person chose meanwhile wins over the one that just finished.
     *
     * @param  array<string, mixed>  $chosen
     * @param  array<string, mixed>  $result
     */
    private function finish(ReviewCopy $copy, array $chosen, array $result): void
    {
        if (($copy->fresh()->review_state['case']['run'] ?? null) === $chosen['run']) {
            $copy->putState(['case' => [...$chosen, ...$result]]);
        }
    }
}
