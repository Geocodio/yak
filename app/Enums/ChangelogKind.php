<?php

namespace App\Enums;

enum ChangelogKind: string
{
    case Feature = 'feature';
    case Fix = 'fix';
}
