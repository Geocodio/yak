<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\SandboxReference;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ThreadActionRefused;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Datasets\DatasetClones;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Repos\RepositorySetupProgress;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use App\Services\Threads\ThreadSandbox;
use App\Support\SecretFilePatterns;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Gives an implement, mockup or general child its own sandbox: a copy of the
 * parent's sandbox, or a fresh clone plus the parent's uncommitted changes
 * when the copy fails; a child in another repo is restored from that repo's
 * own template instead. A child that has to wait, for its repository template or
 * for its parent, is marked `queued_for_slot_at` and left for the caller to retry.
 */
class ChildSandboxProvisioner
{
    public function __construct(
        private readonly SandboxManager $sandboxes,
        private readonly ThreadSandbox $lifecycle,
        private readonly RepositoryTemplateDrift $templateDrift,
        private readonly DatasetClones $datasetClones,
    ) {}

    /**
     * Whether the parent has a sandbox to copy, after waking it when it has none. A child in another repository needs
     * nothing of its parent, and a stopped sandbox copies as well as a running one.
     */
    public function canCopyParent(Thread $child): bool
    {
        $parent = Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id);

        return $child->repo !== $parent->repo
            || in_array($parent->sandbox_state, [ThreadSandboxState::Running, ThreadSandboxState::Paused, ThreadSandboxState::Stopped], true)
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
            $child->forceFill(['queued_for_slot_at' => $child->queued_for_slot_at ?? now()])->save();

            return;
        }

        $this->recordContainer($child, $parent);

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
            if (! $this->lifecycle->ensureAwake($parent)->ready) {
                $child->forceFill(['queued_for_slot_at' => $child->queued_for_slot_at ?? now()])->save();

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
     * A start that failed leaves its container behind, and Incus copies nothing onto a name that exists. The name is recorded
     * before the copy, so a copy that was cut off is found too. Only a child that never had a turn is provisioned, so the
     * container holds no work, unless a person took the child over.
     *
     * False when a copy on another server could not be deleted. It can hold the parent's private files, and only the child's
     * row says where it is, so the row stays as it is and the child waits in the queue, which tries again.
     */
    private function removeLeftover(Thread $child): bool
    {
        if ($child->sandbox_container === null || $child->taken_over_at !== null || $child->runs()->exists() || $this->isSharedContainer($child)) {
            return true;
        }

        if (! $this->destroyOwnCopy($child) && $child->sandboxServer() !== SandboxReference::LOCAL) {
            $child->forceFill(['queued_for_slot_at' => $child->queued_for_slot_at ?? now()])->save();

            return false;
        }

        $child->restoreSteps()->delete();
        $child->forceFill(['sandbox_container' => null, 'sandbox_host' => null, 'sandbox_state' => ThreadSandboxState::None, 'sandbox_state_changed_at' => now(), 'settings_changed_at' => null])->save();

        return true;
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

        $this->recordContainer($child);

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

        $this->recordContainer($child);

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

    /** False when the child waits in the queue for a place, because its server failed and no other one has room. */
    private function build(Thread $child): bool
    {
        $wake = $this->lifecycle->build($child);

        if ($wake->waitingForSlot) {
            $child->forceFill(['queued_for_slot_at' => $child->queued_for_slot_at ?? now()])->save();

            return false;
        }

        if (! $wake->ready) {
            throw new RuntimeException("Could not build the sandbox of sub-thread {$child->name}.");
        }

        return true;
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
     * with its parent or any other thread is left alone. False when the copy could not be destroyed.
     */
    private function destroyOwnCopy(Thread $child): bool
    {
        if ($this->isSharedContainer($child)) {
            return true;
        }

        try {
            $this->sandboxes->destroy($child);

            return true;
        } catch (Throwable $destroyFailure) {
            report($destroyFailure);

            return false;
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
            // A copy lands on the parent's server, so the child records it with the name before the copy starts.
            $child->forceFill([
                'sandbox_container' => "yak-thread-{$child->id}",
                ...($parent !== null ? ['sandbox_host' => $parent->sandbox_host] : []),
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
