<?php

namespace App\Ai\Agents;

use App\Facades\Prompts;
use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Decides whether a `/yak` message on a pull request clearly and explicitly asks
 * for a code change (`change`) or should only be answered (`answer`). The prompt
 * asks for a single bare word; YakChangeDecision handles normalisation and the
 * fallback.
 */
#[Provider('anthropic')]
#[Model('claude-haiku-4-5-20251001')]
class YakRequestIntent implements Agent
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return Prompts::render('agents-yak-request-intent');
    }
}
