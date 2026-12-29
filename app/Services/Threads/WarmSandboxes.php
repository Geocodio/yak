<?php

namespace App\Services\Threads;

use App\Channels\GitHub\AppService;
use App\DataTransferObjects\SandboxReference;
use App\Enums\RepositorySetupStatus;
use App\Enums\SandboxWarmupState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadStatus;
use App\Jobs\Threads\DeleteWarmSandboxJob;
use App\Jobs\Threads\ExpireWarmSandboxJob;
use App\Jobs\Threads\WarmSandboxJob;
use App\Models\Repository;
use App\Models\SandboxWarmup;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sandboxes started while a person types a new thread, so the thread they send finds one running. One per person at a
 * time, held by a lease the browser renews while the text is there. The sandbox holds nothing of a thread until one
 * adopts it: no GitHub token, no MCP config, no Claude credentials. Every end of a lease deletes the container.
 */
class WarmSandboxes
{
    /** Seconds a holder's lease lasts after its composer last asked. The composer renews every 20 seconds while the tab is visible. */
    public const LEASE_SECONDS = 60;

    /** A claimed sandbox that its thread has not adopted in this time is given up. */
    private const CLAIM_MINUTES = 10;

    /** How long a thread start waits for a claimed sandbox that is still starting, before it makes its own. */
    private const ADOPT_WAIT_SECONDS = 45;

    public function __construct(private IncusSandboxManager $taskSandboxes, private SandboxCapacity $capacity, private SandboxManager $sandboxes) {}

    public function isEnabled(): bool
    {
        return (bool) config('yak.sandbox.warm_while_typing') && $this->incus() !== null;
    }

    /**
     * Starts the person's warm sandbox for the repository, or renews this holder's share of the lease of the one they
     * have. A holder is one open composer; several tabs of a person hold the same sandbox. A sandbox for another
     * repository goes. Null when none may start: the feature is off, the repository cannot take a thread now, or the host
     * has no room to spare for a sandbox that nobody uses yet.
     */
    public function request(User $user, Repository $repository, string $holder): ?SandboxWarmup
    {
        if (! $this->isEnabled() || ! $this->canWarm($repository)) {
            return null;
        }

        return $this->forPerson($user, function () use ($user, $repository, $holder): ?SandboxWarmup {
            $kept = null;

            foreach (SandboxWarmup::query()->where('user_id', $user->id)->whereNull('thread_id')->get() as $held) {
                if ($kept === null && $held->repository_id === $repository->id && $held->lease_expires_at->isFuture()) {
                    $kept = $held;

                    continue;
                }

                $this->discard($held);
            }

            // A failed warm-up keeps its lease too, so a person who keeps typing does not start one every 20 seconds.
            if ($kept !== null) {
                return $this->hold($kept, [...$this->liveHolders($kept), $holder => now()->addSeconds(self::LEASE_SECONDS)->getTimestamp()]);
            }

            if (! $this->hasRoom()) {
                return null;
            }

            $warmup = SandboxWarmup::query()->create([
                'user_id' => $user->id,
                'repository_id' => $repository->id,
                'container' => IncusThreadSandboxManager::WARM_PREFIX . Str::lower(Str::random(12)),
                'state' => SandboxWarmupState::Starting,
                'is_limited' => $repository->isPublicOnGitHub(),
                'holders' => [],
                'lease_expires_at' => now(),
            ]);

            WarmSandboxJob::dispatch($warmup->id);

            return $this->hold($warmup, [$holder => now()->addSeconds(self::LEASE_SECONDS)->getTimestamp()]);
        });
    }

    /**
     * The holder's composer lost its text or its page: it lets go. The sandbox goes when no other holder keeps it, at
     * once; a claimed sandbox is the thread's and stays.
     */
    public function release(User $user, string $holder): void
    {
        $this->forPerson($user, function () use ($user, $holder): void {
            foreach (SandboxWarmup::query()->where('user_id', $user->id)->whereNull('thread_id')->get() as $warmup) {
                $holders = $this->liveHolders($warmup);
                unset($holders[$holder]);

                if ($holders === []) {
                    $this->discard($warmup);
                } else {
                    $this->hold($warmup, $holders);
                }
            }
        });
    }

    /**
     * Runs when a lease may have ended: deletes the sandbox when no holder renewed it and no thread claimed it. A renewal
     * after this job was queued moved the lease on, and the job does nothing.
     */
    public function expire(int $warmupId): void
    {
        $warmup = SandboxWarmup::query()->find($warmupId);

        if ($warmup !== null && $warmup->thread_id === null && ! $warmup->lease_expires_at->isFuture()) {
            $this->discard($warmup);
        }
    }

    /**
     * The thread the person just started takes their warm sandbox for its repository, even one still starting. Called
     * after the thread is committed and before its first job is queued. Never fails the start.
     */
    public function claimFor(Thread $thread, User $starter): void
    {
        try {
            $repositoryId = Repository::query()->where('slug', $thread->repo)->value('id');

            if ($repositoryId === null) {
                return;
            }

            // One statement, so a release or a second thread at the same moment cannot take it too.
            SandboxWarmup::query()
                ->where('user_id', $starter->id)
                ->where('repository_id', $repositoryId)
                ->whereNull('thread_id')
                ->whereIn('state', [SandboxWarmupState::Starting, SandboxWarmupState::Ready])
                ->where('lease_expires_at', '>', now())
                ->orderByDesc('id')
                ->limit(1)
                ->update(['thread_id' => $thread->id]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The first sandbox of a thread: the container its starter warmed, when the thread claimed one and it is still what a
     * new copy would be. Waits for one that is still starting. False when the caller must create the sandbox itself; a
     * claimed sandbox that is not used is deleted.
     */
    public function adopt(Thread $thread): bool
    {
        $warmup = SandboxWarmup::query()->where('thread_id', $thread->id)->where('state', '!=', SandboxWarmupState::Adopted)->first();
        $incus = $this->incus();

        if ($warmup === null) {
            return false;
        }

        $warmup = $this->waitWhileStarting($warmup);

        if ($warmup === null || $incus === null || ! $this->isStillCurrent($warmup, $thread)) {
            if ($warmup !== null) {
                $this->discard($warmup);
            }

            return false;
        }

        // One statement: the sweep never deletes a sandbox that is adopted.
        if (SandboxWarmup::query()->whereKey($warmup->id)->where('state', SandboxWarmupState::Ready)->update(['state' => SandboxWarmupState::Adopted]) === 0) {
            return false;
        }

        try {
            $incus->adoptWarm($thread, $warmup->container);
        } catch (Throwable $exception) {
            Log::warning('Adopting a warm sandbox failed, the thread makes its own', ['thread' => $thread->id, 'container' => $warmup->container, 'error' => $exception->getMessage()]);
            $thread->forceFill(['sandbox_container' => null, 'sandbox_ip' => null])->save();
            $warmup->delete();
            DeleteWarmSandboxJob::dispatch($warmup->container);

            return false;
        }

        Log::info('Thread adopted a warm sandbox', ['thread' => $thread->id, 'container' => $warmup->container]);

        return true;
    }

    /** Marks the turn that started in an adopted sandbox, so start timings with and without one can be compared. */
    public function recordAdoption(Thread $thread, TaskRun $run): void
    {
        if (SandboxWarmup::query()->where('thread_id', $thread->id)->where('state', SandboxWarmupState::Adopted)->delete() > 0) {
            $run->forceFill(['warm_sandbox_adopted' => true])->save();
        }
    }

    /**
     * Copies and starts the container of a warm-up, then fetches the default branch. Runs in WarmSandboxJob. A warm-up
     * that was given up meanwhile deletes the container it made.
     */
    public function prepare(int $warmupId): void
    {
        $warmup = SandboxWarmup::query()->find($warmupId);
        $incus = $this->incus();

        if ($warmup === null || $incus === null || $warmup->state !== SandboxWarmupState::Starting) {
            return;
        }

        $repository = $warmup->repository()->firstOrFail();

        try {
            $source = $this->taskSandboxes->resolveSource($repository);
            $warmup->update(['template_source' => $source]);
            $incus->warm($source, $warmup->container, $warmup->is_limited);

            if (SandboxWarmup::query()->whereKey($warmup->id)->exists()) {
                $this->fetchDefaultBranch($incus, $warmup, $repository);
            }

            $isReady = SandboxWarmup::query()->whereKey($warmup->id)->where('state', SandboxWarmupState::Starting)->update(['state' => SandboxWarmupState::Ready]) === 1;
        } catch (Throwable $exception) {
            Log::warning('Warming a sandbox failed', ['warmup' => $warmup->id, 'container' => $warmup->container, 'error' => $exception->getMessage()]);
            SandboxWarmup::query()->whereKey($warmup->id)->where('state', SandboxWarmupState::Starting)->update(['state' => SandboxWarmupState::Failed]);
            $isReady = false;
        }

        if (! $isReady) {
            $this->deleteQuietly($incus, $warmup->container);
        }
    }

    /**
     * Deletes what nobody holds: unclaimed sandboxes whose lease ended, claimed ones that no thread adopted, and warm
     * containers on the host that no row and no thread knows, as after a crash or a deploy. Returns how many went.
     */
    public function sweep(): int
    {
        $expired = SandboxWarmup::query()->whereNull('thread_id')->where('lease_expires_at', '<=', now())->get();
        $abandoned = SandboxWarmup::query()->whereNotNull('thread_id')->where('state', '!=', SandboxWarmupState::Adopted)->where('updated_at', '<=', now()->subMinutes(self::CLAIM_MINUTES))->get();
        $gone = $expired->concat($abandoned)->each($this->discard(...))->count();

        // An adopted row whose turn never got written only kept the measurement.
        SandboxWarmup::query()->where('state', SandboxWarmupState::Adopted)->where('updated_at', '<=', now()->subDay())->delete();

        $incus = $this->incus();

        if ($incus === null) {
            return $gone;
        }

        // The list comes first: a container made after it is not in it, and one in it had its row before it was made.
        $containers = $incus->warmContainers();
        $known = SandboxWarmup::query()->whereIn('container', $containers)->pluck('container')
            ->concat(Thread::query()->withoutGlobalScopes()->whereIn('sandbox_container', $containers)->pluck('sandbox_container'))
            ->all();

        foreach (array_diff($containers, $known) as $orphan) {
            Log::info('Deleting a warm sandbox that nothing holds', ['container' => $orphan]);
            $this->deleteQuietly($incus, $orphan);
            $gone++;
        }

        return $gone;
    }

    /**
     * Deletes the oldest unclaimed warm sandbox at once, for a real thread that needs the memory. False when there is none.
     */
    public function evictOne(): bool
    {
        $incus = $this->incus();

        foreach (SandboxWarmup::query()->whereNull('thread_id')->orderBy('id')->get() as $warmup) {
            if (SandboxWarmup::query()->whereKey($warmup->id)->whereNull('thread_id')->delete() === 1) {
                if ($incus !== null) {
                    $this->deleteQuietly($incus, $warmup->container);
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Stores the holders, sets the lease to the latest of theirs, and queues the job that ends the lease if nobody renews.
     *
     * @param  non-empty-array<string, int>  $holders  when each holder's share ends, as a Unix time
     */
    private function hold(SandboxWarmup $warmup, array $holders): SandboxWarmup
    {
        $leaseEnd = max($holders);
        // Only an unclaimed row: a thread may have claimed it since it was read.
        SandboxWarmup::query()->whereKey($warmup->id)->whereNull('thread_id')->update(['holders' => json_encode($holders), 'lease_expires_at' => Carbon::createFromTimestamp($leaseEnd)]);
        ExpireWarmSandboxJob::dispatch($warmup->id)->delay(Carbon::createFromTimestamp($leaseEnd + 1));

        return $warmup->refresh();
    }

    /**
     * @return array<string, int>
     */
    private function liveHolders(SandboxWarmup $warmup): array
    {
        return array_filter($warmup->holders ?? [], fn (int $endsAt): bool => $endsAt > now()->getTimestamp());
    }

    /**
     * Several tabs of one person ask and release at the same time; their changes to the one sandbox go one after another.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $change
     * @return TResult
     */
    private function forPerson(User $user, callable $change): mixed
    {
        return Cache::lock("sandbox-warmup:user:{$user->id}", 10)->block(5, $change);
    }

    /** Deletes the row and queues the container's deletion. A row that was claimed or adopted since it was read stays. */
    private function discard(SandboxWarmup $warmup): void
    {
        $deleted = SandboxWarmup::query()
            ->whereKey($warmup->id)
            ->where('thread_id', $warmup->thread_id)
            ->where('state', '!=', SandboxWarmupState::Adopted)
            ->delete();

        if ($deleted === 1) {
            DeleteWarmSandboxJob::dispatch($warmup->container);
        }
    }

    private function canWarm(Repository $repository): bool
    {
        return $repository->is_active
            && ! $repository->is_workspace
            && $repository->setup_status === RepositorySetupStatus::Ready->value
            && ! empty($repository->sandbox_snapshot)
            && $this->taskSandboxes->isTemplateUpToDate($repository)
            // A data copy is attached before a sandbox starts, so a repository with data starts its own.
            && ! $repository->hasDatasetVersion();
    }

    /**
     * A warm sandbox is on the main server and never takes the place of a thread there: nobody waits for one, one place
     * stays free besides the warm ones, and memory is above the floor.
     */
    private function hasRoom(): bool
    {
        $isAnyoneWaiting = Thread::query()->withoutGlobalScopes()
            ->where('status', ThreadStatus::Open->value)
            ->where('blocked_reason', ThreadBlockReason::WaitingForSandbox->value)
            ->exists();

        return ! $isAnyoneWaiting
            && $this->capacity->awakeCount(SandboxReference::LOCAL) + SandboxWarmup::query()->whereNull('thread_id')->count() + 1 < $this->capacity->awakeCap(SandboxReference::LOCAL)
            && ! $this->capacity->ramBelowFloor();
    }

    private function waitWhileStarting(SandboxWarmup $warmup): ?SandboxWarmup
    {
        $deadline = now()->addSeconds(self::ADOPT_WAIT_SECONDS);

        while ($warmup?->state === SandboxWarmupState::Starting && now()->lt($deadline)) {
            Sleep::for(200)->milliseconds();
            $warmup = $warmup->fresh();
        }

        return $warmup;
    }

    /** The copy is of the template a new sandbox would get now, under the same public repo limits. */
    private function isStillCurrent(SandboxWarmup $warmup, Thread $thread): bool
    {
        $repository = $warmup->repository()->first();

        return $warmup->state === SandboxWarmupState::Ready
            && $repository !== null
            && $repository->slug === $thread->repo
            && $this->canWarm($repository)
            && $warmup->template_source === $this->taskSandboxes->resolveSource($repository)
            && $warmup->is_limited === $thread->hasPublicRepoLimits();
    }

    /**
     * Best effort: the thread fetches again when it prepares its branch, so a failure here only costs that fetch its
     * head start. A private repository gets a token that only reads this repository, revoked right after.
     */
    private function fetchDefaultBranch(IncusThreadSandboxManager $incus, SandboxWarmup $warmup, Repository $repository): void
    {
        $token = '';
        $installationId = Repository::installationIdFor($repository->slug);
        $github = app(AppService::class);

        try {
            if (! $warmup->is_limited && $installationId !== 0) {
                $name = Str::afterLast(Repository::githubNameFor($repository->slug), '/');
                $token = $github->getScopedInstallationToken($installationId, [$name], ['contents' => 'read', 'metadata' => 'read']);
            }

            $fetch = $incus->fetchInWarm($warmup->container, (string) $repository->default_branch, $token);

            if ($fetch->failed()) {
                Log::info('A warm sandbox could not fetch its default branch', ['warmup' => $warmup->id, 'error' => $fetch->errorOutput()]);
            }
        } catch (Throwable $exception) {
            Log::info('A warm sandbox could not fetch its default branch', ['warmup' => $warmup->id, 'error' => $exception->getMessage()]);
        } finally {
            if ($token !== '') {
                rescue(fn () => $github->revokeInstallationToken($token), report: false);
            }
        }
    }

    private function deleteQuietly(IncusThreadSandboxManager $incus, string $container): void
    {
        try {
            $incus->deleteContainer($container);
        } catch (Throwable $exception) {
            // The sweep finds the container again: no row and no thread holds it.
            Log::warning('Deleting a warm sandbox failed', ['container' => $container, 'error' => $exception->getMessage()]);
        }
    }

    /** Null where sandboxes are not real Incus containers (tests, e2e): nothing is warmed there. */
    private function incus(): ?IncusThreadSandboxManager
    {
        return $this->sandboxes instanceof IncusThreadSandboxManager ? $this->sandboxes : null;
    }
}
