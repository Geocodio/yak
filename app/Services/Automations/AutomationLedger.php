<?php

namespace App\Services\Automations;

use App\Enums\AutomationEffectKind;
use App\Models\AutomationEffect;
use App\Models\AutomationRun;

/**
 * The ledger of what runs did outside themselves. Owner of undo: ledger.
 */
class AutomationLedger
{
    /**
     * Writes one effect of a run.
     *
     * @param  string  $subjectType  what was touched, such as thread, pull_request, connection or memory
     * @param  string  $subjectRef  how to find it: a public id, a URL or a name
     * @param  array<string, mixed>  $detail  what a person needs to read about it; never a secret
     */
    public function record(AutomationRun $run, AutomationEffectKind $kind, string $subjectType, string $subjectRef, array $detail = [], bool $canUndo = false): AutomationEffect
    {
        return AutomationEffect::query()->create([
            'automation_id' => $run->automation_id,
            'automation_run_id' => $run->id,
            'kind' => $kind,
            'subject_type' => $subjectType,
            'subject_ref' => $subjectRef,
            'detail' => $detail,
            'can_undo' => $canUndo,
        ]);
    }
}
