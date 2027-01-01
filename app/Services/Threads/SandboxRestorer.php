<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Enums\RepositorySetupStatus;
use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxNotCreated;
use App\Exceptions\SandboxNotReady;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadRestoreStep;
use App\Services\Datasets\DatasetAvailability;
use App\Services\Datasets\DatasetClones;
use App\Services\IncusSandboxManager;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Teleport\TeleportWorktrees;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Contracts\SessionFileSync;
use App\Services\Threads\Repos\CommitAuthor;
use App\Services\Threads\Repos\ExtraRepositorySetup;
use App\Services\Threads\Repos\ThreadGitHubCredentials;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Rebuilds a thread sandbox in seven recorded steps. A retry resumes at the
 * first step that did not finish; an earlier restore that completed, or whose sandbox is gone, starts over.
 */
class SandboxRestorer
{
    private const OUTPUT_LIMIT = 65536;

    /** The most bytes the TEXT column of a step's error holds: MariaDB refuses a longer value. */
    private const ERROR_LIMIT = 65535;

    /** @var list<string> */
    private array $secrets = [];

    public function __construct(
        private SandboxManager $sandboxes,
        private RefreshTriggers $refresh,
        private SessionFileSync $sessions,
        private EnvironmentNote $note,
        private DatasetClones $datasetClones,
    ) {}

    /**
     * False when a step failed, which blocks the thread. When its server went away, the step waits and the block goes
     * by itself once the server is back.
     *
     * @throws SandboxNotCreated when a thread without a sandbox could not get one because of its server. The thread names no
     *                           server and no container then, and a server that failed is not chosen for it again: ask for another place.
     */
    public function restore(Thread $thread): bool
    {
        if (! $thread->hasRepository()) {
            return false;
        }

        $this->secrets = array_values(array_filter($this->refresh->storedCredentials($thread), fn (string $value): bool => $value !== ''));

        $hadSandbox = ! $thread->isWithoutSandbox();

        foreach ($this->stepsFor($thread) as $step) {
            if (in_array($step->status, [RestoreStepStatus::Succeeded, RestoreStepStatus::Skipped], true)) {
                continue;
            }

            $server = $thread->sandboxServer();

            try {
                try {
                    $this->attempt($step, $thread);
                } catch (Throwable $exception) {
                    if ($thread->isWithoutSandbox() || ! $this->isServerFault($exception, $thread)) {
                        throw $exception;
                    }

                    if (app(SandboxServers::class)->wentAway($thread->sandboxServer())) {
                        $step->update(['status' => RestoreStepStatus::Pending]);
                        app(LostServers::class)->block($thread);

                        return false;
                    }

                    // The server answers, so the command itself was too slow, and a second run would be too.
                    if ($exception instanceof ProcessTimedOutException) {
                        throw $step->step === RestoreStepName::CreateSandbox ? $exception : new RuntimeException('A command of this step did not finish in time.', previous: $exception);
                    }

                    // The server is there again, so the cut was a short one.
                    $this->attempt($step, $thread);
                }
            } catch (Throwable $exception) {
                if ($step->step === RestoreStepName::CreateSandbox && $this->mayMoveAfter($exception, $thread, $hadSandbox)) {
                    $thread->restoreSteps()->delete();

                    throw new SandboxNotCreated('The sandbox could not be made on its server.');
                }

                $step->update(['status' => RestoreStepStatus::Failed, 'error' => $this->sentenceFor($exception, $thread, $server), 'finished_at' => now()]);
                $thread->update(['blocked_reason' => ThreadBlockReason::RestoreFailed, 'blocked_at' => $thread->blocked_at ?? now()]);

                return false;
            }
        }

        if ($thread->blocked_reason === ThreadBlockReason::RestoreFailed) {
            $thread->update(['blocked_reason' => null, 'blocked_at' => null]);
        }

        return true;
    }

    private function attempt(ThreadRestoreStep $step, Thread $thread): void
    {
        $step->update(['status' => RestoreStepStatus::Running, 'output' => null, 'error' => null, 'started_at' => now(), 'finished_at' => null]);
        $ran = $this->perform($step, $thread);
        $step->update(['status' => $ran ? RestoreStepStatus::Succeeded : RestoreStepStatus::Skipped, 'finished_at' => now()]);
    }

    /** Whether the step failed because of another server and not because of its own command. */
    private function isServerFault(Throwable $exception, Thread $thread): bool
    {
        return $thread->sandboxServer() !== SandboxReference::LOCAL && ($exception instanceof ProcessTimedOutException
            || $exception instanceof SandboxServerUnreachable
            || ($exception instanceof SandboxCommandFailed && SandboxCommandFailed::isConnectionError($exception->getMessage())));
    }

    /** What the person reads. Text that another server wrote stays in the log. */
    private function sentenceFor(Throwable $exception, Thread $thread, string $server): string
    {
        $sentence = SandboxCommandFailed::sentenceFor($exception, $server);

        if ($sentence === SandboxCommandFailed::SENTENCE) {
            Log::warning('A restore step failed on another server', ['thread' => $thread->id, 'server' => $server, 'error' => $exception instanceof SandboxCommandFailed ? $this->scrub($exception->getMessage()) : $exception::class]);
        }

        return mb_strcut($this->scrub($sentence), 0, self::ERROR_LIMIT);
    }

    /**
     * @return Collection<int, ThreadRestoreStep>
     */
    private function stepsFor(Thread $thread): Collection
    {
        $steps = $thread->restoreSteps()->get();
        $isFinished = fn (ThreadRestoreStep $step): bool => in_array($step->status, [RestoreStepStatus::Succeeded, RestoreStepStatus::Skipped], true);

        // The finished steps of a sandbox that is gone went with it.
        $isSandboxGone = in_array($thread->sandbox_state, [ThreadSandboxState::None, ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true);

        if (! $isSandboxGone && $steps->isNotEmpty() && ! $steps->every($isFinished)) {
            return $steps;
        }

        $thread->restoreSteps()->delete();

        return collect(RestoreStepName::cases())->map(fn (RestoreStepName $name): ThreadRestoreStep => $thread->restoreSteps()->create([
            'position' => $name->position(),
            'step' => $name,
            'status' => RestoreStepStatus::Pending,
        ]));
    }

    /** Returns false when the step had no work to do. */
    private function perform(ThreadRestoreStep $step, Thread $thread): bool
    {
        return match ($step->step) {
            RestoreStepName::CreateSandbox => $this->createSandbox($thread),
            RestoreStepName::CheckoutBranch => $this->checkoutBranch($step, $thread),
            RestoreStepName::RunSetupScript => $this->runSetupScript($step, $thread),
            RestoreStepName::RunRefreshTriggers => $this->runRefreshTriggers($step, $thread),
            RestoreStepName::SetUpExtraRepositories => $this->setUpExtraRepositories($step, $thread),
            RestoreStepName::RestoreSessionFiles => $this->restoreSessionFiles($step, $thread),
            RestoreStepName::PrepareEnvironment => $this->prepareEnvironment($step, $thread),
        };
    }

    private function createSandbox(Thread $thread): bool
    {
        app(TeleportWorktrees::class)->markMissing($thread);

        // A sandbox its starter warmed while typing is copied and started already.
        if (app(WarmSandboxes::class)->adopt($thread)) {
            return $this->recordRunning($thread);
        }

        $this->sandboxes->create($thread);

        // The sandbox is new: when it cannot start (for example its shared credentials could not be removed),
        // it is destroyed and the step fails with that reason.
        try {
            $this->attachDataset($thread);
            $this->sandboxes->start($thread);
            $this->datasetClones->settleStarted($thread, $thread->sandbox_container ?? 'yak-thread-' . $thread->id);
        } catch (Throwable $exception) {
            // On a runner the caller deletes it, after it paused a server that hangs.
            if ($thread->sandboxServer() === SandboxReference::LOCAL) {
                $hadSandbox = ! $thread->isWithoutSandbox();

                if (! $this->deleteNew($thread) && ! $hadSandbox) {
                    $this->leaveContainer($thread);
                }
            }

            throw $exception;
        }

        return $this->recordRunning($thread);
    }

    /**
     * The new sandbox on a runner failed. A thread that had none before lets go of it, and true says that another place may
     * give it one: after a failure of the runner itself, or when the template copy there was replaced. A thread that has a
     * sandbox keeps its row and the container, which can be the one it works in.
     */
    private function mayMoveAfter(Throwable $exception, Thread $thread, bool $hadSandbox): bool
    {
        $reference = SandboxReference::of($thread);

        if ($reference->isLocal()) {
            return false;
        }

        $isServerFault = $exception instanceof ProcessTimedOutException
            || ($exception instanceof SandboxCommandFailed && ! ($exception instanceof SandboxNotCreated && ! $exception->isServerFault));

        if ($isServerFault) {
            // Only the class of a timeout: its message is the command.
            Log::warning('A sandbox could not be made on its server', ['thread' => $thread->id, 'server' => $reference->server, 'error' => $exception instanceof SandboxCommandFailed ? $exception->getMessage() : $exception::class]);

            // A template that does not boot would pause every server in turn.
            if (! $exception instanceof SandboxNotReady) {
                app(SandboxServers::class)->pause($reference->server);
            }
        }

        if ($hadSandbox) {
            return false;
        }

        // The container with that name is of an earlier sandbox. The job deletes it once no thread names it there.
        $isNameTaken = $exception instanceof SandboxNotCreated && $exception->isNameTaken;
        $isDeleted = ! $isNameTaken && $this->deleteNew($thread);

        if (! $isDeleted) {
            $this->leaveContainer($thread);
        }

        // A sub-thread is offered the server of its parent also without a template copy there.
        $hasNoCopy = $exception instanceof SandboxNotCreated && $exception->isCopyGone
            && app(TemplateCopies::class)->sourceFor(Repository::query()->withoutVisibilityScope()->where('slug', $thread->repo)->firstOrFail(), $reference->server) === null;

        // Where the old container is still there its name is taken too.
        if ($isServerFault || ! $isDeleted || $hasNoCopy) {
            app(SandboxPlacement::class)->avoid($thread, $reference->server);
        }

        return $isServerFault || $isNameTaken || ($exception instanceof SandboxNotCreated && $exception->isCopyGone);
    }

    /**
     * The thread lets go of a new container that could not be deleted, and a job deletes it: it can hold private files,
     * and the thread may never start again.
     */
    private function leaveContainer(Thread $thread): void
    {
        $reference = SandboxReference::of($thread);
        DeleteUnnamedSandboxJob::dispatch($reference->server, $reference->container);
        $this->forgetSandbox($thread);
    }

    /** Deletes the container that this restore made. False when that failed; the row then keeps its name and server. */
    private function deleteNew(Thread $thread): bool
    {
        try {
            if ($thread->sandbox_container !== null || $thread->sandboxServer() === SandboxReference::LOCAL) {
                $this->sandboxes->destroy($thread);
            }
        } catch (Throwable $failure) {
            report($failure instanceof ProcessTimedOutException ? new SandboxCommandFailed("Deleting the new sandbox of thread {$thread->id} did not finish.") : $failure);

            return false;
        }

        // On the main server a sandbox that is gone keeps its name, which the next one gets again.
        if ($thread->sandbox_state === ThreadSandboxState::None || $thread->sandboxServer() !== SandboxReference::LOCAL) {
            $this->forgetSandbox($thread);
        }

        return true;
    }

    /** The row lets go of the container that this restore built, and of no other. */
    private function forgetSandbox(Thread $thread): void
    {
        // Another process can clear the server of a thread that has no sandbox yet.
        Thread::query()->withoutGlobalScopes()->whereKey($thread->id)
            ->where('sandbox_container', $thread->sandbox_container)
            ->where(fn (Builder $query) => $query->where('sandbox_host', $thread->sandbox_host)->orWhereNull('sandbox_host'))
            ->update(['sandbox_container' => null, 'sandbox_host' => null, 'sandbox_ip' => null]);
        $thread->refresh();
    }

    private function recordRunning(Thread $thread): bool
    {
        $values = ['sandbox_state' => ThreadSandboxState::Running->value, 'sandbox_state_changed_at' => now(), 'sandbox_deleted_unchecked_reason' => null];

        if ($thread->sandbox_container !== null) {
            // A research sub-thread left the old server with its parent, and the new sandbox can be on another one.
            Thread::withoutGlobalScopes()->where('sandbox_container', $thread->sandbox_container)->update([...$values, 'sandbox_host' => $thread->sandbox_host]);
        }

        $thread->forceFill($values)->save();
        $thread->refresh();
        app(SandboxPlacement::class)->stopAvoiding($thread);

        return true;
    }

    /** A missing or failed dataset clone never blocks the restore. A limited thread gets no dataset: it may hold private data. */
    private function attachDataset(Thread $thread): void
    {
        $repository = Repository::where('slug', $thread->repo)->first();

        if ($repository !== null && ! $repository->is_workspace && ! $thread->hasPublicRepoLimits()) {
            $this->datasetClones->attach($thread, $repository, $thread->sandbox_container ?? 'yak-thread-' . $thread->id);
        }
    }

    private function checkoutBranch(ThreadRestoreStep $step, Thread $thread): bool
    {
        $this->configureGit($thread);

        $branch = (string) $thread->branch;

        if ($branch === '') {
            return false;
        }

        $fetch = $this->run($step, $thread, ['git', 'fetch', 'origin', $branch]);

        if ($fetch->successful()) {
            $this->mustRun($step, $thread, ['git', 'checkout', '-B', $branch, 'FETCH_HEAD']);
        } elseif (str_contains($fetch->errorOutput(), "couldn't find remote ref")) {
            // The branch was never pushed, so it starts from the template's checkout.
            $this->mustRun($step, $thread, ['git', 'checkout', '-B', $branch]);
        } else {
            throw new RuntimeException("git fetch failed (exit {$fetch->exitCode()})");
        }

        foreach (app(TeleportWorktrees::class)->restore($thread) as $line) {
            $this->append($step, "{$line}\n");
        }

        return true;
    }

    private function runSetupScript(ThreadRestoreStep $step, Thread $thread): bool
    {
        if ($this->sandboxes->exec($thread, ['test', '-f', '.yak/setup.sh'])->failed()) {
            return false;
        }

        $this->mustRun($step, $thread, ['bash', '.yak/setup.sh'], $this->refresh->buildEnvironment($thread));

        return true;
    }

    private function runRefreshTriggers(ThreadRestoreStep $step, Thread $thread): bool
    {
        $results = $this->refresh->run($thread);

        foreach ($results as $result) {
            $this->append($step, "$ {$result->command}\n{$result->output}\n");
        }

        if ($results === []) {
            return false;
        }

        $failed = end($results);

        if (! $failed->succeeded()) {
            throw new RuntimeException("Refresh command failed (exit {$failed->exitCode}): {$failed->command}");
        }

        return true;
    }

    /** Extras are rebuilt from scratch; a failed one is recorded on its row and never blocks the restore. */
    private function setUpExtraRepositories(ThreadRestoreStep $step, Thread $thread): bool
    {
        $extras = $thread->repositories()->get()->filter(fn (ThreadRepository $repository): bool => $repository->isExtra());

        if ($extras->isEmpty()) {
            return false;
        }

        foreach ($extras as $repository) {
            $repository->update(['setup_status' => RepositorySetupStatus::Pending, 'setup_error' => null]);
        }

        foreach (app(ExtraRepositorySetup::class)->setUpAll($thread, $extras) as $result) {
            $this->append($step, "{$result->repo}: {$result->status->value}" . ($result->error === null ? '' : " ({$result->error})") . "\n");
        }

        return true;
    }

    private function restoreSessionFiles(ThreadRestoreStep $step, Thread $thread): bool
    {
        $this->sessions->restoreIntoSandbox($thread);
        $this->restoreSharedFiles($step, $thread);

        return true;
    }

    /**
     * Writes the current version of every shared file back into the workspace. The step output lists each file for the
     * environment note. A file that cannot be written is left out and never blocks the restore.
     */
    private function restoreSharedFiles(ThreadRestoreStep $step, Thread $thread): void
    {
        if ($thread->sharesParentSandbox()) {
            return;
        }

        $directory = ($thread->primaryRepository->sandbox_path ?? '/workspace') . '/.yak-artifacts/shared';
        $shell = ThreadShell::for($thread);
        $disk = Storage::disk('artifacts');

        // A collection pulls all of `.yak-artifacts` as one archive under this limit, so half stays free for new captures.
        $room = intdiv((int) config('yak.threads.artifact_pull_max_bytes'), 2);

        // Newest save first: of two tasks with the same file name the newest wins, and it takes the room first.
        $files = Artifact::query()
            ->shared()
            ->whereIn('yak_task_id', $thread->tasks()->withoutGlobalScopes()->select('id'))
            ->with('versions')
            ->get()
            ->sortByDesc(fn (Artifact $file): array => [$file->versions->last()->created_at ?? $file->created_at, $file->id])
            ->uniqueStrict('filename');

        foreach ($files as $file) {
            $name = (string) $file->filename;
            $target = "{$directory}/{$name}";

            try {
                $source = (string) $file->disk_path;

                if (! $disk->exists($source)) {
                    throw new RuntimeException('The file is not on the artifacts disk.');
                }

                $size = $disk->size($source);

                if ($size > $room) {
                    throw new RuntimeException('There is no room for the file under the size limit.');
                }

                $shell->pushFile((string) $thread->sandbox_container, $disk->path($source), $target);
                $room -= $size;
                $this->append($step, "Put back: {$name}\n");
            } catch (SandboxServerUnreachable $unreachable) {
                // Every file would fail now, so the step fails and its next run puts back all of them.
                throw $unreachable;
            } catch (Throwable $exception) {
                Log::warning('A shared file was not put back into the sandbox', ['thread' => $thread->id, 'file' => $name, 'error' => $this->scrub($exception->getMessage())]);
                $this->append($step, "Not put back: {$name}\n");
                // A part of a file would be collected as a new version of it.
                rescue(fn () => $shell->run((string) $thread->sandbox_container, 'rm -f -- ' . escapeshellarg($target)));
            }
        }
    }

    private function prepareEnvironment(ThreadRestoreStep $step, Thread $thread): bool
    {
        if (filled($thread->local_repo_path)) {
            $path = (string) $thread->local_repo_path;
            $workspace = (string) config('yak.sandbox.workspace_path', '/workspace');

            $this->mustRun($step, $thread, ['sh', '-c', SandboxManager::LINK_LOCAL_PATH_SCRIPT, 'sh', $path, $workspace]);
        }

        $steps = $thread->restoreSteps()->get()->keyBy(fn (ThreadRestoreStep $row): string => $row->step->value);
        $refreshOutput = (string) ($steps[RestoreStepName::RunRefreshTriggers->value]->output ?? '');
        preg_match_all('/^\$ (.+)$/m', $refreshOutput, $matches);
        $setupRan = ($steps[RestoreStepName::RunSetupScript->value]->status ?? null) === RestoreStepStatus::Succeeded;

        $sharedOutput = (string) ($steps[RestoreStepName::RestoreSessionFiles->value]->output ?? '');
        preg_match_all('/^Not put back: (.+)$/m', $sharedOutput, $lost);
        $isSharedPutBack = preg_match('/^Put back: /m', $sharedOutput) === 1;

        $sessionId = $thread->activeSession()?->session_id;
        $missingIgnored = $sessionId === null ? [] : app(TouchedIgnoredFiles::class)->missing($thread, $sessionId);

        $this->note->write($thread, [...$this->note->sectionsForRestore($thread, $matches[1], $setupRan, $thread->wip_commit_sha, DatasetAvailability::forThread($thread), $missingIgnored, $isSharedPutBack, $lost[1]), ...$this->note->sectionsForRepositories($thread)]);

        return true;
    }

    /** Git identity comes from the task sandbox helpers, which only know real containers. Credentials are limited to the thread's repositories. */
    private function configureGit(Thread $thread): void
    {
        if (! $this->sandboxes instanceof IncusThreadSandboxManager) {
            return;
        }

        app(SandboxServers::class)->assertReachable($thread->sandboxServer());
        $incus = app(IncusSandboxManager::class);
        $container = $this->sandboxes->containerName($thread);
        $incus->configureGitIdentity($container, CommitAuthor::for($thread));

        if ((int) config('yak.channels.github.installation_id') !== 0) {
            $incus->installGhWrapper($container);
            app(ThreadGitHubCredentials::class)->install($thread);
        }
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function run(ThreadRestoreStep $step, Thread $thread, array $command, array $env = []): ProcessResult
    {
        $result = $this->sandboxes->exec($thread, $command, env: $env);
        $this->append($step, '$ ' . implode(' ', $command) . "\n" . $result->output() . $result->errorOutput() . "\n");

        return $result;
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function mustRun(ThreadRestoreStep $step, Thread $thread, array $command, array $env = []): void
    {
        $result = $this->run($step, $thread, $command, $env);

        if ($result->failed()) {
            throw new RuntimeException("{$command[0]} failed (exit {$result->exitCode()})");
        }
    }

    private function append(ThreadRestoreStep $step, string $text): void
    {
        $step->output = mb_strcut($this->scrub(($step->output ?? '') . $text), 0, self::OUTPUT_LIMIT);
    }

    /** Removes build credential values and URL userinfo before text is stored. */
    private function scrub(string $text): string
    {
        foreach ($this->secrets as $secret) {
            $text = str_replace($secret, '[redacted]', $text);
        }

        return (string) preg_replace('#(://)[^/@\s]+@#', '$1[redacted]@', $text);
    }
}
