<?php

namespace App\Console\Commands;

use App\Enums\AutomationRunState;
use App\Models\AutomationRun;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\AutomationRunner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('automations:sweep-questions')]
#[Description('Nudge the runs of automations that wait too long for an answer')]
/**
 * Owner: lifecycle
 */
class SweepAutomationQuestionsCommand extends Command
{
    public function handle(AutomationRunner $runner, AutomationOutcomes $outcomes): int
    {
        $asking = AutomationRun::query()->with(['thread', 'automation'])->where('state', AutomationRunState::Running)->whereNotNull('asked_at')->get();

        foreach ($asking as $run) {
            if ($run->thread === null || ! $run->thread->isOpen()) {
                $outcomes->closedWithoutAnswer($run);
            } elseif ($run->asked_at?->lte(now()->subDays(AutomationRunner::ASKED_BLOCKS_DAYS))) {
                $runner->nudge($run, 'No answer came in 7 days. Take the sensible choice, write down in your notes what you chose and why, and finish the run with `finish_run`.');
            }
        }

        return self::SUCCESS;
    }
}
