<?php

namespace App\Services\Connections;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TaskRunKind;
use App\Enums\TurnMessageKind;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\ThreadSecretRequest;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\CoOwner\OutsideText;
use App\Services\Stacks\StackText;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\RunnerRecovery;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Walkthroughs\WalkthroughTurn;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Goes on with the work of a thread after a person answered a connection card: the turn that asked has ended, so Yak
 * starts a new one with a short text of its own. It carries the accounts of the person whose request asked for the
 * connection only while the last word in the thread is theirs, else it runs in nobody's name. The text goes the way of
 * a message between threads: into a running turn of the same person, else after the running turn and behind the
 * messages that wait. A card sends it once because only the press that closes it comes here.
 */
class ConnectionReadyTurn
{
    public const string AFTER_MERGE_SEND_KEY = 'after-merge-';

    private const string SEND_KEY = 'connection-ready-';

    private const string GITHUB_LINK_SEND_KEY = 'github-link-';

    private const string SECRET_SEND_KEY = 'secret-answered-';

    public function __construct(private readonly ThreadTurns $turns, private readonly QueuedMessageRunner $queue, private readonly ActiveRequester $requesters, private readonly ThreadAccess $threadAccess, private readonly ConnectionAccess $access, private readonly ThreadRequesters $everyone, private readonly OutsideText $outsideText) {}

    public function start(ThreadConnectionRequest $card): void
    {
        $card->refresh();
        $thread = Thread::query()->withoutGlobalScopes()->find($card->thread_id);

        if ($thread === null) {
            return;
        }

        $connection = $card->connection()->withTrashed()->firstOrFail();

        $this->continueFor($thread, $this->personOf($card, $thread), StackText::connectionReady($connection->name), self::SEND_KEY . $card->id);
    }

    /**
     * Goes on after a person linked GitHub, in their name only while the last word in the thread is theirs.
     */
    public function startAfterGitHubLink(ThreadGitHubLinkRequest $card): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($card->thread_id);

        $person = $thread === null ? null : $this->personOfGitHubLink($card, $thread);

        if ($thread === null || $person === null) {
            return;
        }

        $this->continueFor($thread, $person, StackText::gitHubLinked(), self::GITHUB_LINK_SEND_KEY . $card->id);
    }

    /**
     * Goes on after a person shared a key or declined, in their name only while the last word in the thread is theirs.
     *
     * @param  list<string>  $missing  variables that the person had no value for
     */
    public function startAfterSecret(ThreadSecretRequest $card, array $missing = []): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($card->thread_id);

        if ($thread === null || ! in_array($card->state, ['done', 'declined'], true)) {
            return;
        }

        $text = $card->state === 'done' ? StackText::secretReady($card->variable, $missing) : StackText::secretDeclined($card->variable);
        $this->continueFor($thread, $this->personOfSecret($card, $thread), $text, self::SECRET_SEND_KEY . $card->id);
    }

    /**
     * Starts the follow-up for a person, or for nobody: the text goes into a running turn of the same person, else
     * after the running turn and behind the messages that wait. The same send key never sends twice.
     *
     * @param  (Closure(): void)|null  $onQueued  runs once the text is stored, before its turn starts
     */
    public function continueFor(Thread $thread, ?User $person, string $text, string $sendKey, ?Closure $onQueued = null): void
    {
        if (! $thread->isOpen() || $thread->headTask() === null || ! $thread->hasRepository()) {
            return;
        }

        $active = ThreadTurns::activeTurn($thread);
        $waiting = PendingSteeringMessage::queuedRequestsFor($thread)->get();

        try {
            // The next message of the same person takes the news along, and no turn of its own starts. It is only the news:
            // when that message is withdrawn, it reaches the turn of somebody else.
            if ($person !== null && $waiting->first()?->author_user_id === $person->id) {
                $this->turns->steer($thread, Str::before($text, ' Go on'), null, null, source: 'system', sendKey: $sendKey, isQueueOnly: true);

                return;
            }

            // It reaches a running turn only when that turn works in the same name; otherwise it starts the next turn.
            $requester = $active === null ? null : $this->requesters->for($thread);
            $joins = $active !== null && ($requester === null ? $person === null && TurnRequester::of($active)->isNobody() : $requester->id === $person?->id);
            $request = $this->turns->steer($thread, $text, null, null, source: PendingSteeringMessage::STACK_SOURCE, sendKey: $sendKey, isQueueOnly: ! $joins, author: TurnSpeaker::betweenThreads($person));
        } catch (ThreadNotOwnedByYak) {
            return;
        }

        if ($onQueued !== null) {
            $onQueued();
        }

        // A paused or blocked thread keeps the text waiting until it goes on, and a message that waits goes first.
        if ($active === null && $waiting->isEmpty()) {
            $this->queue->startNext($thread, requestId: $request->id);
        }
    }

    /** Whether the message is the text of a connection card. Its turn goes on with the work that asked for the connection. */
    public static function isFor(PendingSteeringMessage|ThreadTurnMessage $request): bool
    {
        return $request->source === PendingSteeringMessage::STACK_SOURCE && (str_starts_with((string) $request->send_key, self::SEND_KEY) || str_starts_with((string) $request->send_key, self::GITHUB_LINK_SEND_KEY) || str_starts_with((string) $request->send_key, self::SECRET_SEND_KEY));
    }

    /**
     * The turn of this thread that asked for the card of this text, or null when there is no such card or turn.
     */
    public static function askedByRunId(ThreadTurnMessage $message, Thread $thread): ?int
    {
        $key = (string) $message->send_key;
        $card = match (true) {
            str_starts_with($key, self::GITHUB_LINK_SEND_KEY) => ThreadGitHubLinkRequest::query()->where('thread_id', $thread->id)->find(Str::after($key, self::GITHUB_LINK_SEND_KEY)),
            str_starts_with($key, self::SECRET_SEND_KEY) => ThreadSecretRequest::query()->where('thread_id', $thread->id)->find(Str::after($key, self::SECRET_SEND_KEY)),
            default => ThreadConnectionRequest::query()->where('thread_id', $thread->id)->find(Str::after($key, self::SEND_KEY)),
        };

        return $card?->task_run_id === null ? null : $thread->runs()->whereKey($card->task_run_id)->value('id');
    }

    /**
     * Whether a waiting request still speaks for its author at the moment it starts: what was true when the card was
     * answered can change while the text waits, and so can the last request before the text after a merge. True for every
     * request that is neither.
     */
    public function speaksForItsAuthor(PendingSteeringMessage $request, Thread $thread): bool
    {
        if ($request->author_user_id !== null && $request->source === PendingSteeringMessage::STACK_SOURCE && str_starts_with((string) $request->send_key, self::AFTER_MERGE_SEND_KEY)) {
            $person = User::query()->find($request->author_user_id);

            return $person !== null && $this->mayContinueAs($person, $thread);
        }

        if ($request->author_user_id === null || ! self::isFor($request)) {
            return true;
        }

        if (str_starts_with((string) $request->send_key, self::GITHUB_LINK_SEND_KEY)) {
            $linkCard = ThreadGitHubLinkRequest::query()->where('thread_id', $thread->id)->find(Str::after((string) $request->send_key, self::GITHUB_LINK_SEND_KEY));

            return $linkCard !== null && $this->personOfGitHubLink($linkCard, $thread)?->id === $request->author_user_id;
        }

        if (str_starts_with((string) $request->send_key, self::SECRET_SEND_KEY)) {
            $secretCard = ThreadSecretRequest::query()->where('thread_id', $thread->id)->find(Str::after((string) $request->send_key, self::SECRET_SEND_KEY));

            return $secretCard !== null && $this->personOfSecret($secretCard, $thread)?->id === $request->author_user_id;
        }

        $card = ThreadConnectionRequest::query()->where('thread_id', $thread->id)->find(Str::after((string) $request->send_key, self::SEND_KEY));

        return $card !== null && $this->personOf($card, $thread)?->id === $request->author_user_id;
    }

    /**
     * Whether the turn after a merge may use the accounts of this person: they may still write in the thread, they asked
     * for its last turn, and nobody else asked or commented in it or its sub-threads. The work that is left can come from
     * anybody who did. An alert, an event on a pull request, a retry with the output of failed checks and a note of
     * Yak can hold what others wrote, so after one nobody's accounts are used. The recording of a
     * walkthrough that Yak started holds only its fixed text, so it changes nothing.
     */
    public function mayContinueAs(User $person, Thread $thread): bool
    {
        $familyIds = $this->everyone->familyIds($thread);
        $recordings = ThreadTurnMessage::query()->select('task_run_id')->where('kind', TurnMessageKind::Prompt)->where('source', WalkthroughTurn::SOURCE)->where('intent', WalkthroughTurn::INTENT)
            // A report between threads can join a recording that runs. Who wrote with a name is checked below.
            ->whereNotIn('task_run_id', ThreadTurnMessage::query()->select('task_run_id')->whereNull('author_user_id')
                ->where(fn (Builder $other) => $other->whereNull('intent')->orWhereNotIn('intent', [WalkthroughTurn::INTENT, WalkthroughTurn::SKIP_INTENT, RunnerRecovery::INTENT])));
        $lastTurn = TaskRun::query()->where('thread_id', $thread->id)->whereNotIn('id', $recordings)->latest('id')->first();

        return $this->threadAccess->canDrive($person, $thread)
            && $this->requesters->ofLastTurn($thread, $lastTurn)?->id === $person->id
            && $this->everyone->everyoneWhoAskedIn($thread)->every(fn (array $requester): bool => $requester['user']?->id === $person->id)
            && ThreadComment::query()->whereIn('thread_id', $familyIds)
                ->where(fn (Builder $comment) => $comment->whereNull('author_user_id')->orWhere('author_user_id', '!=', $person->id))
                ->doesntExist()
            && ! $this->outsideText->started($thread)
            && TaskRun::query()->withoutGlobalScopes()->whereIn('thread_id', $familyIds)
                ->where(fn (Builder $run) => $run
                    ->whereIn('kind', [TaskRunKind::RepositoryEvent, TaskRunKind::Retry])
                    // The follow-up task that waiting notes were folded into.
                    ->orWhere('source', 'steering')
                    ->orWhereNotNull('yak_notes')
                    ->orWhereIn('id', ThreadTurnMessage::query()->select('task_run_id')->whereIn('source', PendingSteeringMessage::YAK_SOURCES)
                        ->where(fn (Builder $note) => $note->whereNull('intent')->orWhereNotIn('intent', [WalkthroughTurn::INTENT, WalkthroughTurn::SKIP_INTENT]))))
                ->doesntExist()
            // A note that waits rides along with the turn that starts.
            && PendingSteeringMessage::query()->where('root_task_id', $thread->messagesRootTaskOrNull()?->id)->whereIn('source', PendingSteeringMessage::YAK_SOURCES)->unread()->doesntExist();
    }

    /**
     * The person whose request asked for the connection, when that person still may write in the thread and may use the
     * connection, and either answered the card or asked for the last turn of the thread. The answer of another person
     * never lends their accounts to what somebody else wrote meanwhile.
     */
    private function personOf(ThreadConnectionRequest $card, Thread $thread): ?User
    {
        $person = $card->user_id === null ? null : User::query()->find($card->user_id);
        $connection = $card->connection()->withTrashed()->firstOrFail();

        if ($person === null || ! $this->threadAccess->canDrive($person, $thread) || ! $this->access->mayUse($person, $connection)) {
            return null;
        }

        return $card->decided_by_user_id === $person->id || $this->requesters->ofLastTurn($thread)?->id === $person->id ? $person : null;
    }

    /**
     * The person who answered the card for a key, while they may still write in the thread and asked for its last turn:
     * a key that counts for their messages only never works for what somebody else wrote meanwhile.
     */
    private function personOfSecret(ThreadSecretRequest $card, Thread $thread): ?User
    {
        $person = User::query()->find($card->user_id);

        return $person !== null && $this->threadAccess->canDrive($person, $thread) && $this->requesters->ofLastTurn($thread)?->id === $person->id ? $person : null;
    }

    /**
     * The person who linked GitHub, while they may still write in the thread and asked for its last turn: linking never
     * lends their account to what somebody else wrote meanwhile.
     */
    private function personOfGitHubLink(ThreadGitHubLinkRequest $card, Thread $thread): ?User
    {
        $person = User::query()->find($card->user_id);

        return $person !== null && $this->threadAccess->canDrive($person, $thread) && $this->requesters->ofLastTurn($thread)?->id === $person->id ? $person : null;
    }
}
