<?php

namespace App\Services\Automations\Prompt;

use App\Models\AutomationRun;
use App\Services\Automations\AutomationSuggestions;

/**
 * The rule for making suggestions, as a section of the prompt of a run. Empty when there is nothing to say.
 *
 * Owner: ledger
 */
class SuggestionsSection
{
    /**
     * Appended to a refusal of a guardrail, so the run knows it may ask for a change instead of working around the limit.
     */
    public const string REFUSAL_HINT = 'If a higher limit or another setting would let you do this, call suggest_change. A person decides.';

    public function __construct(private readonly AutomationSuggestions $suggestions) {}

    public function render(AutomationRun $run): string
    {
        // A draft that a person only tries has nobody to answer a suggestion yet.
        if ($run->automation->is_draft) {
            return '';
        }

        $open = $run->automation->suggestions()->where('state', 'open')->pluck('setting')->all();
        $lines = [
            '## Suggesting changes to this automation',
            '',
            'You may suggest a change to your own settings with the tool suggest_change when you saw that it would help: a limit that stopped you, a start mode, the repositories, a write tool, the schedule or the event trigger. Give the reason and what you saw. Nothing changes until a person accepts it, and you never get access through a suggestion.',
            'Settings you may suggest: ' . implode(', ', $this->suggestions->settings()) . '.',
        ];

        if ($open !== []) {
            $lines[] = 'Waiting for a person already, do not suggest these again: ' . implode(', ', $open) . '.';
        }

        return implode("\n", $lines);
    }
}
