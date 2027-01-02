<?php

namespace App\Services\Ask;

use App\Enums\AskMessageState;
use App\Events\AskMessageChanged;
use App\Jobs\Ask\AdvanceAskJob;
use App\Models\AskMessage;
use App\Models\AskPicture;
use App\Models\AskSession;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Contracts\BrokerStreams;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one long conversation of a person with Yak: ask and stop. Nothing here waits for Claude.
 */
class AskConversation
{
    public function __construct(private readonly BrokerStreams $streams) {}

    /**
     * @param  (Closure(AskMessage): mixed)|null  $attach  Stores the files of a new question, before Claude can get it.
     */
    public function ask(User $person, string $question, ?string $pagePath = null, ?string $pageTitle = null, ?int $insteadOf = null, ?string $sendKey = null, ?Closure $attach = null): AskMessage
    {
        $known = $sendKey === null ? null : $person->askMessages()->where('send_key', $sendKey)->first();

        if ($known !== null) {
            return $known;
        }

        $message = DB::transaction(function () use ($person, $question, $pagePath, $pageTitle, $insteadOf, $sendKey, $attach): AskMessage {
            $replaced = $insteadOf === null ? null : $person->askMessages()->whereIn('state', [AskMessageState::Failed, AskMessageState::Stopped])->lockForUpdate()->find($insteadOf);

            // Of two tries at the same moment, the second one gets the question of the first.
            $message = AskMessage::query()->createOrFirst(['user_id' => $person->id, 'send_key' => $sendKey], [
                'state' => AskMessageState::Waiting,
                'question' => $question,
                'page_path' => $pagePath,
                'page_title' => $pageTitle,
                'asked_at_ms' => AskMessage::nowInMilliseconds(),
            ]);
            $message->addSensitiveConnections($replaced->sensitive_connection_ids ?? []);
            $message->addRepositories($replaced->repository_ids ?? []);
            $replaced?->attachments()->update(['ask_message_id' => $message->id]);
            $replaced?->delete();

            if ($attach !== null && $message->wasRecentlyCreated) {
                $attach($message);
            }

            return $message;
        });

        AdvanceAskJob::dispatch($person->id);

        return $message;
    }

    /** The line about the thread that this key started, when it already did. */
    public function startedBy(User $person, string $sendKey): ?AskMessage
    {
        return $person->askMessages()->whereIn('thread_id', Thread::query()->withoutGlobalScopes()->select('id')->where('created_by_user_id', $person->id)->where('send_key', $sendKey))->first();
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
        $message->update(['thread_id' => $thread->id, 'thread_draft' => null, 'seen_at' => now()]);
        AskMessageChanged::dispatch($message);

        return $message;
    }

    /**
     * The sensitive connections whose data a thread from this answer and these pictures can hold.
     *
     * @param  array<int>  $pictureIds
     * @return Collection<int, Connection>
     */
    public function sensitiveConnections(User $person, ?AskMessage $message, array $pictureIds = []): Collection
    {
        $sources = $person->askMessages()->where(fn ($sources) => $sources->whereKey($message?->id)->orWhereIn('id', AskPicture::query()->whereKey($pictureIds)->select('ask_message_id')))->get();

        return Connection::withTrashed()->where('is_sensitive', true)
            ->whereKey($sources->flatMap(fn (AskMessage $source): array => $source->sensitive_connection_ids ?? [])->unique()->all())->orderBy('name')->get();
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
