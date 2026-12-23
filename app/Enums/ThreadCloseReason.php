<?php

namespace App\Enums;

enum ThreadCloseReason: string
{
    case Idle = 'idle';
    case PullRequestsEnded = 'pull_requests_ended';
    case Person = 'person';
    case MainThreadClosed = 'main_thread_closed';
    case AutomationQuiet = 'automation_quiet';
    case NothingToDo = 'nothing_to_do';
}
