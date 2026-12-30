<?php

namespace App\Models;

use App\Models\Concerns\HasPublicId;
use Carbon\CarbonImmutable;
use Database\Factories\ProjectDecisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A sentence that every open thread of a project follows. Only a person's press makes one.
 *
 * @property int $id
 * @property string $public_id
 * @property int $project_id
 * @property int|null $thread_id the thread it was kept in; null when somebody wrote it on the project page
 * @property int|null $user_id
 * @property string $text
 * @property string|null $source_key the message or answer it was kept from
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable $created_at
 */
class ProjectDecision extends Model
{
    /** @use HasFactory<ProjectDecisionFactory> */
    use HasFactory, HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['removed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Without the visibility scope, so the caller decides whether the viewer may read the title.
     *
     * @return BelongsTo<Thread, $this>
     */
    public function thread(): BelongsTo
    {
        return $this->belongsTo(Thread::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
