<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ThreadSecretRequestFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A card in a thread: Claude asks one person for a key. `approval` holds the person's choice, and a pasted key,
 * encrypted until the job that grants the key has run. Its `also` holds a value for each variable, or the id of a field.
 *
 * @phpstan-type Approval array{source: 'paste'|'1password', hosts: list<string>, audience: 'person'|'thread', also: array<string, string>, value?: string, item_id?: string, field_id?: string}
 *
 * @property int $id
 * @property int $thread_id
 * @property int $user_id the only person who may answer
 * @property int|null $task_run_id the turn that asked
 * @property string $variable
 * @property string $label
 * @property string $reason
 * @property list<string> $hosts the websites Claude wants to send the key to; empty when Claude must see it
 * @property string|null $visible_because
 * @property list<string> $also variables that come from the same item, such as an account id; Claude sees their values
 * @property string|null $chosen_item_id the 1Password item the person picked instead of Yak's match
 * @property Approval|null $approval
 * @property 'open'|'done'|'declined'|'ended' $state
 * @property CarbonImmutable $created_at
 */
class ThreadSecretRequest extends Model
{
    /** @use HasFactory<ThreadSecretRequestFactory> */
    use HasFactory;

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['approval'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class);
    }

    /**
     * Every variable the card asks for.
     *
     * @return list<string>
     */
    public function variables(): array
    {
        return [$this->variable, ...$this->also];
    }

    /** The kind of the action run that grants the key. */
    public function runKind(): string
    {
        return "thread.secret:{$this->id}";
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['hosts' => 'array', 'also' => 'array', 'approval' => 'encrypted:array', 'created_at' => 'immutable_datetime'];
    }
}
