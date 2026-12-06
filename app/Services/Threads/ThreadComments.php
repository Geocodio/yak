<?php

namespace App\Services\Threads;

use App\Http\Resources\PersonRefData;
use App\Http\Resources\ThreadMessagesData;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\User;
use App\Services\Devices\ShortLockWait;
use App\Support\Markdown;
use Illuminate\Support\Facades\DB;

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
     */
    public function add(Thread $thread, User $author, string $body, ?string $sendKey = null): ThreadComment
    {
        $startedSharedWork = false;

        $comment = ShortLockWait::threadTransaction(function () use ($thread, $author, $body, $sendKey, &$startedSharedWork): ThreadComment {
            $locked = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($thread->id);

            if ($sendKey !== null) {
                $existing = ThreadComment::query()->where('thread_id', $locked->id)->where('send_key', $sendKey)->first();

                if ($existing !== null) {
                    return $existing;
                }
            }

            $hadSharedWork = $locked->hasSharedWork();
            app(ThreadParticipants::class)->record($locked, $author, now());
            $startedSharedWork = ! $hadSharedWork && $locked->hasSharedWork();

            $isFirst = $locked->first_comment_at === null;

            if ($isFirst) {
                DB::table('threads')->where('id', $locked->id)->update(['first_comment_at' => now()]);
                $locked->setAttribute('first_comment_at', now());
                $locked->syncOriginalAttribute('first_comment_at');
            }

            $mentioned = $this->mentionedIn($locked, $author, $body);
            $resolver = PersonRefData::resolver($locked);

            $comment = ThreadComment::query()->create([
                'thread_id' => $locked->id,
                'author_user_id' => $author->id,
                'author_name' => $author->name,
                'body' => $body,
                'mentions' => array_map(fn (User $user): int => $user->id, $mentioned),
                'send_key' => $sendKey,
            ]);

            $event = $this->publisher->record($locked->id, 'comment', [
                'id' => $comment->id,
                'author' => $resolver($author),
                'html' => ThreadMessagesData::markNames(Markdown::toHtml($body), array_map(fn (User $user): string => $user->name, $mentioned)),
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

        return $comment;
    }

    /**
     * The people `@Full Name` names in the comment who can see the thread.
     *
     * @return list<User>
     */
    private function mentionedIn(Thread $locked, User $author, string $body): array
    {
        return [];
    }
}
