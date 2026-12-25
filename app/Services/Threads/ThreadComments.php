<?php

namespace App\Services\Threads;

use App\Enums\TurnMessageState;
use App\Http\Resources\PersonRefData;
use App\Http\Resources\ThreadMessagesData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Devices\ShortLockWait;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Support\Markdown;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Comments are remarks for the team: stored on their own, shown in the conversation from a stored `comment` thread
 * event, read by Claude at the start of its next turn and never acted on. A comment is never a message, a steer or an
 * answer, so nothing here starts, steers or queues a turn.
 */
class ThreadComments
{
    /** The line every comment starts with in a prompt; person text can never produce it. */
    public const string DELIVERY_MARKER = '[Yak: comment from ';

    public function __construct(private readonly ThreadEventPublisher $publisher) {}

    /**
     * Stores the comment and its event under the thread row lock: the author joins the thread's people first, so the
     * event carries their colour. A repeated `$sendKey` returns the stored comment and does nothing else.
     *
     * A comment carried in from a chat channel passes `$channelAuthorName`: its author may have no Yak account, never
     * joins the thread's people, and the text names nobody, so nobody is pushed.
     */
    public function add(Thread $thread, ?User $author, string $body, ?string $sendKey = null, ?string $channelAuthorName = null): ThreadComment
    {
        $startedSharedWork = false;
        $isNew = false;
        $mentioned = [];
        $typedNames = [];

        $comment = ShortLockWait::threadTransaction(function () use ($thread, $author, $body, $sendKey, $channelAuthorName, &$startedSharedWork, &$isNew, &$mentioned, &$typedNames): ThreadComment {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if ($sendKey !== null) {
                $existing = ThreadComment::query()->where('thread_id', $locked->id)->where('send_key', $sendKey)->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $isNew = true;
            $hadSharedWork = $locked->hasSharedWork();
            if ($channelAuthorName === null) {
                app(ThreadParticipants::class)->record($locked, $author, now());
            }

            $startedSharedWork = ! $hadSharedWork && $locked->hasSharedWork();

            $isFirst = $locked->first_comment_at === null;

            if ($isFirst) {
                DB::table('threads')->where('id', $locked->id)->update(['first_comment_at' => now()]);
                $locked->setAttribute('first_comment_at', now());
                $locked->syncOriginalAttribute('first_comment_at');
            }

            $mentioned = $channelAuthorName === null && $author !== null ? $this->mentionedIn($locked, $author, $body, $typedNames) : [];
            $resolver = PersonRefData::resolver($locked);
            $authorName = $author === null ? ($channelAuthorName ?? 'Someone') : $author->name;

            $comment = ThreadComment::query()->create([
                'thread_id' => $locked->id,
                'author_user_id' => $author?->id,
                'author_name' => $authorName,
                'body' => $body,
                'mentions' => array_map(fn (User $user): int => $user->id, $mentioned),
                'send_key' => $sendKey,
            ]);

            $event = $this->publisher->record($locked->id, 'comment', [
                'id' => $comment->id,
                'author' => $resolver($author, $authorName),
                'html' => ThreadMessagesData::markNames(Markdown::toHtml($body), $typedNames),
                'mentions' => array_map(fn (User $user): ?array => $resolver($user), $mentioned),
                'isFirst' => $isFirst,
            ]);

            $comment->forceFill(['event_sequence' => $event['sequence']])->save();

            return $comment;
        });

        $this->publisher->flush();

        if ($startedSharedWork) {
            ThreadShowChanged::publish($thread->id);
        }

        if ($isNew && $author !== null) {
            app(ThreadIdeas::class)->growAgain($thread);
            $this->pushMentions($thread, $author, $comment, $mentioned);
        }

        return $comment;
    }

    /**
     * The comments Claude has not been given yet, oldest first, read under the thread lock the caller holds. A thread
     * nobody commented in answers from its own row, without a query on comments.
     *
     * @return Collection<int, ThreadComment>
     */
    public function undeliveredFor(Thread $locked): Collection
    {
        if ($locked->first_comment_at === null) {
            return new Collection;
        }

        return ThreadComment::query()->where('thread_id', $locked->id)->whereNull('delivered_task_run_id')->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * What goes in front of a turn's text: each comment under its own speaker line, separated by a blank line. A name
     * with no Yak user behind it (a Slack display name, or a removed user) is marked as not verified.
     *
     * @param  Collection<int, ThreadComment>  $comments
     */
    public function block(Collection $comments): ?string
    {
        if ($comments->isEmpty()) {
            return null;
        }

        return $comments->map(fn (ThreadComment $comment): string => SpeakerLine::wrap('comment', $comment->author_name, $comment->body, $comment->author_user_id === null ? 'thread' : null))->implode("\n\n");
    }

    /**
     * @param  Collection<int, ThreadComment>  $comments
     */
    public function markDelivered(Collection $comments, TaskRun $run): void
    {
        if ($comments->isNotEmpty()) {
            ThreadComment::query()->whereIn('id', $comments->modelKeys())->update(['delivered_task_run_id' => $run->id]);
        }
    }

    /**
     * Gives the run's comments back when Claude never read its prompt, so the next turn carries them. A prompt that was
     * started stays delivered, also when a runner restart later marked it cancelled and sent a continuation. A run
     * whose prompt holds no comment line costs no query on comments.
     */
    public function returnUndelivered(TaskRun $run): void
    {
        if (! str_contains((string) $run->prompt, self::DELIVERY_MARKER)) {
            return;
        }

        $wasRead = ! ThreadTurnMessage::query()
            ->where('task_run_id', $run->id)
            ->where('uuid', $run->prompt_uuid)
            ->whereIn('state', [TurnMessageState::Sent, TurnMessageState::Queued])
            ->exists();

        if (! $wasRead) {
            ThreadComment::query()->where('delivered_task_run_id', $run->id)->update(['delivered_task_run_id' => null]);
        }
    }

    /**
     * The people `@Full Name` names in the comment who can see the thread, never the author. The longest name wins and
     * a matched span is not matched again, so `@Sam Example` is not also `@Sam`. After the full names, `@First` names
     * the one person who can see the thread with that first name (case ignored), not counting the author; with two such people it names nobody. It also names nobody where the text goes on into another Yak user's full name
     * (`@Jonas Berg`). An `@` counts only at the start, after a space, an opening bracket or quote or a run of bold or italic marks (`*`, `_`) that itself starts at one of those, and never inside a code span or fence, so one
     * inside an email or web address names nobody; a name ends where no letter, digit or `/` follows, so `@Jonasson`
     * and a scoped package name (`@jonas/widgets`) name nobody. A comment with no `@` reads no user.
     *
     * @param  list<string>  $typedNames  filled with the names as typed, without the `@`, for marking in the comment's HTML
     * @return list<User>
     */
    private function mentionedIn(Thread $locked, User $author, string $body, array &$typedNames = []): array
    {
        if (! str_contains($body, '@')) {
            return [];
        }

        $everyone = app(ThreadAccess::class)->peopleWhoCanSee($locked)->get();
        $candidates = $everyone->reject(fn (User $user): bool => $user->is($author))
            ->sortByDesc(fn (User $user): int => mb_strlen($user->name));
        $remaining = preg_replace('/```.*?```|~~~.*?~~~|`[^`\n]*`/s', '', $body) ?? $body;
        $mentioned = [];

        $match = function (string $name, User $candidate, string $notFollowedBy = '') use (&$remaining, &$mentioned, &$typedNames): void {
            $pattern = '/(?<![^\s(\[{"\'“‘])[*_]*@(' . preg_quote($name, '/') . ')(?![\p{L}\p{N}\/])' . $notFollowedBy . '/iu';
            $masked = preg_replace_callback($pattern, function (array $found) use ($candidate, &$mentioned, &$typedNames): string {
                if (! in_array($candidate, $mentioned, true)) {
                    $mentioned[] = $candidate;
                }

                $typedNames[] = $found[1];

                return '';
            }, $remaining);

            if ($masked !== null) {
                $remaining = $masked;
            }
        };

        foreach ($candidates as $candidate) {
            $match($candidate->name, $candidate);
        }

        $firstNameOf = fn (User $user): string => mb_strtolower(explode(' ', trim($user->name))[0]);
        $sharedFirstNames = $candidates->countBy($firstNameOf);

        foreach ($candidates as $candidate) {
            $firstName = $firstNameOf($candidate);

            if ($firstName !== '' && $sharedFirstNames[$firstName] === 1 && mb_stripos($remaining, '@' . $firstName) !== false) {
                $typedFirstName = explode(' ', trim($candidate->name))[0];
                $match($typedFirstName, $candidate, $this->otherFullNamesAfter($typedFirstName, $candidate));
            }
        }

        return $mentioned;
    }

    /**
     * A lookahead that stops `@First` from matching where the text goes on into the full name of another Yak user
     * with that first name, whether or not they can see the thread: `@Jonas Berg` does not name Jonas Lund.
     */
    private function otherFullNamesAfter(string $firstName, User $candidate): string
    {
        $rests = User::query()->whereKeyNot($candidate->id)->where('name', 'like', $firstName . ' %')->pluck('name')
            ->map(fn (string $name): string => trim(mb_substr(trim($name), mb_strlen($firstName))))
            ->filter(fn (string $rest): bool => $rest !== '')
            ->map(fn (string $rest): string => preg_quote($rest, '/'));

        return $rests->isEmpty() ? '' : '(?!\s+(?:' . $rests->implode('|') . ')(?![\p{L}\p{N}]))';
    }

    /**
     * Pushes each mentioned person once the comment is stored. A failure is reported and never fails the comment.
     *
     * @param  list<User>  $mentioned
     */
    private function pushMentions(Thread $thread, User $author, ThreadComment $comment, array $mentioned): void
    {
        if ($mentioned === []) {
            return;
        }

        try {
            $firstName = Str::before(trim($author->name), ' ');
            $start = Str::limit(Markdown::toPlainText($comment->body), 80, '');

            app(ThreadPush::class)->send(PushEvent::Mention, $thread, $mentioned, "{$firstName} mentioned you: {$start}", "comment-{$comment->id}", "comment-{$comment->id}");
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
