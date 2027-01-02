<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Enums\TurnState;
use App\Exceptions\SandboxServerUnreachable;
use App\Jobs\CreatePullRequestJob;
use App\Models\Artifact;
use App\Models\ArtifactVersion;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\ArtifactPersister;
use App\Services\SandboxArtifactCollector;
use App\Services\Threads\Notes\NoteAnchors;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Moves what Claude recorded into `.yak-artifacts/` during a turn from the
 * thread's sandbox onto the thread's task, where the pull request body and
 * the render jobs already look for it. Everything but `shared/` is removed from the
 * sandbox once persisted, so each turn only collects its own recording; shared files stay
 * and are collected again each turn, which changes nothing unless their content did.
 */
class ThreadArtifacts
{
    /** Roles that make up one recording; a newer recording archives what it shows and replaces all of them. */
    private const array RECORDING_ROLES = ['script', 'manifest', 'shot', 'still', 'voiceover', 'screenshot'];

    public function collect(Thread $thread, ?TaskRun $run = null): void
    {
        if ($thread->sharesParentSandbox()) {
            return;
        }

        $task = $thread->pullRequestTask();

        if ($task === null) {
            return;
        }

        $workspacePath = $thread->primaryRepository->sandbox_path ?? '/workspace';
        $container = (string) $thread->sandbox_container;
        $shell = ThreadShell::for($thread);

        $artifacts = SandboxArtifactCollector::exclusive($task, function () use ($thread, $task, $shell, $container, $workspacePath, $run): ?array {
            $parts = $this->partsToDrop($thread, $task, $run);

            // Clips are large, and a person who pressed Stop waits for this copy, so what is dropped stays in the sandbox.
            if ($parts !== []) {
                $shell->run($container, 'cd ' . escapeshellarg("{$workspacePath}/.yak-artifacts") . ' && rm -rf -- ' . implode(' ', $parts));
            }

            // The connection to another server can be cut, and {@see TurnFiles} tries again before the sandbox goes.
            SandboxArtifactCollector::collect($shell, $container, $task, $workspacePath, isStrict: $thread->sandboxServer() !== SandboxReference::LOCAL);

            $collected = Storage::disk('artifacts')->path("{$task->id}/.yak-artifacts");

            if (! is_dir($collected)) {
                return null;
            }

            $hasOnlyScreenshots = $this->dropFootage($collected, $parts);
            $this->dropSupersededRecording($thread, $task, $collected, $hasOnlyScreenshots);
            $artifacts = ArtifactPersister::persist($task, $run);

            // The manifest only carried the captions; a stored one reads as footage that waits for its render.
            if ($hasOnlyScreenshots) {
                $this->delete($task, ['manifest']);
            }

            $this->anchorSharedFiles($thread, $artifacts);

            // `shared/` stays so Claude can open and edit its own files next turn; every other capture folder is cleared.
            $shell->run($container, 'find ' . escapeshellarg("{$workspacePath}/.yak-artifacts") . ' -mindepth 1 -maxdepth 1 ! -name shared -exec rm -rf {} +');

            return $artifacts;
        });

        if ($artifacts === null) {
            return;
        }

        // A PR that is already open gets the new screenshots in its body; the render job updates the video itself.
        if ($task->pr_url !== null && collect($artifacts)->contains('role', 'screenshot')) {
            CreatePullRequestJob::dispatch($task, refreshOnly: true);
        }
    }

    /**
     * Mid-turn, pulls the named files from `shared/` so a live question can show them. Each file is pulled on its own,
     * so a missing or oversized one only leaves that file out; a recording in progress stays for the turn-end collection.
     * It shares the per-task collection lock, because both use the task's local `.yak-artifacts` folder.
     *
     * @param  list<string>  $names  Plain file names inside `shared/`.
     * @param  TaskRun|null  $run  The running turn the files belong to; a new file or version remembers it.
     */
    public function collectShared(Thread $thread, array $names, ?TaskRun $run = null, int $waitSeconds = 30): void
    {
        $names = array_values(array_filter($names, fn (string $name): bool => preg_match('/^[A-Za-z0-9_][A-Za-z0-9._ -]*$/', $name) === 1));
        $task = $thread->sharesParentSandbox() ? null : $thread->pullRequestTask();

        if ($names === [] || $task === null) {
            return;
        }

        $workspacePath = $thread->primaryRepository->sandbox_path ?? '/workspace';
        $container = (string) $thread->sandbox_container;
        $shell = ThreadShell::for($thread);
        $localDir = Storage::disk('artifacts')->path("{$task->id}/.yak-artifacts");

        SandboxArtifactCollector::exclusive($task, function () use ($thread, $task, $shell, $container, $workspacePath, $localDir, $names, $run): void {
            File::deleteDirectory($localDir);
            File::ensureDirectoryExists("{$localDir}/shared");

            foreach ($names as $name) {
                try {
                    $shell->pullFile($container, "{$workspacePath}/.yak-artifacts/shared/{$name}", "{$localDir}/shared/{$name}");
                } catch (SandboxServerUnreachable $unreachable) {
                    throw $unreachable;
                } catch (RuntimeException) {
                    File::delete("{$localDir}/shared/{$name}");
                }
            }

            $this->anchorSharedFiles($thread, ArtifactPersister::persist($task, $run));
        }, $waitSeconds);
    }

    /**
     * "Record walkthrough & open PR" opens the pull request once its turn has completed and the recording is collected.
     */
    public function openPullRequestIfRequested(Thread $thread, TaskRun $run): void
    {
        $isRequested = ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('intent', 'record_walkthrough_and_open_pr')
            ->exists();
        $task = $thread->pullRequestTask();
        $branch = $task->branch_name ?? $thread->branch;

        if (! $isRequested || $task === null || blank($branch) || $task->pr_url !== null) {
            return;
        }

        // A recording whose checks still fail leaves the pull request closed; it marks the run and writes nothing the finisher reads.
        if (app(WalkthroughTurn::class)->markChecksFailed($run)) {
            return;
        }

        if ($task->branch_name === null) {
            $task->update(['branch_name' => $branch]);
        }

        CreatePullRequestJob::dispatch($task);
    }

    /**
     * A turn's shared files sit in the conversation after the last event the thread had when they were collected.
     *
     * @param  array<int, Artifact>  $artifacts
     */
    private function anchorSharedFiles(Thread $thread, array $artifacts): void
    {
        $shared = array_filter($artifacts, fn (Artifact $artifact): bool => $artifact->role === Artifact::SHARED_ROLE);
        $sequence = ThreadEvent::query()->where('thread_id', $thread->id)->max('sequence');

        foreach ($shared as $artifact) {
            $artifact->update(['anchor_sequence' => $sequence]);
        }

        // A re-saved file keeps its first card; the version recorded by this collection sits at the same point.
        $newVersions = ArtifactVersion::query()
            ->whereNull('anchor_sequence')
            ->whereIn('artifact_id', Artifact::query()->shared()->whereIn('yak_task_id', $thread->tasks()->select('id'))->select('id'))
            ->update(['anchor_sequence' => $sequence]);

        // A note that cannot be moved stays where it was; it never fails a collection.
        try {
            app(NoteAnchors::class)->refreshSharedFiles($thread);
        } catch (Throwable $exception) {
            report($exception);
        }

        // Files of a turn are copied after the event that ended it, so open pages need an event of their own.
        if ($shared !== [] || $newVersions > 0) {
            ThreadShowChanged::publish($thread->id);
        }
    }

    /**
     * What a recording leaves out of its collection. One whose filming was skipped, or that was stopped halfway, leaves
     * no video behind. Its screenshots stay with their captions, except when it starts again later or when a finished
     * walkthrough from before would make way for a half-done one.
     *
     * @return list<string> names inside `.yak-artifacts`; empty when the recording is kept whole
     */
    private function partsToDrop(Thread $thread, YakTask $task, ?TaskRun $run): array
    {
        // The filming may have been skipped after this copy of the thread was read.
        $thread->refresh();
        $isInterrupted = $run?->turn_state === TurnState::Interrupted;

        if (! app(WalkthroughTurn::class)->isRecordingTurn($run) || (! $isInterrupted && $thread->walkthrough_filming_skipped_at === null)) {
            return [];
        }

        $startsAgain = $isInterrupted && $thread->walkthrough_requested_at !== null;
        $hasEarlierWalkthrough = $isInterrupted && $task->artifacts()->whereIn('role', ['cut', 'script', 'screenshot'])->exists();

        return ['script.json', 'shots', 'stills', 'vo', ...($startsAgain || $hasEarlierWalkthrough ? ['screenshots'] : [])];
    }

    /**
     * Drops the parts here too, in case the sandbox still had them. Returns whether screenshots are what is left.
     *
     * @param  list<string>  $parts
     */
    private function dropFootage(string $collected, array $parts): bool
    {
        if ($parts === []) {
            return false;
        }

        $manifestPath = "{$collected}/manifest.json";
        $manifest = File::exists($manifestPath) ? json_decode(File::get($manifestPath), true) : null;

        File::delete($manifestPath);

        foreach ($parts as $part) {
            File::isDirectory("{$collected}/{$part}") ? File::deleteDirectory("{$collected}/{$part}") : File::delete("{$collected}/{$part}");
        }

        if (! File::isDirectory("{$collected}/screenshots") || File::files("{$collected}/screenshots") === []) {
            return false;
        }

        // Without its version the manifest starts no render.
        File::put($manifestPath, (string) json_encode(['screenshots' => is_array($manifest) ? $manifest['screenshots'] ?? [] : []]));

        return true;
    }

    private function dropSupersededRecording(Thread $thread, YakTask $task, string $collected, bool $hasOnlyScreenshots): void
    {
        if (! $hasOnlyScreenshots && ! File::exists("{$collected}/script.json")) {
            return;
        }

        $walkthroughs = app(ThreadWalkthroughs::class);
        // A video that can still come belongs to the walkthrough before this one, so its footage waits for the render.
        $hasUnrenderedFootage = $hasOnlyScreenshots && $walkthroughs->hasUnrenderedFootage($task);
        $walkthroughs->beginRecording($thread, $task, keepsFootage: $hasUnrenderedFootage);

        if (! $hasOnlyScreenshots) {
            $this->delete($task, [...self::RECORDING_ROLES, ...array_values(ThreadWalkthroughs::WAITING_ROLES)]);

            return;
        }

        $this->delete($task, self::RECORDING_ROLES);
        // No render comes to replace the earlier video, which plays on from its archived copy. A running render writes to the same files.
        $this->delete($task, ThreadWalkthroughs::RENDERED_ROLES, keepsFiles: $hasUnrenderedFootage);
    }

    /**
     * @param  list<string>  $roles
     */
    private function delete(YakTask $task, array $roles, bool $keepsFiles = false): void
    {
        foreach ($task->artifacts()->whereIn('role', $roles)->get() as $artifact) {
            if (! $keepsFiles) {
                Storage::disk('artifacts')->delete((string) $artifact->disk_path);
            }

            $artifact->delete();
        }
    }
}
