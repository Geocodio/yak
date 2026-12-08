<?php

namespace App\Enums;

/**
 * How two variants of a shared file were settled: one of them, or a mix of the two.
 */
enum DecisionPick: string
{
    case A = 'a';
    case B = 'b';
    case Mix = 'mix';
}
