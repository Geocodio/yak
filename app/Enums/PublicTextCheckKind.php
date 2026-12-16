<?php

namespace App\Enums;

/** What the text of a check is for: the first brief of a public sub-thread, a message to it, a new try after a failed joint test, or the answer to the questions it asks. */
enum PublicTextCheckKind: string
{
    case Brief = 'brief';
    case Message = 'message';
    case Rerun = 'rerun';
    case Answer = 'answer';
}
