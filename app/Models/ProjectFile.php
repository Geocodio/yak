<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ProjectFileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A file that the threads of a project share. Yak keeps its own copy of every version, so the file stays when the
 * thread that gave it leaves or goes away.
 *
 * @property int $id
 * @property string $public_id
 * @property int $project_id
 * @property string $name
 * @property int|null $thread_id the main thread that gave it first
 * @property int|null $user_id who added it, when a person did
 * @property list<string> $repositories the repositories of every thread that wrote it; who cannot open one of them cannot open the file
 * @property list<int> $connection_ids the connections whose data these threads had; who may not use a sensitive one cannot open the file
 * @property int $current_version
 * @property int|null $kept_beside_file_id the file that another thread changed at the same time
 * @property CarbonImmutable|null $removed_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class ProjectFile extends Model
{
    /** @use HasFactory<ProjectFileFactory> */
    use HasFactory;

    protected $guarded = [];

    protected $attributes = ['repositories' => '[]', 'connection_ids' => '[]'];

    protected static function booted(): void
    {
        static::creating(function (self $file): void {
            $file->public_id ??= (string) Str::ulid();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['repositories' => 'array', 'connection_ids' => 'array', 'removed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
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

    /**
     * @return BelongsTo<ProjectFile, $this>
     */
    public function keptBeside(): BelongsTo
    {
        return $this->belongsTo(self::class, 'kept_beside_file_id');
    }

    /**
     * @return HasMany<ProjectFileVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(ProjectFileVersion::class)->orderBy('version');
    }

    /**
     * @return HasMany<ProjectFileUse, $this>
     */
    public function uses(): HasMany
    {
        return $this->hasMany(ProjectFileUse::class);
    }
}
