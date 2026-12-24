<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ThreadSecretFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A key a person approved for a thread and its sub-threads. With `hosts` it is hidden: a sandbox holds a stand-in, and
 * the broker's proxy puts the key in on the way to those websites. Without any, Claude sees the key itself.
 *
 * A hidden key is deleted when it ends. A visible one that a person removed is kept, encrypted, until the thread is closed and its
 * last sandbox is gone:
 * Claude may repeat it, and Yak must still recognise it in a commit and in the output.
 *
 * @property int $id
 * @property int $root_thread_id
 * @property int $thread_id the thread that asked
 * @property int $user_id
 * @property string $variable
 * @property string $label
 * @property 'paste'|'1password' $source
 * @property string|null $value
 * @property string|null $username
 * @property list<string> $hosts
 * @property 'person'|'thread' $audience whose turns may use a hidden key
 * @property bool $is_for_public_repos whether the person saw the warning of a public repository
 * @property CarbonImmutable|null $ended_at
 * @property int|null $ended_by_user_id
 * @property CarbonImmutable $created_at
 */
class ThreadSecret extends Model
{
    /** @use HasFactory<ThreadSecretFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['value', 'username'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isHidden(): bool
    {
        return $this->hosts !== [];
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('ended_at');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'encrypted', 'username' => 'encrypted', 'hosts' => 'array', 'is_for_public_repos' => 'boolean', 'ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
