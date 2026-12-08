<?php

namespace App\Enums;

/**
 * Where a decision stands: waiting for an answer, waiting for a pick between two variants, settled, or withdrawn by a person before anyone answered.
 */
enum DecisionState: string
{
    case Open = 'open';
    case Variants = 'variants';
    case Settled = 'settled';
    case Withdrawn = 'withdrawn';
}
