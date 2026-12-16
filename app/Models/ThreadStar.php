<?php

namespace App\Models;

use App\Events\ThreadListChanged;
use Database\Factories\ThreadStarFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A thread a person starred. Stars are personal: nobody else sees them.
 *
 * @property int $user_id
 * @property int $thread_id
 */
class ThreadStar extends Model
{
    /** @use HasFactory<ThreadStarFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * Starring moves the thread between the viewer's groups, so only that person's sidebars hear of it.
     */
    protected static function booted(): void
    {
        $announce = function (self $star): void {
            $publicId = Thread::query()->withoutGlobalScopes()->whereKey($star->thread_id)->value('public_id');

            if (is_string($publicId)) {
                ThreadListChanged::dispatch($star->user_id, $publicId, null);
            }
        };

        static::created($announce);
        static::deleted($announce);
    }
}
