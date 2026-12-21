<?php

namespace App\Jobs\Threads;

use App\Enums\RunnerState;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\ResearchChildRunner;
use App\Services\TaskLogger;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\Holds\SettingsStopInspector;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTasks;
use Illuminate\Support\Collection;
use Throwable;

/**
 * "Reset settings": takes the settings baseline again from the default branch and puts the checkout's settings files
 * back to it, then lets the thread run again in a fresh session. A branch that commits its own settings file is left
 * as it is and stays stopped: a restored file could be committed later and undo the branch's change.
 */
class ResetThreadSettingsJob extends ThreadActionJob
{
    /**
     * Arguments: `write` (the content on stdin) or `remove`, the checkouts, `--`, the user settings files. A worktree of a
     * sub-thread is read-only and may be gone.
     */
    public const RESTORE_SCRIPT = <<<'SH'
        set -e
        mode="$1"; shift
        content="$(mktemp)"
        if [ "$mode" = write ]; then cat > "$content"; fi
        while [ "$1" != -- ]; do
          checkout="$1"; shift
          if [ ! -d "$checkout" ]; then continue; fi
          chmod u+w "$checkout"
          mkdir -p "$checkout/.claude"
          chmod -R u+w "$checkout/.claude"
          rm -f "$checkout/.claude/settings.json" "$checkout/.claude/settings.local.json"
          if [ "$mode" = write ]; then cat "$content" > "$checkout/.claude/settings.json"; fi
        done
        shift
        for file in "$@"; do rm -f "$file"; done
        rm -f "$content"
        SH;

    /** The heartbeat of each of the three steps the stop card ticks off, in order. */
    public const STEP_RESTORE = 'Restoring the settings file';

    public const STEP_HOLDS = 'Ending the held steps';

    public const STEP_SESSION = 'Starting a fresh session';

    public function __construct(int $actionRunId, public readonly int $threadId, public readonly int $userId)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'The settings could not be reset. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $user = User::query()->find($this->userId);

        // The reset changes the sandbox and every thread in it, so it runs only from the owner, for a person who may
        // still answer its held steps.
        if ($thread->sharesParentSandbox() || SettingsBaseline::owner($thread)->id !== $thread->id || $user === null || ! HoldAnswerers::canAnswer($thread, $user)) {
            throw new ThreadActionRefused('settings_reset_refused', 'You cannot reset the settings of this thread.', [], 403);
        }

        $baseline = app(SettingsBaseline::class);
        $sharing = Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $thread->id)->get()->filter(fn (Thread $child): bool => $child->sharesParentSandbox())->values();
        $threads = collect([$thread])->concat($sharing);

        $run->heartbeat(self::STEP_RESTORE);
        $file = $baseline->defaultBranchFile($thread);

        try {
            $branchChangesFile = $baseline->branchChangesFile($thread, $file);
        } catch (Throwable) {
            // Unknown is not "not pushed": nothing changes and the thread stays stopped.
            throw new ThreadActionRefused('settings_branch_unknown', 'Couldn’t check the branch on GitHub. Nothing was changed.', [], 503);
        }

        if ($branchChangesFile) {
            // The card names the commit from now on and offers no reset.
            rescue(fn () => app(SettingsStopInspector::class)->inspect($thread));

            throw new ThreadActionRefused('settings_branch_changes_file', 'This branch changes .claude/settings.json. Merge or drop that change first.', [], 422);
        }

        if ($thread->sandbox_container !== null) {
            // Waking the sandbox can take long: the run counts as silent from here.
            $run->heartbeat(self::STEP_RESTORE);
            $this->restoreFiles($thread, $threads, $file['content']);
        }

        $baseline->store($thread, $file);

        $run->heartbeat(self::STEP_HOLDS);

        foreach ($threads as $member) {
            app(StepHolds::class)->endFor($member, endsUnsent: true);
        }

        // A fresh session for every thread in the sandbox: nothing from a session that saw the changed file carries over.
        $run->heartbeat(self::STEP_SESSION);

        foreach ($threads as $member) {
            $member->refresh()->forceFill(['fresh_session_pending' => true])->save();

            if ($member->runner_state !== RunnerState::None) {
                rescue(fn () => app(ThreadCommands::class)->kill($member));
            }
        }

        Thread::query()->withoutGlobalScopes()->whereIn('id', $threads->pluck('id'))->update(['settings_changed_at' => null, 'settings_stop' => null]);

        foreach ($threads as $member) {
            app(ThreadActions::class)->record($member, 'settings.reset', $user, ['isAlwaysShown' => true]);
        }

        // The held steps ended without an answer, so what waited behind them goes on now.
        foreach ($threads as $member) {
            app(QueuedMessageRunner::class)->startNext($member);
        }

        $head = ThreadTasks::head($thread);

        if ($head !== null) {
            TaskLogger::info($head, "Settings reset by {$user->name}");
        }
    }

    /**
     * @param  Collection<int, Thread>  $threads  every thread in the owner's sandbox
     */
    private function restoreFiles(Thread $owner, Collection $threads, ?string $content): void
    {
        $wake = app(ThreadSandbox::class)->ensureAwake($owner);

        if (! $wake->ready) {
            throw new ThreadActionRefused('settings_sandbox_asleep', 'The sandbox is starting. Try again in a moment.', [], 409);
        }

        // A runner that is still up would report the files put back as one more change, after the stop is cleared.
        foreach ($threads as $member) {
            if ($member->runner_state !== RunnerState::None) {
                rescue(fn () => app(ThreadCommands::class)->kill($member));
            }
        }

        // A research sub-thread on the same repository reads the file of its own read-only worktree.
        $checkouts = $threads->map(fn (Thread $member): ?string => match (true) {
            $member->id === $owner->id => ThreadCommands::WORKING_DIRECTORY,
            $member->repo === $owner->repo => ResearchChildRunner::worktreePath($member),
            default => null,
        })->filter()->values()->all();
        $configFiles = array_values(array_unique($threads->map(fn (Thread $member): string => rtrim($member->claude_config_dir, '/') . '/settings.json')->all()));
        // Yak writes no user settings file, so any copy goes; the local file is never committed, so it goes too. The
        // managed settings belong to root.
        $script = self::RESTORE_SCRIPT . '; sudo -n rm -rf ' . implode(' ', SettingsBaseline::MANAGED_FILES);
        $result = app(SandboxManager::class)->exec($owner, ['sh', '-c', $script, 'sh', $content === null ? 'remove' : 'write', ...$checkouts, '--', ...$configFiles], $content, timeout: 30);

        if ($result->failed()) {
            throw new ThreadActionRefused('settings_restore_failed', 'The settings files could not be put back. Try again.', [], 422);
        }
    }
}
