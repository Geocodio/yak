<?php

namespace App\Jobs\Threads;

use App\Enums\RunnerState;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\TaskLogger;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\Holds\StepHolds;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTasks;

/**
 * "Reset settings": takes the settings baseline again from the default branch and puts the checkout's settings files
 * back to it, then lets the thread run again in a fresh session. A branch that commits its own settings file is left
 * as it is and stays stopped: a restored file could be committed later and undo the branch's change.
 */
class ResetThreadSettingsJob extends ThreadActionJob
{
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
        $owner = SettingsBaseline::owner($thread);
        $baseline = app(SettingsBaseline::class);

        $run->heartbeat('Reading the settings from GitHub');
        $file = $baseline->defaultBranchFile($owner);

        if ($baseline->branchChangesFile($thread, $file['content'])) {
            $line = ['cause' => 'this branch changes .claude/settings.json', 'setting' => 'This branch changes .claude/settings.json', 'blocked' => true];
            rescue(fn () => app(ThreadEventPublisher::class)->append($thread->id, 'auto_mode.off', $line));

            throw new ThreadActionRefused('settings_branch_changes_file', 'This branch changes .claude/settings.json. Merge or drop that change first.', [], 422);
        }

        if ($owner->sandbox_container !== null) {
            $run->heartbeat('Putting the settings files back');
            $this->restoreFiles($thread, $owner, $file['content']);
        }

        $baseline->store($owner, $file);

        foreach (array_unique([$thread->id, $owner->id]) as $id) {
            Thread::query()->withoutGlobalScopes()->whereKey($id)->update(['settings_changed_at' => null]);
        }

        // A fresh session: nothing from the session that saw the changed file carries over.
        $thread->refresh()->forceFill(['fresh_session_pending' => true])->save();
        app(StepHolds::class)->endFor($thread, endsUnsent: true);

        if ($thread->runner_state !== RunnerState::None) {
            rescue(fn () => app(ThreadCommands::class)->kill($thread));
        }

        $head = ThreadTasks::head($thread);
        $name = User::query()->find($this->userId)->name ?? 'someone';

        if ($head !== null) {
            TaskLogger::info($head, "Settings reset by {$name}");
        }
    }

    private function restoreFiles(Thread $thread, Thread $owner, ?string $content): void
    {
        $wake = app(ThreadSandbox::class)->ensureAwake($owner);

        if (! $wake->ready) {
            throw new ThreadActionRefused('settings_sandbox_asleep', 'The sandbox is starting. Try again in a moment.', [], 409);
        }

        $directory = ThreadCommands::WORKING_DIRECTORY . '/.claude';
        $configFiles = array_values(array_unique([rtrim($thread->claude_config_dir, '/') . '/settings.json', rtrim($owner->claude_config_dir, '/') . '/settings.json']));
        // Yak writes no user settings file, so any copy goes; the local file is never committed, so it goes too.
        $script = 'set -e; mkdir -p "$1"; if [ "$2" = write ]; then cat > "$1/settings.json"; else rm -f "$1/settings.json"; fi; rm -f "$1/settings.local.json"; shift 2; for f in "$@"; do rm -f "$f"; done';
        $result = app(SandboxManager::class)->exec($owner, ['sh', '-c', $script, 'sh', $directory, $content === null ? 'remove' : 'write', ...$configFiles], $content, timeout: 30);

        if ($result->failed()) {
            throw new ThreadActionRefused('settings_restore_failed', 'The settings files could not be put back. Try again.', [], 422);
        }
    }
}
