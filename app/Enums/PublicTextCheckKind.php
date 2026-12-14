<?php

namespace App\Enums;

/** What the text of a check is for: the first brief of a public sub-thread, a message to it, or a new try after a failed joint test. */
enum PublicTextCheckKind: string
{
    case Brief = 'brief';
    case Message = 'message';
    case Rerun = 'rerun';
}
