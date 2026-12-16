<?php

namespace App\Services\Push;

enum PushEvent: string
{
    case NeedsYou = 'needs_you';
    case TurnFinished = 'turn_finished';
    case StackUsage = 'stack_usage';
    case PullRequest = 'pull_request';
    case RequestStarted = 'request_started';
    case Mention = 'mention';
    case Decision = 'decision';
    case ReviewForYou = 'review_for_you';
    case ReadyToMerge = 'ready_to_merge';
    case Merged = 'merged';
    case CollectingDust = 'collecting_dust';
}
