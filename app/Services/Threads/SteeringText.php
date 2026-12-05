<?php

namespace App\Services\Threads;

use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\User;
use App\Services\TaskAttachmentStager;

/**
 * The text a steering message reaches the runner with: the same line a drained message gets, naming who sent it,
 * followed by the message's staged attachments.
 */
class SteeringText
{
    public static function for(Thread $thread, PendingSteeringMessage $message): string
    {
        $userName = $message->author_user_id === null ? null : User::query()->whereKey($message->author_user_id)->value('name');
        $text = $message->forTurn($thread, $userName);
        $attachments = $message->attachments()->get()->all();

        if ($attachments === []) {
            return $text;
        }

        $staged = (new TaskAttachmentStager(ThreadShell::for($thread)))->stage((string) $thread->sandbox_container, $attachments);

        return $staged === '' ? $text : $text . "\n\n" . $staged;
    }
}
