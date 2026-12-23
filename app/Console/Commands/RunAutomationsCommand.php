<?php

namespace App\Console\Commands;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Jobs\Automations\ProceedAutomationRunJob;
use App\Jobs\RunAutomationCheckJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Services\Automations\AutomationOutcomes;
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
    /**
     * Minutes after its job started that a run whose steps never finished counts as lost: the hour a drain may hold the
     * job back (ProceedAutomationRunJob::HOLD_SECONDS), plus the longest the job itself runs.
     */
    private const int LOST_STEPS_MINUTES = 75;

    /** Minutes after which a run whose job never started counts as lost: the day of its retryUntil, plus a margin. */
    private const int QUEUED_STEPS_MINUTES = 24 * 60 + 15;

    /** Minutes that a scheduled run waits while Yak has not read on GitHub who can open its repository. */
    private const int GITHUB_WAIT_MINUTES = 60;

    public function handle(AutomationRunner $runner, AutomationSchedule $schedule, AutomationOutcomes $outcomes): int
    {
        $now = CarbonImmutable::now();
        $due = Automation::query()
            ->where('is_active', true)
            ->whereIn('trigger', [AutomationTrigger::Time->value, AutomationTrigger::Check->value])
            ->where('next_run_at', '<=', $now)
            ->pluck('id');

        foreach ($due as $id) {
            // A missed time does not come back, so it waits a while for the first read of who can open the repository.
            $recentlyDue = Automation::query()->whereKey($id)->where('trigger', AutomationTrigger::Time->value)->where('next_run_at', '>', $now->subMinutes(self::GITHUB_WAIT_MINUTES))->first();

            if ($recentlyDue !== null && $runner->waitsForGitHub($recentlyDue)) {
                continue;
            }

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

        // A run waits without a thread only while its steps wait in or run in a queued job. One still waiting long after
        // lost its job (a killed worker, a lost queue), and would block the next run until the queue gave up on it. A
        // job still in its queue is left alone: a card on many repositories queues its scripts behind each other.
        AutomationRun::query()->with('automation')->where('state', AutomationRunState::Waiting)->whereNull('thread_id')
            ->where('started_at', '<', $now->subMinutes(self::LOST_STEPS_MINUTES))
            ->each(function (AutomationRun $run) use ($now, $outcomes): void {
                $jobStartedAt = ProceedAutomationRunJob::startedAt($run->id);
                $isLost = $jobStartedAt === null
                    ? $run->started_at < $now->subMinutes(self::QUEUED_STEPS_MINUTES)
                    : $jobStartedAt < $now->subMinutes(self::LOST_STEPS_MINUTES)->getTimestamp();

                if ($isLost) {
                    $outcomes->failed($run, 'The steps before the agent did not finish.');
                }
            });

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
