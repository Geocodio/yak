<?php

namespace App\Services\Reviews\App;

use App\Channels\GitHub\AppService;
use App\Enums\DeploymentStatus;
use App\Enums\TaskMode;
use App\Jobs\Reviews\RequestReviewBuildJob;
use App\Jobs\Reviews\RunReviewBuildJob;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\Repository;
use App\Models\ReviewBuild;
use App\Models\ReviewCopy;
use App\Models\YakTask;
use App\Services\DeploymentContainerManager;
use App\Services\SandboxPoolUsage;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The saved builds that the copies of a review start from: one for each commit of a pull request that somebody looks at,
 * and one of the default branch for each night, which the builds of the pull requests start from.
 *
 * @phpstan-type Side 'base'|'head'
 */
class ReviewBuilds
{
    /** With the starts of the copies, this leaves a worker for turns and reviews. */
    public const int AT_ONCE = 3;

    /** Builds that nobody waits for leave a place for one that somebody does. */
    public const int AT_ONCE_AHEAD = 2;

    /** Commits often come in a row, so only the last one is built ahead. */
    public const int WAIT_AFTER_COMMITS_MINUTES = 5;

    private const int NIGHTLY_KEPT = 7;

    private const int IN_USE_DAYS = 7;

    private const int OLD_DAYS = 14;

    /** This far below the watermark at which the sandboxes of threads go, saved builds go and none is made ahead. */
    private const int PERCENT_BELOW_WATERMARK = 5;

    /** A clone that started before the build was given up can still read it: longer than the copy may take. */
    private const int REMOVE_AFTER_MINUTES = 15;

    /** Work that does not need the build now starts without it when it waited in the line for this long. */
    private const int LINE_MINUTES = 30;

    public function __construct(
        private readonly AppService $github,
        private readonly SandboxCapacity $capacity,
        private readonly SandboxPoolUsage $pool,
    ) {}

    /**
     * A recipe without a refresh builds nothing, so there is nothing to save. A repository can also build with its
     * `.yak/preview.sh`, as the last read of the default branch has it.
     *
     * @param  array<string, mixed>  $recipe
     */
    public static function saves(Repository $repository, array $recipe): bool
    {
        return $recipe !== [] && ((string) ($recipe['checkout_refresh'] ?? '') !== '' || $repository->storedSettings()->hasPreviewScript());
    }

    /**
     * The newest build of the commit that is ready, made now, in the line or failed. A build from another template or with
     * other commands does not count.
     *
     * @param  array<string, mixed>  $recipe
     */
    public function find(Repository $repository, ?int $number, string $commit, array $recipe): ?ReviewBuild
    {
        return $this->of($repository)
            ->where('current_commit_sha', $commit)
            ->where(fn (Builder $query) => $query->whereNull('pr_number')->orWhere('pr_number', $number))
            ->where('template_version', (int) $repository->fresh()?->current_template_version)
            ->whereNotIn('status', [DeploymentStatus::Destroying->value, DeploymentStatus::Destroyed->value])
            ->latest('id')->get()
            ->filter(fn (ReviewBuild $build): bool => self::commandsOf($build->preview_manifest ?? []) === self::commandsOf($recipe))
            // A nightly build of the same commit that failed or still waits never hides one that is ready.
            ->sortByDesc(fn (ReviewBuild $build): bool => $build->status === DeploymentStatus::Hibernated)->first();
    }

    /**
     * @param  array<string, mixed>  $recipe
     */
    public function findReady(Repository $repository, int $number, string $commit, array $recipe): ?ReviewBuild
    {
        $build = $this->find($repository, $number, $commit, $recipe);

        return $build?->status === DeploymentStatus::Hibernated ? $build : null;
    }

    /**
     * The build of a commit, asked for when there is none. One that failed is tried again.
     *
     * @param  array<string, mixed>  $recipe
     * @param  Side  $side
     */
    public function request(Repository $repository, ?int $number, string $commit, array $recipe, string $side = 'head'): ReviewBuild
    {
        return Cache::lock("review-build:{$repository->id}:{$commit}", 10)->block(5, function () use ($repository, $number, $commit, $recipe, $side): ReviewBuild {
            $known = $this->find($repository, $number, $commit, $recipe);

            if ($known !== null && $known->status !== DeploymentStatus::Failed) {
                return $known;
            }

            $container = 'deploy-' . Str::lower((string) Str::ulid());
            $build = ReviewBuild::query()->create([
                'repository_id' => $repository->id,
                'branch_name' => self::line($number, $side) . $container,
                // The proxy serves only the hosts below the suffix of the previews, so nothing ever opens this one.
                'hostname' => "{$container}.build",
                'container_name' => $container,
                'template_version' => (int) $repository->fresh()?->current_template_version,
                'current_commit_sha' => $commit,
                'pr_number' => $number,
                'review_side' => ReviewBuild::SIDE,
                'preview_manifest' => $recipe,
                'last_accessed_at' => now(),
            ]);
            RunReviewBuildJob::dispatch($build->id, 'build');

            return $build;
        });
    }

    /** Builds a pull request before somebody opens it. Only for a repository whose pull requests are reviewed in Yak. */
    public function requestAhead(Repository $repository, int $number, string $headSha, bool $isPush): void
    {
        if (ReviewCopies::hasHostname() && $this->isInUse($repository)) {
            RequestReviewBuildJob::dispatch($repository->id, $number, $headSha)->delay($isPush ? now()->addMinutes(self::WAIT_AFTER_COMMITS_MINUTES) : null);
        }
    }

    /** Builds the default branch of every repository that is reviewed in Yak. */
    public function requestNightly(): void
    {
        if (ReviewCopies::hasHostname()) {
            Repository::query()->withoutVisibilityScope()->where('is_active', true)->whereNotNull('sandbox_snapshot')->get()
                ->filter($this->isInUse(...))
                ->each(fn (Repository $repository) => RequestReviewBuildJob::dispatch($repository->id));
        }
    }

    /**
     * Whether work that can also build for itself should wait for the build of a commit. It asks for a build that nobody
     * made yet.
     *
     * @param  array<string, mixed>  $recipe
     */
    public function isWorthWaiting(Repository $repository, int $number, string $commit, array $recipe): bool
    {
        if (! self::saves($repository, $recipe)) {
            return false;
        }

        $build = $this->find($repository, $number, $commit, $recipe);

        // On a full disk a build starts only for a reviewer who waits for it.
        if (($build === null || $build->status === DeploymentStatus::Pending) && $this->isPoolFull() && ($build === null || ! $this->copiesWaitingFor($build)->exists())) {
            return false;
        }

        $build ??= $this->request($repository, $number, $commit, $recipe);

        return $build->status === DeploymentStatus::Starting
            || ($build->status === DeploymentStatus::Pending && $build->created_at?->gt(now()->subMinutes(self::LINE_MINUTES)) === true);
    }

    /**
     * The nightly build that a new build starts from: the newest one whose commits are all in the branch. With a newer one,
     * the database would be ahead of the code. Null for the template of the repository.
     */
    public function startingPointOf(ReviewBuild $build): ?ReviewBuild
    {
        $nightly = $this->of($build->repository)->whereNull('pr_number')->whereKeyNot($build->id)->where('template_version', $build->template_version);

        // Each night adds to the disk of the one before, so a night that failed is followed by a clean one.
        if ($build->pr_number === null && $nightly->clone()->latest('id')->value('status') === DeploymentStatus::Failed) {
            return null;
        }

        return $nightly->where('status', DeploymentStatus::Hibernated->value)->latest('id')->limit(self::NIGHTLY_KEPT)->get()
            ->first(fn (ReviewBuild $candidate): bool => $this->isIn($candidate, $build->repository, (string) $build->current_commit_sha));
    }

    /**
     * What the code of the base branch starts from, so that it has the data of the build that it is compared with: a build
     * that has the same start, or that nightly build itself. Null for the template of the repository.
     *
     * @param  array<string, mixed>  $recipe
     */
    public function comparableTo(?ReviewBuild $compared, Repository $repository, int $number, string $commit, array $recipe): ?ReviewBuild
    {
        $nightlyId = $compared->review_state['started_from'] ?? null;
        $ready = $this->findReady($repository, $number, $commit, $recipe);

        if ($ready !== null && ($ready->id === $nightlyId || ($ready->review_state['started_from'] ?? null) === $nightlyId)) {
            return $ready;
        }

        $nightly = $nightlyId === null ? null : $this->of($repository)->whereKey($nightlyId)->where('status', DeploymentStatus::Hibernated->value)->first();

        return $nightly !== null && $this->isIn($nightly, $repository, $commit) ? $nightly : null;
    }

    /** Whether the branch of a commit has all commits of a nightly build. */
    private function isIn(ReviewBuild $nightly, Repository $repository, string $commit): bool
    {
        return $nightly->current_commit_sha === $commit || rescue(fn (): bool => $this->github->commitsBehind(
            (int) config('yak.channels.github.installation_id'),
            Repository::githubNameFor($repository->slug),
            (string) $nightly->current_commit_sha,
            $commit,
        ) === 0, false);
    }

    /** False when other builds hold the places or the server has no room. The sweep asks again. */
    public function takePlace(ReviewBuild $build): bool
    {
        return Cache::lock('review-builds:places', 60)->block(30, function () use ($build): bool {
            // A newer commit can have replaced it since the job read it.
            if ($build->fresh()?->status !== DeploymentStatus::Pending) {
                return false;
            }

            $isWanted = $this->copiesWaitingFor($build)->exists();
            $running = ReviewBuild::query()->withoutGlobalScopes()->where('review_side', ReviewBuild::SIDE)->where('status', DeploymentStatus::Starting->value)->count();

            if ($running >= ($isWanted ? self::AT_ONCE : self::AT_ONCE_AHEAD) || $this->capacity->ramBelowFloor() || (! $isWanted && $this->isPoolFull())) {
                return false;
            }

            app(ReviewCopies::class)->move($build, DeploymentStatus::Starting);

            return true;
        });
    }

    /** The build is ready or failed: the copies that wait go on, earlier builds go, and the next one in the line starts. */
    public function finished(ReviewBuild $build): void
    {
        $this->copiesWaitingFor($build)->get()->each(fn (ReviewCopy $copy) => RunReviewCopyJob::dispatch($copy->id, $copy->review_state['waits_for'] ?? 'start'));

        // A case search or a copy can ask again for an earlier commit, and that build is newer than the one of the newest commit.
        if ($build->pr_number === null || ($build->review_state['is_newest'] ?? false) === true) {
            $this->giveUpEarlier($build);
            $this->giveUpPendingBefore($build);
        }

        $this->startPending();
    }

    /** Runs every minute. */
    public function sweep(): void
    {
        foreach (ReviewBuild::query()->withoutGlobalScopes()->where('review_side', ReviewBuild::SIDE)->with(['repository' => fn ($query) => $query->withoutGlobalScopes()])->get() as $build) {
            $changedAt = $build->updated_at ?? now();
            $isIdle = in_array($build->status, [DeploymentStatus::Hibernated, DeploymentStatus::Failed], true);

            if ($build->status === DeploymentStatus::Destroyed || ($build->status === DeploymentStatus::Destroying && $changedAt->lt(now()->subMinutes(self::REMOVE_AFTER_MINUTES)))) {
                RunReviewBuildJob::dispatch($build->id, 'remove');
            } elseif ($build->status === DeploymentStatus::Starting && $changedAt->lt(now()->subSeconds(ReviewStartLimit::LOST_SECONDS))) {
                // Its worker was killed, so nothing stopped the sandbox. It goes before a copy can be cloned from it, and the
                // row stays for its output.
                rescue(fn () => app(DeploymentContainerManager::class)->destroy($build));
                app(ReviewCopies::class)->fail($build, 'The build was interrupted.');
                $this->finished($build);
            } elseif ($isIdle && (
                $build->template_version < (int) $build->repository->current_template_version
                || $changedAt->lt(now()->subDays(self::OLD_DAYS))
            )) {
                $this->giveUp($build);
            }
        }

        $this->makeRoom();
        $this->startPending();
    }

    /**
     * On a full disk the oldest build goes, and the next one only when the disk is still full without it. Above the
     * watermark the sandboxes of threads go too, so every build goes at once.
     */
    private function makeRoom(): void
    {
        $builds = ReviewBuild::query()->withoutGlobalScopes()->where('review_side', ReviewBuild::SIDE);
        $isUrgent = $this->isPoolFull(percentBelowWatermark: 0);

        if (! $isUrgent && (! $this->isPoolFull() || $builds->clone()->where('status', DeploymentStatus::Destroying->value)->exists())) {
            return;
        }

        // A copy that waited for a newer one clones it now.
        $builds->whereIn('status', [DeploymentStatus::Hibernated->value, DeploymentStatus::Failed->value])->where('updated_at', '<', now()->subHour())
            ->oldest('updated_at')->oldest('id')->limit($isUrgent ? null : 1)->get()->each($this->giveUp(...));
    }

    public function removeForPullRequest(Repository $repository, int $number): void
    {
        $this->of($repository)->where('pr_number', $number)->pluck('id')->each(fn (int $id) => RunReviewBuildJob::dispatch($id, 'remove'));
    }

    public function removeForRepository(Repository $repository): void
    {
        $this->of($repository)->pluck('id')->each(fn (int $id) => RunReviewBuildJob::dispatch($id, 'remove'));
    }

    /** Whether a copy that waits for this build still has something to wait for. */
    public function isUnderWay(int $buildId): bool
    {
        return ReviewBuild::query()->withoutGlobalScopes()->whereKey($buildId)->whereIn('status', [DeploymentStatus::Pending->value, DeploymentStatus::Starting->value])->exists();
    }

    private function startPending(): void
    {
        ReviewBuild::query()->withoutGlobalScopes()->where('review_side', ReviewBuild::SIDE)->where('status', DeploymentStatus::Pending->value)
            ->pluck('id')->each(fn (int $id) => RunReviewBuildJob::dispatch($id, 'build'));
    }

    /**
     * The builds of earlier commits that still wait in the line, and that no reviewer waits for. On a full disk no build
     * of a newer commit ends, so a request for one calls this too.
     */
    public function giveUpPendingBefore(ReviewBuild $build): void
    {
        // The lock of the places, so none of them starts meanwhile.
        Cache::lock('review-builds:places', 60)->block(30, fn () => $this->earlierThan($build)->where('status', DeploymentStatus::Pending->value)->get()
            ->reject(fn (ReviewBuild $earlier): bool => $this->copiesWaitingFor($earlier)->exists())
            ->each($this->giveUp(...)));
    }

    private function giveUpEarlier(ReviewBuild $build): void
    {
        $earlier = $this->earlierThan($build);
        $earlier->clone()->where('status', DeploymentStatus::Failed->value)->get()
            ->reject(fn (ReviewBuild $failed): bool => $this->copiesWaitingFor($failed)->exists())
            ->each($this->giveUp(...));

        if ($build->status !== DeploymentStatus::Hibernated) {
            return;
        }

        $ready = $earlier->clone()->where('status', DeploymentStatus::Hibernated->value)->latest('id')->get();

        if ($build->pr_number === null) {
            $ready->skip(self::NIGHTLY_KEPT - 1)->each($this->giveUp(...));

            return;
        }

        // A person who still looks at an earlier commit can ask for clean data.
        $inUse = ReviewCopy::query()->withoutGlobalScopes()->whereNotNull('review_user_id')->where('repository_id', $build->repository_id)->where('pr_number', $build->pr_number)->pluck('current_commit_sha');
        $ready->whereNotIn('current_commit_sha', $inUse->filter()->all())
            // A copy that waited knows its commit only once it starts.
            ->reject(fn (ReviewBuild $earlier): bool => $this->copiesWaitingFor($earlier)->exists())
            ->each($this->giveUp(...));
    }

    /**
     * The builds that this one replaces.
     *
     * @return Builder<ReviewBuild>
     */
    private function earlierThan(ReviewBuild $build): Builder
    {
        $side = Str::beforeLast($build->branch_name, ':');

        return $this->of($build->repository)->where('id', '<', $build->id)->where('branch_name', 'like', "{$side}:%");
    }

    /** No new clone starts from it, and the sweep removes it a little later. */
    private function giveUp(ReviewBuild $build): void
    {
        app(ReviewCopies::class)->move($build, DeploymentStatus::Destroying);
    }

    private function isInUse(Repository $repository): bool
    {
        return YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::ReviewCases)->where('repo', $repository->slug)->where('created_at', '>', now()->subDays(self::IN_USE_DAYS))->exists();
    }

    private function isPoolFull(int $percentBelowWatermark = self::PERCENT_BELOW_WATERMARK): bool
    {
        $usage = $this->pool->cached();

        return $usage !== null && $usage['usedBytes'] * 100 > $usage['totalBytes'] * ((int) config('yak.threads.pool_watermark_percent') - $percentBelowWatermark);
    }

    /**
     * @return Builder<ReviewCopy>
     */
    private function copiesWaitingFor(ReviewBuild $build): Builder
    {
        return ReviewCopy::query()->withoutGlobalScopes()->whereNotNull('review_user_id')->where('status', DeploymentStatus::Pending->value)
            // The build can be ready while the copy still waits for a place.
            ->whereIn('review_state->code', ['building', 'waiting'])->where('review_state->build', $build->id);
    }

    /**
     * @return Builder<ReviewBuild>
     */
    private function of(Repository $repository): Builder
    {
        return ReviewBuild::query()->withoutGlobalScopes()->where('review_side', ReviewBuild::SIDE)->where('repository_id', $repository->id);
    }

    /** The builds that replace each other have the same start of their name. Git allows no colon in a branch. */
    private static function line(?int $number, string $side): string
    {
        return $number === null ? 'review-build:nightly:' : "review-build:{$number}:{$side}:";
    }

    /**
     * @param  array<string, mixed>  $recipe
     * @return list<string>
     */
    private static function commandsOf(array $recipe): array
    {
        return [(string) ($recipe['cold_start'] ?? ''), (string) ($recipe['checkout_refresh'] ?? '')];
    }
}
