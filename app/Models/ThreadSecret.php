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
 * A hidden key is deleted when it ends. A visible one that a person removed is kept, encrypted, until Yak deletes the
 * stored Claude session of the closed thread:
 * Claude may repeat it, and Yak must still recognise it in a commit and in the output.
 *
 * @property int $id
 * @property int $root_thread_id
 * @property int|null $user_id null after the person deleted their account, which also ends the key
 * @property string $variable
 * @property string $label
 * @property 'paste'|'1password' $source
 * @property string|null $value
 * @property list<array{variable: string, value: string, isSecret: bool}>|null $also what came along from the same item; Claude sees it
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
    protected $hidden = ['value', 'also'];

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
     * Every variable the key fills.
     *
     * @return list<string>
     */
    public function variables(): array
    {
        return [$this->variable, ...array_column($this->also ?? [], 'variable')];
    }

    /**
     * A key whose person is gone never counts, also when their account goes while the key is on its way.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->whereNull('ended_at')->whereNotNull('user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value' => 'encrypted', 'also' => 'encrypted:array', 'hosts' => 'array', 'is_for_public_repos' => 'boolean', 'ended_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }
}
