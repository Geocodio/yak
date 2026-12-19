<?php

namespace App\Jobs\Automations;

use App\Jobs\Threads\ThreadActionJob;
use App\Models\ActionRun;
use App\Models\AutomationEffect;
use App\Models\User;
use App\Services\Automations\AutomationLedger;

/**
 * Takes back one effect of an automation run: closes the thread, closes the open pull request or removes the label.
 */
class UndoAutomationEffectJob extends ThreadActionJob
{
    public function __construct(int $actionRunId, public readonly int $effectId, public readonly int $userId)
    {
        parent::__construct($actionRunId);
    }

    protected function failureMessage(): string
    {
        return 'Yak could not undo this. Try again in a moment.';
    }

    protected function perform(ActionRun $run): void
    {
        $run->heartbeat('Undoing');

        app(AutomationLedger::class)->undo(AutomationEffect::query()->findOrFail($this->effectId), User::query()->findOrFail($this->userId));
    }
}
