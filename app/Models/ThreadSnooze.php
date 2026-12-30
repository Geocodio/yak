<?php

namespace App\Models;

use App\Events\ThreadListChanged;
use Carbon\CarbonImmutable;
use Database\Factories\ThreadSnoozeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Until when a person put a main thread aside. Snoozes are personal: nobody else sees them, and Yak works on. The row
 * stays after that moment, so the list can say that the thread is back until the person has looked at it.
 *
 * @property int $user_id
 * @property int $thread_id
 * @property CarbonImmutable $snoozed_until
 */
class ThreadSnooze extends Model
{
    /** @use HasFactory<ThreadSnoozeFactory> */
    use HasFactory;

    protected $guarded = [];

    /**
     * Snoozing moves the thread between the person's own groups, so only their sidebars hear of it.
     */
    protected static function booted(): void
    {
        $announce = function (self $snooze): void {
            $publicId = Thread::query()->withoutGlobalScopes()->whereKey($snooze->thread_id)->value('public_id');

            if (is_string($publicId)) {
                rescue(fn () => ThreadListChanged::dispatch($snooze->user_id, $publicId, null));
            }
        };

        static::saved($announce);
        static::deleted($announce);
    }

    public static function wake(User $user, int $rootThreadId): void
    {
        self::query()->where('user_id', $user->id)->where('thread_id', $rootThreadId)->get()->each->delete();
    }

    public static function isAsleepFor(User $user, int $rootThreadId): bool
    {
        return self::query()->where('user_id', $user->id)->where('thread_id', $rootThreadId)->where('snoozed_until', '>', now())->exists();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['snoozed_until' => 'immutable_datetime'];
    }
}
