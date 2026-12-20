<?php

namespace App\Enums;

enum NeedsYouReason: string
{
    case Question = 'question';
    case Blocked = 'blocked';
    case CoOwner = 'co_owner';
    case EarlyWarning = 'early_warning';
    case RepositoryQuestion = 'repository_question';
    case AccessRequest = 'access_request';
    case Connection = 'connection';
    case Choice = 'choice';
    case Plan = 'plan';
    case PublicText = 'public_text';
    case HeldStep = 'held_step';
}
