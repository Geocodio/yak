<?php

namespace App\Jobs\Threads;

use App\Enums\RunnerState;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\TaskLogger;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\Holds\SettingsStopInspector;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTasks;
use Throwable;

/**
 * "Reset settings": takes the settings baseline again from the default branch and puts the checkout's settings files
 * back to it, then lets the thread run again in a fresh session. A branch that commits its own settings file is left
 * as it is and stays stopped: a restored file could be committed later and undo the branch's change.
 */
class ResetThreadSettingsJob extends ThreadActionJob
{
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
            $branchChangesFile = $baseline->branchChangesFile($thread, $file['content']);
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
            $this->restoreFiles($thread, array_values($threads->map(fn (Thread $member): string => $member->claude_config_dir)->all()), $file['content']);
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

        $head = ThreadTasks::head($thread);

        if ($head !== null) {
            TaskLogger::info($head, "Settings reset by {$user->name}");
        }
    }

    /**
     * @param  list<string>  $configDirectories
     */
    private function restoreFiles(Thread $owner, array $configDirectories, ?string $content): void
    {
        $wake = app(ThreadSandbox::class)->ensureAwake($owner);

        if (! $wake->ready) {
            throw new ThreadActionRefused('settings_sandbox_asleep', 'The sandbox is starting. Try again in a moment.', [], 409);
        }

        $directory = ThreadCommands::WORKING_DIRECTORY . '/.claude';
        $configFiles = array_values(array_unique(array_map(fn (string $directory): string => rtrim($directory, '/') . '/settings.json', $configDirectories)));
        // Yak writes no user settings file, so any copy goes; the local file is never committed, so it goes too.
        $script = 'set -e; mkdir -p "$1"; if [ "$2" = write ]; then cat > "$1/settings.json"; else rm -f "$1/settings.json"; fi; rm -f "$1/settings.local.json"; shift 2; for f in "$@"; do rm -f "$f"; done';
        $result = app(SandboxManager::class)->exec($owner, ['sh', '-c', $script, 'sh', $directory, $content === null ? 'remove' : 'write', ...$configFiles], $content, timeout: 30);

        if ($result->failed()) {
            throw new ThreadActionRefused('settings_restore_failed', 'The settings files could not be put back. Try again.', [], 422);
        }
    }
}
