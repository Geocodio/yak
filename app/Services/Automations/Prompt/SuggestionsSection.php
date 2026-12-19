<?php

namespace App\Services\Automations\Prompt;

use App\Models\AutomationRun;

/**
 * The rule for making suggestions, as a section of the prompt of a run. Empty when there is nothing to say.
 *
 * Owner: ledger
 */
class SuggestionsSection
{
    public function render(AutomationRun $run): string
    {
        return '';
    }
}
