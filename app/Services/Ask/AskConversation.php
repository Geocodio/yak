<?php

namespace App\Services\Ask;

use App\Enums\AskMessageState;
use App\Events\AskMessageChanged;
use App\Jobs\Ask\AdvanceAskJob;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;

/**
 * The one long conversation of a person with Yak: ask and stop. Nothing here waits for Claude.
 */
class AskConversation
{
    public function __construct(private readonly BrokerStreams $streams) {}

    public function ask(User $person, string $question, ?string $pagePath = null, ?string $pageTitle = null, ?int $insteadOf = null): AskMessage
    {
        if ($insteadOf !== null) {
            $person->askMessages()->whereKey($insteadOf)->whereIn('state', [AskMessageState::Failed, AskMessageState::Stopped])->delete();
        }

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

    /** The line about the thread that this key started, when it already did. */
    public function startedBy(User $person, string $sendKey): ?AskMessage
    {
        return $person->askMessages()->whereHas('thread', fn ($threads) => $threads->where('created_by_user_id', $person->id)->where('send_key', $sendKey))->first();
    }

    /** Keeps a line about a thread: at the question it came from, or as a line of its own for work that went to a thread at once. */
    public function keepThread(User $person, Thread $thread, ?AskMessage $message, string $text): AskMessage
    {
        $message ??= AskMessage::query()->create([
            'user_id' => $person->id,
            'state' => AskMessageState::Answered,
            'question' => $text,
            'asked_at_ms' => AskMessage::nowInMilliseconds(),
            'finished_at' => now(),
        ]);
        $message->update(['thread_id' => $thread->id, 'seen_at' => now()]);
        AskMessageChanged::dispatch($message);

        return $message;
    }

    /** The person saw everything up to this question, so no page of theirs shows it as new any more. */
    public function markSeen(User $person, int $upTo): void
    {
        $unseen = $person->askMessages()->unseen()->where('id', '<=', $upTo);
        $newest = (clone $unseen)->latest('id')->first();

        if ($newest !== null && $unseen->update(['seen_at' => now()]) > 0) {
            AskMessageChanged::dispatch($newest);
        }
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
