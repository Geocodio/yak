<?php

namespace App\Enums;

enum StepHoldAnswer: string
{
    case AllowOnce = 'allow_once';
    case AllowSimilar = 'allow_similar';
    case DontAllow = 'dont_allow';
    case Replied = 'replied';
    /** A step nobody could allow (a deny rule): recorded closed when it is held, shown for information. */
    case Skipped = 'skipped';
    /** Closed without an answer: the turn was stopped, the conversation cleared, or a new Claude session began. */
    case Ended = 'ended';
}
