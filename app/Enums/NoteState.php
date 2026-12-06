<?php

namespace App\Enums;

enum NoteState: string
{
    case Ready = 'ready';
    case Sent = 'sent';
    case Done = 'done';
    case Outdated = 'outdated';
}
