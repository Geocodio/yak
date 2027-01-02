<?php

namespace App\Services\Threads\Secrets;

use App\Models\Thread;
use App\Models\ThreadSecretRequest;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tells the person who may answer that the thread waits for a key.
 */
class SecretNotice
{
    public function __construct(private readonly ThreadPush $push) {}

    public function send(Thread $thread, ThreadSecretRequest $card): void
    {
        DB::afterCommit(function () use ($thread, $card): void {
            try {
                $this->push->send(PushEvent::NeedsYou, $thread, $card->user === null ? [] : [$card->user], "Let this thread use {$card->label}?", "thread-{$thread->id}-secret-{$card->id}", 'card-secret');
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
