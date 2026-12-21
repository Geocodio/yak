<?php

namespace App\Jobs\Threads;

use App\Enums\RunnerState;
use App\Exceptions\ThreadActionRefused;
use App\Models\ActionRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\TaskLogger;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\Holds\SettingsStopInspector;
use App\Services\Threads\ThreadActions;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadTasks;
use Throwable;

/**
 * "Accept change": makes the changed settings file the one the sandbox's sessions compare against, for this session
 * only, and lets the thread go on in the same Claude session. Nothing is committed, open held steps stay open, and a
 * later change stops the thread again.
 */
class AcceptThreadSettingsJob extends ThreadActionJob
{
    public function __construct(int $actionRunId, public readonly int $threadId, public readonly int $userId, public readonly string $hash)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'The change could not be accepted. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($this->threadId);
        $user = User::query()->find($this->userId);

        if ($thread->sharesParentSandbox() || SettingsBaseline::owner($thread)->id !== $thread->id || $user === null || ! HoldAnswerers::canAnswer($thread, $user)) {
            throw new ThreadActionRefused('settings_accept_refused', 'You cannot accept the settings of this thread.', [], 403);
        }

        $stop = $thread->settings_stop;

        if ($stop === null || SettingsBaseline::stopHash($stop) !== $this->hash) {
            throw new ThreadActionRefused('settings_changed_again', 'The settings changed again. Check the new change.', [], 409);
        }

        if (! SettingsBaseline::isProjectFile($stop['file'])) {
            throw new ThreadActionRefused('settings_other_file', 'Only a change to .claude/settings.json can be accepted.', [], 422);
        }

        if (SettingsBaseline::turnsAutoModeOff($stop['content'])) {
            throw new ThreadActionRefused('settings_turn_auto_mode_off', 'This change turns auto mode off, so it cannot be accepted.', [], 422);
        }

        $run->heartbeat('Checking the branch on GitHub');
        $baseline = app(SettingsBaseline::class);

        try {
            $branchChangesFile = $baseline->branchChangesFile($thread, $baseline->defaultBranchFile($thread)['content']);
        } catch (Throwable) {
            throw new ThreadActionRefused('settings_branch_unknown', 'Couldn’t check the branch on GitHub. Nothing was changed.', [], 503);
        }

        if ($branchChangesFile) {
            rescue(fn () => app(SettingsStopInspector::class)->inspect($thread));

            throw new ThreadActionRefused('settings_branch_changes_file', 'This branch commits a change to .claude/settings.json, so it cannot be accepted.', [], 422);
        }

        // A reset may have ended the stop while GitHub answered.
        if (SettingsBaseline::stopHash($thread->refresh()->settings_stop) !== $this->hash) {
            throw new ThreadActionRefused('settings_changed_again', 'The settings changed again. Check the new change.', [], 409);
        }

        $threads = collect([$thread])->concat(Thread::query()->withoutGlobalScopes()->where('parent_thread_id', $thread->id)->get()->filter(fn (Thread $child): bool => $child->sharesParentSandbox()));
        $rules = SettingsBaseline::addedAllowRules(SettingsBaseline::comparedContent($thread), $stop['content']);

        // The same Claude session goes on: its runner stopped, so the next turn starts one that resumes it against the
        // accepted file.
        $thread->forceFill(['settings_accepted' => ['project' => $this->hash, 'content' => $stop['content']]])->save();
        Thread::query()->withoutGlobalScopes()->whereIn('id', $threads->pluck('id'))->update(['settings_changed_at' => null, 'settings_stop' => null]);

        foreach ($threads as $member) {
            if ($member->refresh()->runner_state !== RunnerState::None) {
                rescue(fn () => app(ThreadCommands::class)->kill($member));
            }

            app(ThreadActions::class)->record($member, 'settings.accepted', $user, ['isAlwaysShown' => true, 'text' => $rules === [] ? null : implode(', ', $rules)]);
        }

        $head = ThreadTasks::head($thread);

        if ($head !== null) {
            TaskLogger::info($head, "Settings change accepted by {$user->name}");
        }
    }
}
