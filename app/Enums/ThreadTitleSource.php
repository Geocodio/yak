<?php

namespace App\Enums;

enum ThreadTitleSource: string
{
    case FirstLine = 'first_line';
    case Generated = 'generated';
    case Typed = 'typed';
}
