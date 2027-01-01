<?php

namespace App\Models;

use Database\Factories\ThreadDraftFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The reply a person is writing in a thread, kept so it survives a reload and follows them to another device.
 * Drafts are personal: only their writer reads them, and they are never broadcast.
 *
 * @property int $user_id
 * @property int $thread_id
 * @property string $body
 */
class ThreadDraft extends Model
{
    /** @use HasFactory<ThreadDraftFactory> */
    use HasFactory;

    protected $guarded = [];

    public static function bodyFor(?User $user, Thread $thread): string
    {
        return $user === null ? '' : (string) self::query()->where('user_id', $user->id)->where('thread_id', $thread->id)->value('body');
    }

    /**
     * An empty body removes the draft.
     */
    public static function put(User $user, Thread $thread, string $body): void
    {
        if (trim($body) === '') {
            self::forget($user, $thread);

            return;
        }

        self::query()->upsert([['user_id' => $user->id, 'thread_id' => $thread->id, 'body' => $body, 'created_at' => now(), 'updated_at' => now()]], ['user_id', 'thread_id'], ['body', 'updated_at']);
    }

    /**
     * With a body, only a draft that still holds that text goes.
     */
    public static function forget(User $user, Thread $thread, ?string $body = null): void
    {
        self::query()->where('user_id', $user->id)->where('thread_id', $thread->id)->when($body !== null, fn ($draft) => $draft->where('body', $body))->delete();
    }
}
