<?php

namespace App\Enums;

enum StepHoldAnswer: string
{
    case AllowOnce = 'allow_once';
    case AllowSimilar = 'allow_similar';
    case DontAllow = 'dont_allow';
    case Replied = 'replied';
}
