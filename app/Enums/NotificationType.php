<?php

namespace App\Enums;

enum NotificationType: string
{
    case Acknowledgment = 'acknowledgment';
    case Progress = 'progress';
    case Clarification = 'clarification';
    case HeldStep = 'held-step';
    case Retry = 'retry';
    case Result = 'result';
    case Expiry = 'expiry';
    case Reminder = 'reminder';
    case Cancelled = 'cancelled';
    case Error = 'error';
    case TuningSuggestions = 'tuning-suggestions';
}
