<?php

namespace App\Services\Ask;

use App\Enums\AskMessageState;
use App\Events\AskMessageChanged;
use App\Jobs\Ask\AdvanceAskJob;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;

/**
 * The one long conversation of a person with Yak: ask and stop. Nothing here waits for Claude.
 */
class AskConversation
{
    public function __construct(private readonly BrokerStreams $streams) {}

    public function ask(User $person, string $question, ?string $pagePath = null, ?string $pageTitle = null): AskMessage
    {
        $message = AskMessage::query()->create([
            'user_id' => $person->id,
            'state' => AskMessageState::Waiting,
            'question' => $question,
            'page_path' => $pagePath,
            'page_title' => $pageTitle,
            'asked_at_ms' => AskMessage::nowInMilliseconds(),
        ]);

        AdvanceAskJob::dispatch($person->id);

        return $message;
    }

    /** Stops a question that waits or runs; what Claude wrote until now stays. A finished one is left as it is. */
    public function stop(AskMessage $message): void
    {
        $isStopped = AskMessage::query()->whereKey($message->id)->whereIn('state', [AskMessageState::Waiting, AskMessageState::Running])
            ->update(['state' => AskMessageState::Stopped, 'activity' => null, 'finished_at' => now()]) === 1;

        if (! $isStopped) {
            return;
        }

        $session = AskSession::query()->live()->where('user_id', $message->user_id)->where('ask_message_id', $message->id)->first();

        if ($session !== null) {
            $this->streams->command($session->channel(), ['type' => 'interrupt']);
        }

        AskMessageChanged::dispatch($message->refresh());
    }
}
