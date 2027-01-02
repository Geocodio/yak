<?php

namespace App\Jobs;

use App\Enums\RepositoryRole;
use App\Enums\TeleportState;
use App\Enums\TeleportStep;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\TeleportError;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Teleport\BranchHeadVerifier;
use App\Services\Teleport\TeleportEnvironmentNote;
use App\Services\Teleport\TeleportExtras;
use App\Services\Teleport\Teleports;
use App\Services\Teleport\TeleportUpCompleter;
use App\Services\Teleport\TeleportWorktrees;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\EnvironmentNote;
use App\Services\Threads\RefreshTriggers;
use App\Services\Threads\Repos\RepositorySetupProgress;
use App\Services\Threads\ThreadDiffCapture;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

/**
 * Teleport up, steps d to f: wake the sandbox, bring it to the pushed head, restore the session, move ownership.
 * A failure before the ownership move marks the teleport failed and leaves the owner alone.
 */
class PrepareTeleportUpJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /** Unlimited releases: the job re-queues itself until the sandbox is awake or the slot wait runs out. */
    public int $tries = 0;

    /** Waking and restoring a sandbox can take minutes; the default worker timeout would kill the job silently. */
    public int $timeout = 600;

    public bool $failOnTimeout = true;

    public function __construct(public string $teleportId) {}

    public function handle(
        ThreadSandbox $sandbox,
        SandboxManager $sandboxes,
        SessionFileSync $sessions,
        RefreshTriggers $refresh,
        EnvironmentNote $note,
        TeleportUpCompleter $completer,
        Teleports $teleports,
        TeleportExtras $extras,
        BranchHeadVerifier $heads,
    ): void {
        $teleport = Teleport::query()->find($this->teleportId);

        if ($teleport === null || $teleport->state !== TeleportState::Preparing) {
            return;
        }

        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($teleport->thread_id);

        try {
            $pushState = $this->checkPushedBranches($teleport, $heads);

            if ($pushState === 'waiting') {
                $this->release((int) config('yak.teleport.push_check_seconds'));

                return;
            }

            if ($pushState === 'missing') {
                $teleports->fail($teleport->refresh(), 'push_not_visible', 'Yak still cannot see the pushed branch on GitHub. Check access to the repo and run yak teleport again.');

                return;
            }

            $sandboxState = $this->prepare($teleport, $thread, $sandbox, $sandboxes, $sessions, $refresh, $note, $extras);

            if ($sandboxState === null) {
                if ($this->slotWaitExpired($teleport)) {
                    if (($teleport->refresh()->payload['server_silent'] ?? false) === true) {
                        $teleports->fail($teleport, 'server_unreachable', 'The server of the sandbox does not answer. Your work is safe on GitHub; run yak teleport again later.');

                        return;
                    }

                    $teleports->fail($teleport->refresh(), 'no_sandbox_slot', 'Yak has no free sandbox right now. Your work is safe on Yak; run yak teleport again later.');

                    return;
                }

                $this->release((int) config('yak.teleport.slot_poll_seconds', 5));

                return;
            }

            // Commits made on the computer change what a pull request holds, and no turn has to follow that would capture them.
            if ($sandboxState === 'ready') {
                app(ThreadDiffCapture::class)->capture($thread->refresh());
            }

            $completer->finish($teleport->refresh(), $sandboxState);
        } catch (Throwable $exception) {
            $teleports->fail($teleport->refresh(), 'teleport_failed', $exception instanceof TeleportError || $exception instanceof RuntimeException ? $exception->getMessage() : 'Preparing the sandbox failed.');
            report($exception);
        }
    }

    /**
     * Checks that every pushed branch shows the head the CLI sent, as GitHub sees it. GitHub can lag behind a push,
     * so a mismatch is asked again a few times before the teleport fails. 'ok' once all heads match.
     *
     * @return 'ok'|'waiting'|'missing'
     */
    private function checkPushedBranches(Teleport $teleport, BranchHeadVerifier $heads): string
    {
        $payload = $teleport->payload ?? [];

        if (($payload['push_verified'] ?? false) === true) {
            return 'ok';
        }

        $isVisible = array_all($payload['pushed_branches'] ?? [], fn (array $entry): bool => $heads->headOf($entry['repo'], $entry['branch']) === $entry['head_sha']);

        if ($isVisible) {
            $teleport->forceFill(['payload' => [...$payload, 'push_verified' => true]])->save();

            return 'ok';
        }

        $checks = (int) ($payload['push_checks'] ?? 0) + 1;

        if ($checks >= (int) config('yak.teleport.push_check_attempts')) {
            return 'missing';
        }

        $teleport->forceFill(['payload' => [...$payload, 'push_checks' => $checks]])->save();

        return 'waiting';
    }

    private function prepare(
        Teleport $teleport,
        Thread $thread,
        ThreadSandbox $sandbox,
        SandboxManager $sandboxes,
        SessionFileSync $sessions,
        RefreshTriggers $refresh,
        EnvironmentNote $note,
        TeleportExtras $extras,
    ): ?string {
        $wasRestored = in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true);

        $teleport->progressStep(TeleportStep::Restore, 'running');
        $wake = $sandbox->ensureAwake($thread);
        $waitsForRepository = $wake->restoring && in_array($thread->refresh()->blocked_reason, [ThreadBlockReason::WaitingForRepository, ThreadBlockReason::RepositorySetupFailed], true);

        // The repository has no template yet: a failed setup, or one that outlasts the slot wait, hands the thread over waiting.
        // It restores by itself once setup has run.
        if ($waitsForRepository && ($thread->blocked_reason === ThreadBlockReason::RepositorySetupFailed || $this->slotWaitExpired($teleport))) {
            // The restore that runs after setup knows only the branch, so the worktrees would be lost.
            if (($teleport->payload['worktrees'] ?? []) !== []) {
                throw new RuntimeException("{$thread->repo} is not set up on Yak yet, so the subagent worktrees cannot move. Run yak teleport again after its setup.");
            }

            $teleport->progressStep(TeleportStep::Restore, 'waiting', RepositorySetupProgress::waitingNotice(Repository::query()->where('slug', $thread->repo)->first(), $thread->repo));

            return 'waiting_for_repository';
        }

        if ($wake->waitingForSlot || $wake->restoring) {
            $teleport->touchCall();
            $teleport->forceFill(['payload' => [...($teleport->payload ?? []), 'waiting_for_slot' => $wake->waitingForSlot, 'server_silent' => $wake->isServerSilent]])->save();

            if ($wake->isServerSilent) {
                $teleport->progressStep(TeleportStep::Restore, 'running', 'waiting for the server of the sandbox, which does not answer');
            }

            return null;
        }

        if (! $wake->ready) {
            $teleport->progressStep(TeleportStep::Restore, 'failed');

            throw new RuntimeException('Restoring the sandbox failed.');
        }

        $teleport->progressStep(TeleportStep::Restore, 'done');
        $thread->refresh();

        if ($wasRestored) {
            // The restore already checked out the branch, ran setup and refresh, and restored the session.
            $this->prepareExtras($teleport, $thread, $extras);
            $this->writeNote($teleport, $thread, $note);

            foreach ([TeleportStep::FetchBranch, TeleportStep::Setup, TeleportStep::Refresh, TeleportStep::SessionRestore] as $step) {
                $teleport->progressStep($step, 'done');
            }

            return 'ready';
        }

        $this->fetchBranches($teleport, $thread, $sandboxes);
        $this->prepareExtras($teleport, $thread, $extras);
        $this->runSetup($teleport, $thread, $sandboxes, $refresh);
        $this->runRefresh($teleport, $thread, $refresh, $sandboxes);

        $teleport->progressStep(TeleportStep::SessionRestore, 'running');
        $sandbox->endRunner($thread);
        $sessions->restoreIntoSandbox($thread);
        $this->linkLocalPath($thread, $teleport, $sandboxes);
        $this->writeNote($teleport, $thread, $note);
        $teleport->progressStep(TeleportStep::SessionRestore, 'done');

        return 'ready';
    }

    /**
     * True once the teleport has waited longer than the slot wait. A missing start time is written now so the clock always runs.
     */
    private function slotWaitExpired(Teleport $teleport): bool
    {
        $startedAt = $teleport->payload['prepare_started_at'] ?? null;

        if ($startedAt === null) {
            $teleport->forceFill(['payload' => [...($teleport->payload ?? []), 'prepare_started_at' => now()->toIso8601String()]])->save();

            return false;
        }

        return Carbon::parse($startedAt)->diffInMinutes(now(), true) > (int) config('yak.teleport.slot_wait_minutes');
    }

    private function fetchBranches(Teleport $teleport, Thread $thread, SandboxManager $sandboxes): void
    {
        $teleport->progressStep(TeleportStep::FetchBranch, 'running');

        foreach ($thread->repositories->where('role', RepositoryRole::Primary) as $repository) {
            $head = $teleport->branch_heads[$repository->repo] ?? $this->headFor($teleport, $repository->repo);

            if ($head === null || blank($repository->branch)) {
                continue;
            }

            foreach ([
                ['git', '-C', $repository->sandbox_path, 'fetch', 'origin', $repository->branch],
                ['git', '-C', $repository->sandbox_path, 'checkout', '-B', $repository->branch],
                ['git', '-C', $repository->sandbox_path, 'reset', '--hard', $head],
            ] as $command) {
                $result = $sandboxes->exec($thread, $command);

                if ($result->failed()) {
                    $teleport->progressStep(TeleportStep::FetchBranch, 'failed');

                    throw new RuntimeException("Bringing {$repository->repo} to the pushed branch failed.");
                }
            }
        }

        $teleport->progressStep(TeleportStep::FetchBranch, 'done');
    }

    private function prepareExtras(Teleport $teleport, Thread $thread, TeleportExtras $extras): void
    {
        try {
            $report = $extras->prepare($thread, $teleport);
            app(TeleportWorktrees::class)->prepare($thread, $teleport);
        } catch (RuntimeException $exception) {
            $teleport->progressStep(TeleportStep::FetchBranch, 'failed');

            throw $exception;
        }

        $teleport->forceFill(['payload' => [...($teleport->payload ?? []), 'sandbox_repos' => $report]])->save();
    }

    private function headFor(Teleport $teleport, string $repo): ?string
    {
        foreach ($teleport->branch_heads ?? [] as $name => $head) {
            if (strtolower($name) === strtolower($repo)) {
                return $head;
            }
        }

        return null;
    }

    private function runSetup(Teleport $teleport, Thread $thread, SandboxManager $sandboxes, RefreshTriggers $refresh): void
    {
        $teleport->progressStep(TeleportStep::Setup, 'running');

        if ($sandboxes->exec($thread, ['test', '-f', '.yak/setup.sh'])->successful()) {
            $result = $sandboxes->exec($thread, ['bash', '.yak/setup.sh'], env: $refresh->buildEnvironment($thread));

            if ($result->failed()) {
                $teleport->progressStep(TeleportStep::Setup, 'failed');

                throw new RuntimeException('The setup script failed.');
            }
        }

        foreach ($this->changesExtras($thread) as $repository) {
            $setupScript = "{$repository->sandbox_path}/.yak/setup.sh";

            if ($sandboxes->exec($thread, ['test', '-f', $setupScript])->successful()
                && $sandboxes->exec($thread, ['bash', $setupScript], env: $refresh->buildEnvironment($thread))->failed()) {
                $teleport->progressStep(TeleportStep::Setup, 'failed');

                throw new RuntimeException("The setup script of {$repository->repo} failed.");
            }
        }

        $teleport->progressStep(TeleportStep::Setup, 'done');
    }

    /**
     * @return Collection<int, ThreadRepository>
     */
    private function changesExtras(Thread $thread): Collection
    {
        return $thread->repositories()->where('role', RepositoryRole::Changes->value)->get();
    }

    /**
     * Runs the commands each changes extra's own refresh map calls for.
     *
     * @return list<string>
     */
    private function refreshExtras(Thread $thread, SandboxManager $sandboxes, RefreshTriggers $refresh): array
    {
        $ran = [];

        foreach ($this->changesExtras($thread) as $repository) {
            $map = $refresh->configFor($thread, $repository->sandbox_path);

            if ($map === []) {
                continue;
            }

            $listing = $sandboxes->exec($thread, ['git', '-C', $repository->sandbox_path, 'ls-files'])->output();
            $files = array_values(array_filter(array_map('trim', explode("\n", $listing))));

            foreach ($refresh->matching($map, $files) as $command) {
                $result = $sandboxes->exec($thread, ['sh', '-c', "cd {$repository->sandbox_path} && {$command}"], env: $refresh->buildEnvironment($thread));
                $ran[] = "{$repository->repo}: {$command}";

                if ($result->failed()) {
                    throw new RuntimeException("Refresh command failed in {$repository->repo}: {$command}");
                }
            }
        }

        return $ran;
    }

    private function runRefresh(Teleport $teleport, Thread $thread, RefreshTriggers $refresh, SandboxManager $sandboxes): void
    {
        $teleport->progressStep(TeleportStep::Refresh, 'running');
        $results = $refresh->run($thread);
        $ran = array_map(fn ($result): string => $result->command, $results);
        $last = end($results);

        if ($last === false || $last->succeeded()) {
            try {
                $ran = [...$ran, ...$this->refreshExtras($thread, $sandboxes, $refresh)];
            } catch (RuntimeException $exception) {
                $teleport->progressStep(TeleportStep::Refresh, 'failed');

                throw $exception;
            }
        }

        $teleport->forceFill(['payload' => [...($teleport->payload ?? []), 'refresh_ran' => $ran]])->save();

        if ($last !== false && ! $last->succeeded()) {
            $teleport->progressStep(TeleportStep::Refresh, 'failed');

            throw new RuntimeException("Refresh command failed: {$last->command}");
        }

        $teleport->progressStep(TeleportStep::Refresh, 'done');
    }

    private function linkLocalPath(Thread $thread, Teleport $teleport, SandboxManager $sandboxes): void
    {
        $workspace = (string) config('yak.sandbox.workspace_path', '/workspace');
        $links = [];

        if (filled($thread->local_repo_path)) {
            $links[(string) $thread->local_repo_path] = $workspace;
        }

        foreach ($this->changesExtras($thread) as $repository) {
            $localPath = $teleport->localPathOf($repository->repo);

            if ($localPath !== null) {
                $links[$localPath] = $repository->sandbox_path;
            }
        }

        foreach ($links as $localPath => $target) {
            $sandboxes->exec($thread, ['sh', '-c', SandboxManager::LINK_LOCAL_PATH_SCRIPT, 'sh', $localPath, $target]);
        }
    }

    private function writeNote(Teleport $teleport, Thread $thread, EnvironmentNote $note): void
    {
        $note->write($thread, app(TeleportEnvironmentNote::class)->forUp($thread, $teleport->refresh()));
    }

    public function failed(Throwable $exception): void
    {
        $teleport = Teleport::query()->find($this->teleportId);

        if ($teleport !== null) {
            app(Teleports::class)->fail($teleport, 'teleport_failed', 'Preparing the sandbox failed.');
        }
    }
}
