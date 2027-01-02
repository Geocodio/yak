<?php

namespace App\Models;

use App\Enums\DeploymentStatus;
use App\Jobs\Deployments\UpdateDeploymentJob;
use App\Models\Concerns\HasPublicId;
use App\Models\Scopes\VisibleDeploymentScope;
use App\Observers\BranchDeploymentObserver;
use ArtisanBuild\FatEnums\StateMachine\ModelHasStateMachine;
use Carbon\CarbonImmutable;
use Database\Factories\BranchDeploymentFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cast-backed attributes are declared here because Larastan resolves casts
 * from the `$casts` property only -- it does not read the `casts()` method
 * form this model uses, so without these it infers the raw column types.
 *
 * @property string $public_id
 * @property DeploymentStatus $status
 * @property int $template_version
 * @property int|null $pr_number
 * @property int|null $github_deployment_id
 * @property int|null $review_user_id set only on a {@see ReviewCopy}
 * @property string|null $review_side set only on a {@see ReviewCopy} or a {@see ReviewBuild}
 * @property bool $dirty
 * @property bool $long_lived
 * @property int|null $idle_timeout_minutes
 * @property CarbonImmutable|null $last_accessed_at
 * @property CarbonImmutable|null $public_share_expires_at
 * @property array<string, mixed>|null $preview_manifest
 * @property-read Repository $repository
 */
#[ObservedBy([BranchDeploymentObserver::class])]
#[ScopedBy(VisibleDeploymentScope::class)]
class BranchDeployment extends Model
{
    /** @use HasFactory<BranchDeploymentFactory> */
    use HasFactory, HasPublicId, ModelHasStateMachine;

    protected $guarded = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'pending',
        'template_version' => 0,
        'dirty' => false,
    ];

    /** @var array<int, string> */
    protected array $state_machines = [
        'status',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope('shared-previews', fn (Builder $query) => $query->whereNull($query->qualifyColumn('review_user_id'))->whereNull($query->qualifyColumn('review_side')));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DeploymentStatus::class,
            'template_version' => 'integer',
            'pr_number' => 'integer',
            'dirty' => 'boolean',
            'preview_manifest' => 'array',
            'long_lived' => 'boolean',
            'idle_timeout_minutes' => 'integer',
            'last_accessed_at' => 'datetime',
            'public_share_expires_at' => 'datetime',
        ];
    }

    /**
     * Minutes of inactivity before this deployment hibernates.
     *
     * Resolves, in order: an explicit per-deployment override, the
     * long-lived default when flagged, otherwise the global default.
     */
    public function effectiveIdleMinutes(): int
    {
        return $this->idle_timeout_minutes
            ?? ($this->long_lived
                ? (int) config('yak.deployments.long_lived_idle_minutes')
                : (int) config('yak.deployments.idle_minutes'));
    }

    /**
     * Whether a torn-down row may be rebuilt: its PR is still open and the
     * repository still has deployments on.
     */
    public function isRedeployable(): bool
    {
        return $this->pr_state === 'open' && $this->repository->deployments_enabled;
    }

    /**
     * Whether the stored row is being destroyed or is destroyed. It reads the database and not the loaded
     * model, because a destroy job may have finished since a build or wake job loaded the deployment.
     *
     * @phpstan-impure
     */
    public function isBeingTornDown(): bool
    {
        return in_array(static::query()->whereKey($this->id)->value('status'), [DeploymentStatus::Destroying, DeploymentStatus::Destroyed], true);
    }

    /**
     * Moves the row to a status in one update that does nothing when the row is being destroyed or is destroyed,
     * so a build, wake or failure never writes over a teardown. Returns false when it wrote nothing. It goes past the
     * state machine with a raw update and reports the change like the observer does for a saved one.
     *
     * A commit that was pushed during the start is queued as a refresh. Until that has run, the row names the commit
     * that was started.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function moveUnlessTornDown(DeploymentStatus $status, array $attributes = []): bool
    {
        $from = $this->status;
        $previousChange = $this->updated_at;
        $startedCommit = $this->current_commit_sha;

        $written = static::query()->whereKey($this->id)
            ->whereNotIn('status', [DeploymentStatus::Destroying->value, DeploymentStatus::Destroyed->value])
            ->update(['status' => $status->value, 'updated_at' => now(), ...$attributes]);

        if ($written === 0) {
            return false;
        }

        $this->refresh();
        $storedCommit = $this->current_commit_sha;
        $hasNewerCommit = $storedCommit !== null && $storedCommit !== $startedCommit;

        if ($hasNewerCommit) {
            $this->update(['current_commit_sha' => $startedCommit, 'dirty' => false]);
        }

        app(BranchDeploymentObserver::class)->statusChanged($this, $from, $previousChange);

        if ($hasNewerCommit) {
            UpdateDeploymentJob::dispatch($this->id, $storedCommit);
        }

        return true;
    }

    /**
     * @return BelongsTo<Repository, $this>
     */
    public function repository(): BelongsTo
    {
        return $this->belongsTo(Repository::class);
    }

    /**
     * @return BelongsTo<YakTask, $this>
     */
    public function yakTask(): BelongsTo
    {
        return $this->belongsTo(YakTask::class, 'yak_task_id');
    }

    /**
     * @return HasMany<DeploymentLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(DeploymentLog::class);
    }
}
