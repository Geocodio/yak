<?php

namespace App\Enums;

/**
 * What the team chose: the first person's request stays, the second person's request goes first, or both are built.
 */
enum DecisionChoice: string
{
    case First = 'first';
    case Second = 'second';
    case Both = 'both';
}
