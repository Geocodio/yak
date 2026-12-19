<?php

namespace App\Services\Automations\Prompt;

use App\Models\AutomationRun;

/**
 * What earlier runs wrote down, as a section of the prompt of a run. Empty when there is nothing to say.
 *
 * Owner: lifecycle
 */
class MemorySection
{
    public function render(AutomationRun $run): string
    {
        return '';
    }
}
