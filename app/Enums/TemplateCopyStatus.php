<?php

namespace App\Enums;

enum TemplateCopyStatus: string
{
    case Pending = 'pending';
    case Copying = 'copying';
    case Ready = 'ready';
    case Failed = 'failed';
    case Deleting = 'deleting';
}
