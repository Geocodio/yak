<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Threads that belong together and share files, instructions and decisions. Every project is for the whole team, so its
 * threads are too. Only main threads carry `project_id`; a sub-thread is in the project of its main thread.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string|null $instructions
 * @property int|null $instructions_by_user_id
 * @property CarbonImmutable|null $instructions_changed_at
 * @property int|null $created_by_user_id
 * @property string|null $linear_project_id
 * @property string|null $linear_number the short number that Linear's events carry
 * @property string|null $linear_name
 * @property string|null $linear_url
 * @property string|null $linear_status_type
 * @property CarbonImmutable|null $closed_at
 * @property 'person'|'linear_completed'|'linear_canceled'|null $close_reason
 * @property int|null $closed_by_user_id
 * @property array{at: string, userId: int|null, threadId: int|null, cause: 'person'|'thread'|'linear', before: array{closed_at: string, close_reason: string|null, closed_by_user_id: int|null}}|null $reopened what opened the closed project again, until it closes the next time
 * @property CarbonImmutable $created_at
 */
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory, HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['instructions_changed_at' => 'immutable_datetime', 'closed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'reopened' => 'array'];
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /**
     * @param  Builder<Project>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('projects.closed_at');
    }

    /**
     * @return HasMany<Thread, $this>
     */
    public function threads(): HasMany
    {
        return $this->hasMany(Thread::class);
    }

    /**
     * The decisions that count now, the oldest first.
     *
     * @return HasMany<ProjectDecision, $this>
     */
    public function decisions(): HasMany
    {
        return $this->hasMany(ProjectDecision::class)->whereNull('removed_at')->orderBy('id');
    }

    /**
     * The files that the project has now.
     *
     * @return HasMany<ProjectFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(ProjectFile::class)->whereNull('removed_at')->orderBy('id');
    }

    /**
     * @return HasMany<ProjectPin, $this>
     */
    public function pins(): HasMany
    {
        return $this->hasMany(ProjectPin::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function instructionsBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'instructions_by_user_id');
    }
}
