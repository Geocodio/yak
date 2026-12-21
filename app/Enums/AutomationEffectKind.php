<?php

namespace App\Enums;

/**
 * What a run of an automation did outside itself, as the ledger lists it.
 */
enum AutomationEffectKind: string
{
    case ThreadStarted = 'thread_started';
    case DraftCreated = 'draft_created';
    case PullRequestOpened = 'pull_request_opened';
    case LabelAdded = 'label_added';
    case CommentPosted = 'comment_posted';
    case ConnectionCall = 'connection_call';
    case SlackPost = 'slack_post';
    case EmailSent = 'email_sent';
    case MemorySaved = 'memory_saved';
    case FollowUpScheduled = 'follow_up_scheduled';
    case ReadingRecorded = 'reading_recorded';
    case ThreadClosed = 'thread_closed';
    case MessageSent = 'message_sent';
    case SuggestionMade = 'suggestion_made';

    public function label(): string
    {
        return match ($this) {
            self::ThreadStarted => 'Started a thread',
            self::DraftCreated => 'Made a draft',
            self::PullRequestOpened => 'Opened a pull request',
            self::LabelAdded => 'Added a label',
            self::CommentPosted => 'Posted a comment',
            self::ConnectionCall => 'Called a connection',
            self::SlackPost => 'Posted in Slack',
            self::EmailSent => 'Sent an email',
            self::MemorySaved => 'Saved its notes',
            self::FollowUpScheduled => 'Scheduled a follow-up',
            self::ReadingRecorded => 'Recorded a number',
            self::ThreadClosed => 'Closed a thread',
            self::MessageSent => 'Sent a message',
            self::SuggestionMade => 'Made a suggestion',
        };
    }
}
