<?php

namespace App\Models;

use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Services\Remote\RemoteAudience;
use Database\Factories\ActionRunFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * One run of a user-started action (close, approve, open a pull request) whose work happens in a queued job.
 * The page shows the run while it is pending; the job reports progress with {@see heartbeat()} and ends it
 * with {@see succeed()} or {@see fail()}.
 *
 * @property int $id
 * @property string $subject_type
 * @property int $subject_id
 * @property string $kind
 * @property 'pending'|'done'|'failed' $status
 * @property string|null $message
 * @property array<string, mixed>|null $result
 * @property int|null $started_by_user_id
 * @property Carbon|null $heartbeat_at
 * @property Carbon|null $finished_at
 * @property Carbon $created_at
 */
#[UseFactory(ActionRunFactory::class)]
class ActionRun extends Model
{
    /** @use HasFactory<ActionRunFactory> */
    use HasFactory;

    public const STALE_AFTER_SECONDS = 120;

    /** A job that waits on a slow sandbox is silent for as long as its own timeout, so its kind is stale only after that. */
    public const STALE_AFTER_SECONDS_BY_KIND = [PrepareThreadTurnJob::KIND => PrepareThreadTurnJob::TIMEOUT_SECONDS];

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['result' => 'array', 'heartbeat_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    /**
     * A pending run nobody has heard from for two minutes (its job's timeout, for a kind with a longer one) is treated as failed.
     */
    public function isStale(): bool
    {
        return $this->status === 'pending'
            && ($this->heartbeat_at ?? $this->created_at)->lt(now()->subSeconds(self::STALE_AFTER_SECONDS_BY_KIND[$this->kind] ?? self::STALE_AFTER_SECONDS));
    }

    public function heartbeat(?string $message = null): void
    {
        if ($this->status !== 'pending') {
            return;
        }

        $this->forceFill(['heartbeat_at' => now(), 'message' => $message ?? $this->message])->save();
        $this->notifyAudience();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function succeed(array $result = []): void
    {
        $this->forceFill(['status' => 'done', 'result' => $result, 'message' => null, 'finished_at' => now()])->save();
        $this->notifyAudience();
    }

    public function fail(string $message): void
    {
        $this->forceFill(['status' => 'failed', 'message' => $message, 'finished_at' => now()])->save();
        $this->notifyAudience();
    }

    public function notifyAudience(): void
    {
        $subject = $this->subject;

        match (true) {
            $subject instanceof Thread => RemoteAudience::forThread($subject)->notify(),
            $subject instanceof Repository => RemoteAudience::forRepository($subject, ['actionRuns'])->notify(),
            $subject instanceof User => RemoteAudience::forUser($subject, ['actionRuns'])->notify(),
            default => null,
        };
    }
}
