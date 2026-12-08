<?php

namespace App\Enums;

/**
 * Where a decision stands: waiting for an answer, waiting for a pick between two variants, or settled.
 */
enum DecisionState: string
{
    case Open = 'open';
    case Variants = 'variants';
    case Settled = 'settled';
}
