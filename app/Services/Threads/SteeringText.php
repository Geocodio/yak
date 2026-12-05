<?php

namespace App\Services\Threads;

use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Services\TaskAttachmentStager;

/**
 * The text a steering message reaches the runner with. A message from a
 * person starts with the line naming who sent it and that it is a steer, and carries its
 * staged attachments. Messages Yak framed itself pass through unchanged.
 */
class SteeringText
{
    public static function for(Thread $thread, PendingSteeringMessage $message): string
    {
        if ($message->source !== 'thread') {
            return (string) $message->text;
        }

        $text = SpeakerLine::wrap('steer', $message->conversationAuthor()['author_name'], (string) $message->text);
        $attachments = $message->attachments()->get()->all();

        if ($attachments === []) {
            return $text;
        }

        $staged = (new TaskAttachmentStager(ThreadShell::for($thread)))->stage((string) $thread->sandbox_container, $attachments);

        return $staged === '' ? $text : $text . "\n\n" . $staged;
    }
}
