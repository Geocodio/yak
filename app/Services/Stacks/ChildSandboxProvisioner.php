<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\SandboxReference;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxServerUnreachable;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Datasets\DatasetClones;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\RepositorySetupProgress;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\SandboxCapacity;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\WipPreserver;
use App\Support\SecretFilePatterns;
use App\Support\SecretRedactor;
use Closure;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Gives an implement, mockup or general child its own sandbox: a copy of the
 * parent's sandbox, or a fresh clone plus the parent's uncommitted changes
 * when the copy fails; a child in another repo is restored from that repo's
 * own template instead. A copy is made on the server of the parent; a sandbox from
 * the template is placed like the one of a new thread. A child that has to wait, for
 * its repository template, for its parent or for a place, is marked
 * `queued_for_slot_at` and left for the caller to retry.
 */
class ChildSandboxProvisioner
{
    /** As long as one whole start of a sub-thread may take. */
    private const int LOCK_SECONDS = 900;

    private const string OLD_SANDBOX_STAYS = 'Waits until its old sandbox can be deleted';

    public function __construct(
        private readonly SandboxManager $sandboxes,
        private readonly ThreadSandbox $lifecycle,
        private readonly RepositoryTemplateDrift $templateDrift,
        private readonly DatasetClones $datasetClones,
        private readonly SandboxPlacement $placement,
        private readonly SandboxCapacity $capacity,
    ) {}

    /**
     * Whether the parent has a sandbox to copy, after waking it when it has none. A child in another repository needs
     * nothing of its parent, and a stopped sandbox copies as well as a running one. While the server of the parent takes
     * nothing new, a child with its own pull request starts from the template elsewhere, and any other child waits.
     */
    public function canCopyParent(Thread $child): bool
    {
        $parent = Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id);

        if ($child->repo !== $parent->repo) {
            return true;
        }

        if (! $this->placement->canBeCopied($parent)) {
            return $child->opens_pull_request;
        }

        return in_array($parent->sandbox_state, [ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped], true)
            || $this->lifecycle->ensureAwake($parent)->ready;
    }

    public function provision(Thread $child): void
    {
        if ($child->kind === ThreadKind::Research) {
            throw new LogicException('A research child runs in its parent sandbox; use ResearchChildRunner.');
        }

        if (! $this->removeLeftover($child)) {
            return;
        }

        $parent = Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id);

        if ($child->repo !== $parent->repo) {
            $this->provisionFromOwnTemplate($child);

            return;
        }

        // The copy holds what the parent had while its repo was private.
        if ($parent->repositoryBecamePublic()) {
            throw ThreadActionRefused::repositoryBecamePublic($parent->repo);
        }

        // An unknown visibility is no failure: the child waits and the sweep of queued sub-threads asks again.
        if ($parent->lostPrivateAccess()) {
            $this->wait($child);

            return;
        }

        $server = $child->isBoundToServer() ? $child->sandboxServer() : $this->capacity->placeServer($child);

        // The parent cannot be copied there, or it moved after the child took its place. The copy needs a place on its server.
        if ($server !== null && $server !== $parent->sandboxServer()) {
            $child->opens_pull_request ? $this->provisionFromOwnTemplate($child) : $this->wait($child);

            return;
        }

        if (! $this->underSandboxLock($child, fn () => $this->recordContainer($child, $parent))) {
            return;
        }

        try {
            $this->sandboxes->copyFrom($parent, $child);
            // The copy carries whatever the parent's agent wrote. The child takes the parent's baseline only when GitHub gave
            // it; otherwise its first turn fetches its own. A change the parent's runner saw stays with the copy.
            $child->forceFill([
                ...($parent->settings_baseline_commit !== null ? ['settings_baseline' => $parent->settings_baseline, 'settings_baseline_content' => $parent->settings_baseline_content, 'settings_baseline_commit' => $parent->settings_baseline_commit] : []),
                'settings_changed_at' => $parent->settings_changed_at,
            ])->save();
            $this->giveChildOwnData($parent, $child);
        } catch (Throwable) {
            if (! $this->removeLeftover($child)) {
                return;
            }

            if ($this->mustWaitForTemplate($child)) {
                return;
            }

            // Independent work takes nothing from the parent, so it needs only the repository's own template.
            if ($child->opens_pull_request) {
                $this->provisionFromOwnTemplate($child);

                return;
            }

            // The parent's uncommitted changes are read inside its sandbox, so it has to run.
            if (! $this->placement->canBeCopied($parent->refresh()) || ! $this->lifecycle->ensureAwake($parent)->ready) {
                $this->wait($child);

                return;
            }

            $this->cloneWithParentChanges($parent->refresh(), $child);

            return;
        }

        // The copy is new: when it cannot start, it is destroyed so no copy holding private access stays behind.
        try {
            $this->sandboxes->start($child);
        } catch (Throwable $exception) {
            $this->destroyOwnCopy($child);

            throw $exception;
        }

        $this->datasetClones->settleStarted($child, $this->containerOf($child));
        $this->recordRunning($child);
        // The copied disk holds the token of the parent, which may push where the child may not.
        app(ThreadGitHubCredentials::class)->ensureFresh($child);
        $this->checkoutBranch($child);

        // New files of the parent are no part of independent work. Ignored files such as dependencies stay.
        if ($child->opens_pull_request && filled($child->branch)) {
            $this->mustRun($child, ['git', 'clean', '-fd']);
        }

        $child->forceFill([
            'queued_for_slot_at' => null,
            ...($child->blocked_reason === ThreadBlockReason::RestoreFailed ? ['blocked_reason' => null, 'blocked_at' => null] : []),
        ])->save();
    }

    /**
     * Prepares the row for a place. Removes a leftover on a server that the next start does not use, because it would keep
     * the child there. Any other leftover stays until the child has a place, since the start may have to wait for one.
     * False when the child waits, also for a leftover that cannot go: a place for the child could stop the sandbox of
     * somebody else for nothing.
     */
    public function makeWay(Thread $child): bool
    {
        // A wake that began before this start writes its own server and place to the row. A later one waits for this start.
        if (! $this->underSandboxLock($child, fn () => $child->refresh())) {
            return false;
        }

        // Only the server of the parent will do, so a failed start there is tried there again.
        if (! $child->opens_pull_request && Thread::query()->withoutGlobalScopes()->whereKey($child->parent_thread_id)->where('repo', $child->repo)->exists()) {
            $this->placement->stopAvoiding($child);
        }

        if ($this->hasLeftover($child) && ($reason = $this->whyLeftoverStays($child)) !== null) {
            $this->wait($child, $reason);

            return false;
        }

        return ! $child->isBoundToServer()
            || in_array($child->sandboxServer(), $this->placement->serversForNew($child), true)
            || $this->removeLeftover($child);
    }

    /**
     * An earlier start or a wake, such as that of a terminal, leaves a container behind, and Incus copies nothing onto a
     * name that exists. The name is recorded before the copy, so a copy that was cut off is found too. Only a child that
     * never had a turn is provisioned, so a failed start holds no work. A person can have worked in a sandbox that a wake
     * built, so it goes only after its work is saved.
     *
     * False when the child has to wait for the leftover, which then stays on the row.
     */
    private function removeLeftover(Thread $child): bool
    {
        if (! $this->hasLeftover($child)) {
            return true;
        }

        $reason = $this->whyLeftoverStays($child);

        if ($reason !== null) {
            $this->wait($child, $reason);

            return false;
        }

        return $this->isBuiltByWake($child) ? $this->removeUsedSandbox($child) : $this->removeFailedStart($child);
    }

    private function hasLeftover(Thread $child): bool
    {
        return $child->sandbox_container !== null && $child->taken_over_at === null && ! $child->runs()->exists() && ! $this->isSharedContainer($child);
    }

    /** A wake restores with steps. The starter deletes the steps of its own builds, and one that failed is unfinished. */
    private function isBuiltByWake(Thread $child): bool
    {
        return $child->restoreSteps()->exists() && ! $child->hasUnfinishedRestore();
    }

    /** What a person reads while the sub-thread waits. Null while nothing is known to keep its old sandbox. */
    private function whyLeftoverStays(Thread $child): ?string
    {
        $failure = WipPreserver::lastFailure($child);

        return match (true) {
            $this->lifecycle->hasOpenSession($child) => 'Waits until the terminal or editor in its sandbox is closed',
            $this->lifecycle->isHeld($child) => 'Waits while Yak finishes work in its sandbox',
            ThreadPublishGuard::hasHeldWork($child) => 'Waits until the work in its sandbox is published',
            $failure === WipPreserver::WITHOUT_BRANCH => 'Waits because its sandbox has changed files that are not on a branch',
            $failure === WipPreserver::NOT_FOR_PUBLIC => 'Waits because its sandbox has work for another repository that is public',
            $failure !== null => 'Waits because Yak could not save the work in its sandbox. Yak tries again every hour',
            default => null,
        };
    }

    private function removeUsedSandbox(Thread $child): bool
    {
        $server = $child->sandboxServer();

        try {
            $this->lifecycle->destroy($child, isStrict: true);
        } catch (Throwable $failure) {
            report($failure);
        }

        if ($child->refresh()->isBoundToServer()) {
            $this->wait($child, $this->whyLeftoverStays($child) ?? self::OLD_SANDBOX_STAYS);

            return false;
        }

        $this->forgetSandbox($child, $server);

        return true;
    }

    /**
     * When a server that answers could not delete its copy, the child waits. The copy can hold the parent's private files,
     * and only the child's row says where it is. A job deletes the copy on a server that does not answer.
     */
    private function removeFailedStart(Thread $child): bool
    {
        $isRemoved = false;

        $hadLock = $this->underSandboxLock($child, function () use ($child, &$isRemoved): void {
            $reference = SandboxReference::of($child);
            $failure = $this->destroyOwnCopy($child);

            if ($failure !== null && ! $reference->isLocal()) {
                if (! $failure instanceof SandboxServerUnreachable && ! $failure instanceof ProcessTimedOutException) {
                    $this->wait($child, self::OLD_SANDBOX_STAYS);

                    return;
                }

                DeleteUnnamedSandboxJob::dispatch($reference->server, $reference->container);
            }

            $this->forgetSandbox($child, $reference->server);
            $isRemoved = true;
        });

        return $hadLock && $isRemoved;
    }

    /** A place that the child holds stays on the server. Only a row without a sandbox shows that place. */
    private function forgetSandbox(Thread $child, string $server): void
    {
        $child->restoreSteps()->delete();
        $child->forceFill(['sandbox_container' => null, 'sandbox_host' => $server, 'sandbox_state' => ThreadSandboxState::None, 'sandbox_state_changed_at' => now(), 'settings_changed_at' => null])->save();
        $child->forceFill(['sandbox_host' => $this->capacity->placeServer($child)])->save();
    }

    /** False when a wake or a removal holds the lock: the child waits and the next try asks again. */
    private function underSandboxLock(Thread $child, Closure $step): bool
    {
        $lock = Cache::lock(SandboxCapacity::sandboxLockName($child), self::LOCK_SECONDS);

        if (! $lock->get()) {
            $this->wait($child->refresh(), 'Waits while its sandbox is started or deleted');

            return false;
        }

        try {
            $step();

            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * `incus copy` keeps the parent's `data` disk on the child's container. It leaves before the first start and the child gets
     * a clone of the parent's version. When the disk cannot leave, the copy is destroyed and the failure takes the same road as a
     * failed copy.
     */
    private function giveChildOwnData(Thread $parent, Thread $child): void
    {
        try {
            $this->datasetClones->giveOwnCopy($parent, $child, $this->containerOf($child));
        } catch (Throwable $failure) {
            $this->destroyOwnCopy($child);

            throw $failure;
        }
    }

    private function containerOf(Thread $child): string
    {
        return $child->refresh()->sandbox_container ?? "yak-thread-{$child->id}";
    }

    /**
     * A child in another repo shares nothing with the parent sandbox: it is
     * restored from its own repo's template and branches off that default branch.
     */
    private function provisionFromOwnTemplate(Thread $child): void
    {
        if ($this->mustWaitForTemplate($child)) {
            return;
        }

        if (! $this->build($child)) {
            return;
        }

        $this->checkoutBranch($child);
        $child->forceFill(['queued_for_slot_at' => null])->save();
    }

    /**
     * A child never clones a stale repository template: it waits, queued, for the setup that rebuilds it.
     */
    private function mustWaitForTemplate(Thread $child): bool
    {
        $repository = Repository::query()->where('slug', $child->repo)->first();

        if ($repository === null || ! $this->templateDrift->mustWait($repository)) {
            return false;
        }

        $child->forceFill(['queued_for_slot_at' => $child->queued_for_slot_at ?? now(), 'blocked_reason' => RepositorySetupProgress::blockReason($repository), 'blocked_at' => $child->blocked_at ?? now()])->save();

        return true;
    }

    private function cloneWithParentChanges(Thread $parent, Thread $child): void
    {
        $head = trim($this->mustRun($parent, ['git', 'rev-parse', 'HEAD']));
        $secrets = SecretFilePatterns::filter($this->lines($this->mustRun($parent, ['git', 'diff', '--name-only', 'HEAD'])));
        $diff = $this->mustRun($parent, ['git', 'diff', '--binary', 'HEAD', '--', '.', ...array_map(fn (string $path): string => ":(exclude){$path}", $secrets)]);
        $untrackedAll = $this->lines($this->mustRun($parent, ['git', 'ls-files', '--others', '--exclude-standard']));
        $untracked = array_values(array_diff($untrackedAll, SecretFilePatterns::filter($untrackedAll)));
        $archive = $untracked === [] ? '' : trim($this->mustRun($parent, ['bash', '-c', 'tar -cf - -T - | base64 -w0'], implode("\n", $untracked)));

        if (! $this->build($child)) {
            return;
        }

        $this->mustRun($child, ['git', 'checkout', '-B', (string) ($child->branch ?? $parent->branch ?? 'HEAD'), $head]);

        if (trim($diff) !== '') {
            $this->mustRun($child, ['git', 'apply', '--binary', '--whitespace=nowarn'], $diff);
        }

        if ($archive !== '') {
            $this->mustRun($child, ['bash', '-c', 'base64 -d | tar -xf -'], $archive);
        }

        $child->forceFill(['queued_for_slot_at' => null])->save();
    }

    /**
     * Builds the sandbox from the template. The place that the child holds stays when a new thread may use it too; otherwise
     * the child takes one on another server instead. False when it waits in the queue for a place.
     */
    private function build(Thread $child): bool
    {
        $child->startsFromTemplate = true;

        if ($this->placement->serversFor($child) !== [$child->sandboxServer()] && ! $this->lifecycle->takePlace($child)) {
            $this->wait($child);

            return false;
        }

        $wake = $this->lifecycle->build($child);

        if ($wake->waitingForSlot) {
            $this->wait($child);

            return false;
        }

        if (! $wake->ready) {
            throw new RuntimeException("Could not build the sandbox of sub-thread {$child->name}.");
        }

        // The steps would say that somebody else built it, and could have work in it.
        $child->restoreSteps()->delete();
        $this->recordContainer($child);

        return true;
    }

    /** The reason is for a person. Without one the child waits for a free place. */
    private function wait(Thread $child, ?string $reason = null): void
    {
        $child->forceFill(['queued_for_slot_at' => $child->queued_for_slot_at ?? now(), 'current_step' => $reason])->save();
    }

    private function checkoutBranch(Thread $child): void
    {
        if (blank($child->branch)) {
            return;
        }

        if ($child->opens_pull_request) {
            $this->checkoutFromNewestDefaultBranch($child);

            return;
        }

        $this->mustRun($child, ['git', 'checkout', '-B', (string) $child->branch]);
    }

    /**
     * A sub-thread with a pull request of its own is independent work, so it starts from the default branch as it is now.
     * A failed fetch leaves the template's copy of it. The disk can hold uncommitted changes of the parent, and git refuses to
     * switch over them without force.
     */
    private function checkoutFromNewestDefaultBranch(Thread $child): void
    {
        $defaultBranch = Repository::query()->where('slug', $child->repo)->value('default_branch') ?: 'main';

        $this->sandboxes->exec($child, ['git', 'fetch', 'origin', $defaultBranch]);
        $this->mustRun($child, ['git', 'checkout', '--force', '-B', (string) $child->branch, "origin/{$defaultBranch}"]);
        // Its settings file is the default branch's of now, not of the parent's start, so its first turn fetches the baseline anew.
        $child->forceFill(['settings_baseline' => null, 'settings_baseline_content' => null, 'settings_baseline_commit' => null])->save();
    }

    /**
     * Destroys the copy this call made, never a container that another thread uses: a name that the child shares
     * with its parent or any other thread is left alone. Returns why the copy could not be destroyed.
     */
    private function destroyOwnCopy(Thread $child): ?Throwable
    {
        if ($this->isSharedContainer($child)) {
            return null;
        }

        try {
            $this->sandboxes->destroy($child);

            return null;
        } catch (Throwable $destroyFailure) {
            report($destroyFailure);

            return $destroyFailure;
        }
    }

    private function isSharedContainer(Thread $child): bool
    {
        return $child->sandbox_container !== null
            && Thread::query()->withoutGlobalScopes()->where('sandbox_container', $child->sandbox_container)->whereKeyNot($child->id)->exists();
    }

    private function recordRunning(Thread $child): void
    {
        $this->recordContainer($child);
        $child->forceFill(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_state_changed_at' => now()])->save();
    }

    /** The real manager records the container itself; a manager that does not leaves the conventional name. */
    private function recordContainer(Thread $child, ?Thread $parent = null): void
    {
        $child->refresh();

        if ($child->sandbox_container === null) {
            // Only a copy writes the server here, with the name and before it starts. Every other sandbox has it from its place.
            $child->forceFill([
                'sandbox_container' => "yak-thread-{$child->id}",
                ...($parent !== null ? ['sandbox_host' => $parent->sandboxServer()] : []),
            ])->save();
        }
    }

    /**
     * @param  list<string>  $command
     */
    private function mustRun(Thread $thread, array $command, ?string $stdin = null): string
    {
        $result = $this->sandboxes->exec($thread, $command, $stdin);

        if ($result->failed()) {
            throw new RuntimeException(trim("{$command[0]} {$command[1]} failed (exit {$result->exitCode()}) " . Str::limit(SecretRedactor::redact(trim($result->errorOutput())), 500)));
        }

        return $result->output();
    }

    /**
     * @return list<string>
     */
    private function lines(string $output): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", $output)), fn (string $line): bool => $line !== ''));
    }
}
