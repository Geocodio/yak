<?php

namespace App\Enums;

enum StepHoldKind: string
{
    case Held = 'held';
    case SafetyCheck = 'safety_check';
    case Blocked = 'blocked';

    public function allowsSimilar(): bool
    {
        return $this === self::Held;
    }

    public function canBeAnswered(): bool
    {
        return $this !== self::Blocked;
    }
}
