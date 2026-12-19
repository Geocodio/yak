<?php

namespace App\Services\Automations\Prompt;

use App\Models\AutomationRun;

/**
 * The rules for starting threads, as a section of the prompt of a run. Empty when there is nothing to say.
 *
 * Owner: handoff
 */
class HandOffSection
{
    public function render(AutomationRun $run): string
    {
        return '';
    }
}
