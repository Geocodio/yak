<?php

namespace App\Models;

use App\Jobs\Reviews\SubmitReviewJob;
use App\Jobs\Sandboxes\CopyTemplateToServerJob;
use App\Jobs\Settings\RunSkillActionJob;
use App\Jobs\Settings\ValidateClaudeAccountJob;
use App\Jobs\Threads\PrepareThreadTurnJob;
use App\Jobs\Threads\RebuildElsewhereJob;
use App\Jobs\Threads\ThreadActionJob;
use App\Services\Automations\AutomationAccess;
use App\Services\DeployDrain;
use App\Services\Remote\RemoteAudience;
use App\Services\Repositories\RepositoryPeople;
use Closure;
use Database\Factories\ActionRunFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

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
    use HasFactory, MassPrunable;

    public const PRUNE_AFTER_DAYS = 30;

    /** Covers every job with a timeout of two minutes or less, and the margin a worker needs to report a timeout. */
    public const STALE_AFTER_SECONDS = 150;

    private const STALE_MARGIN_SECONDS = 30;

    /**
     * The timeout of the jobs whose timeout is longer than two minutes, by the start of the run kind. A run is
     * stale only after its job's own timeout, so a second click joins a job that is still working.
     *
     * @var array<string, int>
     */
    public const JOB_TIMEOUT_SECONDS_BY_KIND_PREFIX = [
        PrepareThreadTurnJob::KIND => PrepareThreadTurnJob::TIMEOUT_SECONDS,
        'settings.' => ThreadActionJob::TIMEOUT_SECONDS,
        RebuildElsewhereJob::KIND => RebuildElsewhereJob::TIMEOUT_SECONDS,
        'thread.' => ThreadActionJob::TIMEOUT_SECONDS,
        'pull-request.' => ThreadActionJob::TIMEOUT_SECONDS,
        'ci.' => ThreadActionJob::TIMEOUT_SECONDS,
        'task.' => ThreadActionJob::TIMEOUT_SECONDS,
        'co-owner.' => ThreadActionJob::TIMEOUT_SECONDS,
        'early-warning.' => ThreadActionJob::TIMEOUT_SECONDS,
        'review.' => SubmitReviewJob::TIMEOUT_SECONDS,
        'skills.' => RunSkillActionJob::TIMEOUT_SECONDS,
        'claude-account.validate:' => ValidateClaudeAccountJob::TIMEOUT_SECONDS,
        'template-copy' => CopyTemplateToServerJob::TIMEOUT_SECONDS,
    ];

    protected $guarded = [];

    /**
     * Runs older than thirty days: the pages show a run for a day at most.
     *
     * @return Builder<ActionRun>
     */
    public function prunable(): Builder
    {
        return self::query()->where('created_at', '<', now()->subDays(self::PRUNE_AFTER_DAYS));
    }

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
     * Whether the person can open the repository of the run. A run on the person has none, and a run on something that is
     * gone answers no, because nobody can be checked.
     *
     * @param  ?Model  $subject  the subject, read without the scopes that hide it
     */
    public function isRepositoryOpenTo(User $user, ?Model $subject): bool
    {
        $people = app(RepositoryPeople::class);

        // A review action belongs to the person, and its kind names the repository: `review.merge:{repository}:{number}`.
        if (preg_match('/^review\.[a-z-]+:(\d+):/', $this->kind, $matches) === 1) {
            $subject = Repository::query()->withoutGlobalScopes()->find((int) $matches[1]);
        }

        if ($subject instanceof SandboxTemplateCopy && $subject->repository_id !== null) {
            $subject = Repository::query()->withoutGlobalScopes()->find($subject->repository_id);
        }

        return match (true) {
            $subject instanceof Thread => $people->canSeeThread($user, $subject),
            $subject instanceof Repository => $people->canSee($user, $subject),
            $subject instanceof YakTask => $people->canSeeSlug($user, (string) $subject->repo),
            $subject instanceof PrReviewRating => $people->canSeeSlug($user, (string) $subject->finding()->withoutGlobalScopes()->value('repo')),
            $subject instanceof AutomationEffect => app(AutomationAccess::class)->openEffects($user, new Collection([$subject]))->isNotEmpty(),
            default => $subject instanceof User || $subject instanceof SandboxTemplateCopy,
        };
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by_user_id');
    }

    /**
     * How long a pending run may stay silent before it is treated as failed: its job's timeout and a margin.
     */
    public static function staleAfterSeconds(string $kind): int
    {
        foreach (self::JOB_TIMEOUT_SECONDS_BY_KIND_PREFIX as $prefix => $timeout) {
            if (str_starts_with($kind, $prefix)) {
                return max(self::STALE_AFTER_SECONDS, $timeout + self::STALE_MARGIN_SECONDS);
            }
        }

        return self::STALE_AFTER_SECONDS;
    }

    /**
     * A run silent for longer than its job's timeout is lost, unless Yak is updating: its job waits in the queue.
     */
    public function isStale(): bool
    {
        return $this->status === 'pending'
            && ! DeployDrain::isHoldingWork()
            && ($this->heartbeat_at ?? $this->created_at)->lt(now()->subSeconds(self::staleAfterSeconds($this->kind)));
    }

    /**
     * A run that already ended stays as it ended: a late job cannot reopen or overwrite it.
     */
    public function heartbeat(?string $message = null): void
    {
        $changed = $this->updateWhilePending(['heartbeat_at' => now(), 'message' => $message ?? $this->message]);

        if ($changed) {
            $this->notifyAudience();
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function succeed(array $result = []): void
    {
        $this->finish(['status' => 'done', 'result' => $result, 'message' => null]);
    }

    public const CANCELLED_MESSAGE = 'Cancelled before it started.';

    /**
     * Ends a run that has not started working; its queued job finds it over and does nothing. A run that already
     * reported a step is left to finish: the check runs on the locked row, so it cannot race the job's first heartbeat.
     */
    public function cancel(): bool
    {
        $isCancelled = $this->updateWhilePending(
            ['status' => 'failed', 'message' => self::CANCELLED_MESSAGE, 'result' => ['reason' => 'cancelled'], 'finished_at' => now()],
            static fn (self $stored): bool => $stored->message === null,
        );

        if ($isCancelled) {
            $this->notifyAudience();
        }

        return $isCancelled;
    }

    public function fail(string $message): void
    {
        $this->finish(['status' => 'failed', 'message' => $message]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function finish(array $attributes): void
    {
        if ($this->updateWhilePending([...$attributes, 'finished_at' => now()])) {
            $this->notifyAudience();
        }
    }

    /**
     * Writes the attributes only if the stored row is still pending, under a row lock.
     *
     * @param  array<string, mixed>  $attributes
     * @param  ?Closure(self): bool  $allows  a further condition on the locked row
     */
    private function updateWhilePending(array $attributes, ?Closure $allows = null): bool
    {
        return DB::transaction(function () use ($attributes, $allows): bool {
            $stored = static::query()->lockForUpdate()->find($this->id);

            if ($stored === null || $stored->status !== 'pending' || ($allows !== null && ! $allows($stored))) {
                $this->forceFill($stored?->getAttributes() ?? [])->syncOriginal();

                return false;
            }

            $stored->forceFill($attributes)->save();
            $this->setRawAttributes($stored->getAttributes(), true);

            return true;
        });
    }

    public function notifyAudience(): void
    {
        $subject = $this->subject;

        match (true) {
            // The sub-threads that work in the sandbox show its rebuild too.
            $subject instanceof Thread && $this->kind === RebuildElsewhereJob::KIND => $subject->sandboxUsers()->each(fn (Thread $user) => RemoteAudience::forThread($user)->notify()),
            $subject instanceof Thread => RemoteAudience::forThread($subject)->notify(),
            $subject instanceof Repository => RemoteAudience::forRepository($subject, ['actionRuns'])->notify(),
            $subject instanceof User => RemoteAudience::forUser($subject, ['actionRuns'])->notify(),
            default => null,
        };
    }
}
