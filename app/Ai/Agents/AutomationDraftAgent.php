<?php

namespace App\Ai\Agents;

use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Reads a sentence about something to keep an eye on and answers with the JSON of a draft automation.
 */
#[Provider('anthropic')]
#[Model('claude-haiku-4-5-20251001')]
class AutomationDraftAgent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return view('prompts.automations.draft')->render();
    }
}
