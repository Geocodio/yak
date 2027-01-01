<?php

namespace App\Models;

use App\Enums\DeploymentStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ReviewCopyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * One person's own running copy of a pull request. It is a branch deployment with an owner, so it has the same rights,
 * limits and proxy as one, but no list, webhook, cleanup or GitHub status of the team's previews sees it.
 *
 * @property int $review_user_id
 * @property 'base'|'head' $review_side
 * @property array<string, mixed>|null $review_state
 * @property-read User $person
 */
class ReviewCopy extends BranchDeployment
{
    protected $table = 'branch_deployments';

    protected static function booted(): void
    {
        static::addGlobalScope('review-copies', fn (Builder $query) => $query->whereNotNull($query->qualifyColumn('review_user_id')));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [...parent::casts(), 'review_state' => 'array'];
    }

    /** The copy with this id, whoever owns it. Only for a job or the host, which act for no person. */
    public static function findAnyones(int $id): ?self
    {
        return self::query()->withoutGlobalScopes()->whereNotNull('review_user_id')->find($id);
    }

    /** The app did not start, but the sandbox runs and has a place, because the person has a terminal in it. */
    public function runsForShell(): bool
    {
        return $this->status === DeploymentStatus::Failed && isset($this->review_state['awake']);
    }

    /**
     * Whether a shell can run in the sandbox, also while the app in it still starts. Not during the checkout and the install
     * of a commit: they use a GitHub token that can reach repositories the person may not open. The step "data" comes after
     * them. In the step "start" only `builds: false` says that they are over: without the key nobody knows.
     */
    public function isSandboxUp(): bool
    {
        return $this->status === DeploymentStatus::Running
            || ($this->status === DeploymentStatus::Starting && match ($this->review_state['step'] ?? null) {
                'data' => true,
                'start' => ($this->review_state['builds'] ?? null) === false,
                default => false,
            })
            || $this->runsForShell();
    }

    /**
     * Changes keys of the stored state. A request and the copy's job can write at the same time, so the row is locked.
     *
     * @param  array<string, mixed>  $changes
     */
    public function putState(array $changes): void
    {
        DB::transaction(function () use ($changes): void {
            $stored = static::query()->withoutGlobalScopes()->lockForUpdate()->find($this->id);

            if ($stored !== null) {
                $state = [...($stored->review_state ?? []), ...$changes];
                static::query()->withoutGlobalScopes()->whereKey($this->id)->toBase()->update(['review_state' => json_encode($state)]);
                $this->review_state = $state;
                $this->syncOriginalAttribute('review_state');
            }
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(User::class, 'review_user_id');
    }

    /**
     * @return HasMany<DeploymentLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(DeploymentLog::class, 'branch_deployment_id');
    }

    protected static function newFactory(): ReviewCopyFactory
    {
        return ReviewCopyFactory::new();
    }

    public function lastUsedAt(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->last_accessed_at ?? $this->created_at ?? now());
    }
}
