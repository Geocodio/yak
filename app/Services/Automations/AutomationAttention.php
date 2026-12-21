<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Models\User;

/**
 * Whether anybody looks at what an automation does. A person looking at the thread of a run or of a thread it started,
 * replying there, or editing the card or its memory counts as a look. A nightly command pauses what nobody looked at.
 */
class AutomationAttention
{
    public function __construct(private readonly Guardrails $guardrails, private readonly AutomationOutcomes $outcomes) {}

    public function attended(Automation $automation): void
    {
        $automation->forceFill(['last_attended_at' => now()])->saveQuietly();
    }

    /**
     * A logged-in person opened or answered a thread. Only the threads of runs count.
     */
    public function attendedThread(User $person, Thread $thread): void
    {
        $root = $thread->rootThread();
        $runId = $root->automation_run_id ?? $root->started_by_run_id ?? $thread->started_by_run_id;

        if ($runId === null) {
            return;
        }

        $automationId = AutomationRun::query()->whereKey($runId)->value('automation_id');

        if ($automationId !== null) {
            Automation::query()->whereKey($automationId)->update(['last_attended_at' => now()]);
        }
    }

    /**
     * Pauses the active automations whose last look is past their limit. One that was never looked at starts its
     * clock here, so what existed before attention was tracked gets the whole time first.
     *
     * @return int how many were paused
     */
    public function pauseUnattended(): int
    {
        $paused = 0;

        // A built-in works for the team from Yak's own triggers; its threads never count as a look, so it never pauses for this.
        foreach (Automation::query()->where('is_active', true)->whereNull('built_in')->get() as $automation) {
            if ($automation->last_attended_at === null) {
                $this->attended($automation);

                continue;
            }

            $days = (int) $this->guardrails->for($automation)['attention_days'];

            if ($automation->last_attended_at->lessThan(now()->subDays($days))) {
                $this->outcomes->pause($automation, "Nobody looked at its work for {$days} days.");
                $paused++;
            }
        }

        return $paused;
    }
}
