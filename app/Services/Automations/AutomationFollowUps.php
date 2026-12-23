<?php

namespace App\Services\Automations;

use App\Enums\AutomationEffectKind;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Models\AutomationFollowUp;
use App\Models\AutomationRun;
use App\Models\Repository;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * One-off runs that a run asked for with `schedule_follow_up`. A follow-up is stored as a row in
 * `automation_follow_ups` (a run row would show on the board before it ran), and `automations:start-follow-ups` turns each
 * due row into an ordinary run, which counts toward the runs a day like any run. Waiting follow-ups are capped by runs per day.
 */
class AutomationFollowUps
{
    public function __construct(private readonly Guardrails $guardrails, private readonly AutomationLedger $ledger, private readonly AutomationRunner $runner) {}

    /**
     * @return string|null a sentence for the agent when the follow-up is refused
     */
    public function schedule(AutomationRun $run, int $inDays, string $why): ?string
    {
        $automation = $run->automation;
        $waiting = AutomationFollowUp::query()->where('automation_id', $automation->id)->whereNull('started_at');
        $dueAt = CarbonImmutable::now()->addDays($inDays);
        $perDay = $this->guardrails->dailyLimit($automation, $run->repository);

        if ((clone $waiting)->count() >= $perDay) {
            return "{$perDay} follow-ups wait for this automation already, which is as many as it may run in a day. Wait until they ran.";
        }

        if ((clone $waiting)->where('repository', $run->repository)->whereDate('due_at', $dueAt->toDateString())->exists()) {
            return 'A follow-up is already planned for ' . $dueAt->toFormattedDateString() . '. Pick another day or leave it.';
        }

        $followUp = AutomationFollowUp::query()->create(['automation_id' => $automation->id, 'automation_run_id' => $run->id, 'repository' => $run->repository, 'why' => $why, 'due_at' => $dueAt]);
        $this->ledger->record($run, AutomationEffectKind::FollowUpScheduled, 'follow_up', (string) $followUp->id, ['due_at' => $dueAt->toIso8601String(), 'why' => $why]);

        return null;
    }

    /**
     * Starts a run for each follow-up that is due.
     *
     * @return int how many started
     */
    public function startDue(): int
    {
        $started = 0;

        foreach (AutomationFollowUp::query()->whereNull('started_at')->where('due_at', '<=', now())->with('automation')->get() as $followUp) {
            $repository = $followUp->repository ?? $followUp->automation->repository ?? Repository::workspace()->slug;

            // A follow-up that cannot run now (the automation is off, busy or out of runs today) waits for a later minute.
            if ($this->runner->skipReason($followUp->automation, AutomationRunReason::Time, $repository) !== null) {
                continue;
            }

            // So does one whose repository Yak has not read on GitHub yet, for a day at most.
            if ($followUp->due_at->greaterThan(now()->subDay()) && $this->runner->waitsForGitHub($followUp->automation, $repository)) {
                continue;
            }

            $claimed = AutomationFollowUp::query()->whereKey($followUp->id)->whereNull('started_at')->update(['started_at' => now()]);

            if ($claimed === 0) {
                continue;
            }

            try {
                $runs = $this->runner->startFor($followUp->automation, AutomationRunReason::Time, "A follow-up that an earlier run asked for. Why: {$followUp->why}", $repository, stepsInBackground: true);
            } catch (Throwable $exception) {
                // Nothing was recorded, so the follow-up waits for a later minute instead of being lost.
                report($exception);
                AutomationFollowUp::query()->whereKey($followUp->id)->update(['started_at' => null]);

                continue;
            }

            // A run the code steps skipped is done, since the steps decided; only a run that could not start waits for a later minute.
            if (collect($runs)->every(fn (AutomationRun $run): bool => $run->state === AutomationRunState::Skipped) && $this->runner->skipReason($followUp->automation->refresh(), AutomationRunReason::Time, $repository) !== null) {
                AutomationFollowUp::query()->whereKey($followUp->id)->update(['started_at' => null]);

                continue;
            }

            $started++;
        }

        return $started;
    }
}
