<?php

namespace App\Console\Commands;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Jobs\RunAutomationCheckJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('yak:run-automations')]
#[Description('Start the automations whose time has come and read the numbers of the checks that are due')]
class RunAutomationsCommand extends Command
{
    public function handle(AutomationRunner $runner, AutomationSchedule $schedule): int
    {
        $now = CarbonImmutable::now();
        $due = Automation::query()
            ->where('is_active', true)
            ->whereIn('trigger', [AutomationTrigger::Time->value, AutomationTrigger::Check->value])
            ->where('next_run_at', '<=', $now)
            ->pluck('id');

        foreach ($due as $id) {
            $automation = $this->claim($id, $now, $schedule);

            if ($automation === null) {
                continue;
            }

            if ($automation->trigger === AutomationTrigger::Check) {
                RunAutomationCheckJob::dispatch($automation->id);
            } else {
                $runner->startFor($automation, AutomationRunReason::Time, stepsInBackground: true);
            }
        }

        AutomationRun::query()->where('state', AutomationRunState::Quiet)->whereNull('thread_id')->where('created_at', '<', $now->subDays(30))->delete();

        return self::SUCCESS;
    }

    /**
     * Saves the next time before the run starts, so that a second command at the same moment finds nothing due.
     */
    private function claim(int $id, CarbonImmutable $now, AutomationSchedule $schedule): ?Automation
    {
        return DB::transaction(function () use ($id, $now, $schedule): ?Automation {
            $automation = Automation::query()->lockForUpdate()->find($id);

            if ($automation === null || ! $automation->is_active || $automation->next_run_at === null || $automation->next_run_at->greaterThan($now)) {
                return null;
            }

            $automation->forceFill(['next_run_at' => $automation->trigger === AutomationTrigger::Check
                ? $now->addMinutes((int) ($automation->check['everyMinutes'] ?? 60))
                : $schedule->next($automation, $now)])->save();

            return $automation;
        });
    }
}
